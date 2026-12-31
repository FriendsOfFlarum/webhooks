<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks;

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Deleted as DiscussionDeleted;
use Flarum\Extension\ExtensionManager;
use Flarum\Group\Event\Deleted as GroupDeleted;
use Flarum\Group\Group;
use Flarum\Post\DiscussionRenamedPost;
use Flarum\Post\Event\Deleted as PostDeleted;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\User\Event\Deleted as UserDeleted;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Webhooks\Models\Webhook;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use WeakMap;

/**
 * Decides which webhooks the subject of an event is for.
 *
 * Its answers are taken when the event happens and travel with the queued job.
 * For a deletion they are taken just before it, as the subject's row, posts and
 * tags can no longer be queried afterwards.
 *
 * @phpstan-type Answers array{guests: bool, tags: int[]}
 */
class Audience
{
    /**
     * @var WeakMap<Model, Answers>
     */
    protected WeakMap $answers;

    /**
     * @var WeakMap<Model, true> Subjects about to be deleted that no webhook is told about.
     */
    protected WeakMap $unannounced;

    /**
     * @var WeakMap<Model, array<string, array<int, array{name: string, slug: string}>>> The subject's tags by ID, for "guests" and "admins".
     */
    protected WeakMap $tags;

    /**
     * @var WeakMap<Discussion, string[]> The old titles guests can see.
     */
    protected WeakMap $oldTitles;

    public function __construct(protected ExtensionManager $extensions)
    {
        $this->answers = new WeakMap();
        $this->unannounced = new WeakMap();
        $this->tags = new WeakMap();
        $this->oldTitles = new WeakMap();
    }

    public function includes(Webhook $webhook, Discussion|Post|User|Group $subject): bool
    {
        return $this->matches($webhook, $subject, $this->answers[$subject] ?? $this->ask($subject));
    }

    /**
     * @param Collection<int, Webhook> $webhooks
     * @param Answers                  $answers
     *
     * @return Collection<int, Webhook>
     */
    public function filter(Collection $webhooks, object $event, array $answers): Collection
    {
        $subject = $this->subject($event);

        return $subject ? $webhooks->filter(fn (Webhook $webhook) => $this->matches($webhook, $subject, $answers)) : $webhooks;
    }

    /**
     * @param Answers $answers
     */
    protected function matches(Webhook $webhook, Discussion|Post|User|Group $subject, array $answers): bool
    {
        if ($webhook->asGuest() && !$answers['guests']) {
            return false;
        }

        if (!($subject instanceof Discussion || $subject instanceof Post) || empty($webhook->tag_id) || !$this->extensions->isEnabled('flarum-tags')) {
            return true;
        }

        return (bool) array_intersect($webhook->tag_id, $answers['tags']);
    }

    /**
     * Which of the webhook's tags the subject of the event has, or had when it was deleted.
     *
     * @return string[]
     */
    public function tagNames(Webhook $webhook, object $event): array
    {
        if (!$webhook->tag_id) {
            return [];
        }

        $tags = $this->tags($webhook, $event);

        return array_column(Arr::only($tags, array_intersect(array_keys($tags), $webhook->tag_id)), 'name');
    }

    /**
     * All the tags the subject of the event has, or had when it was deleted, that the webhook's audience can see.
     *
     * @return string[]
     */
    public function tagSlugs(Webhook $webhook, object $event): array
    {
        return array_column($this->tags($webhook, $event), 'slug');
    }

    /**
     * @return array<int, array{name: string, slug: string}>
     */
    protected function tags(Webhook $webhook, object $event): array
    {
        $subject = $this->subject($event);

        if (!$subject) {
            return [];
        }

        $audience = $webhook->asGuest() ? 'guests' : 'admins';
        $tags = $this->tags[$subject] ?? [];
        $tags[$audience] ??= $this->findTags($this->answers[$subject]['tags'] ?? $this->tagIds($subject), $webhook->asGuest());
        // On the sync queue, jobs for several webhooks share the event.
        $this->tags[$subject] = $tags;

        return $tags[$audience];
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, string>
     */
    public function findTagNames(array $ids, bool $forGuests): array
    {
        return array_map(fn (array $tag) => $tag['name'], $this->findTags($ids, $forGuests));
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, array{name: string, slug: string}>
     */
    protected function findTags(array $ids, bool $forGuests): array
    {
        if (!$ids || !$this->extensions->isEnabled('flarum-tags')) {
            return [];
        }

        return Tag::query()
            ->whereKey($ids)
            ->when($forGuests, fn ($query) => $query->whereVisibleTo(new Guest()))
            ->orderBy('id')
            ->get(['id', 'name', 'slug'])
            ->mapWithKeys(fn (Tag $tag) => [$tag->id => ['name' => $tag->name, 'slug' => $tag->slug]])
            ->all();
    }

    public function isVisibleToGuests(Discussion|Post|User|Group $subject): bool
    {
        if (!$subject->newQuery()->whereVisibleTo(new Guest())->whereKey($subject->getKey())->exists()) {
            return false;
        }

        if ($subject instanceof Discussion) {
            $firstPost = $subject->firstPost()->first(['id', 'type']) ?? $subject->posts()->where('number', 1)->first(['id', 'type']);

            return !$firstPost instanceof Post || $this->isVisibleToGuests($firstPost);
        }

        return true;
    }

    /**
     * The ID of the first post, unless it was deleted or the webhook's audience can't see it.
     */
    public function firstPostId(Webhook $webhook, Discussion $discussion): ?int
    {
        if (!$discussion->first_post_id) {
            return null;
        }

        return $discussion->firstPost()->where('discussion_id', $discussion->id)->when($webhook->asGuest(), fn ($query) => $query->whereVisibleTo(new Guest()))->value('id');
    }

    /**
     * Guests can't if the post about the renaming is hidden from them, or if a later change was merged into it.
     */
    public function canSeeOldTitle(Webhook $webhook, Discussion $discussion, string $title): bool
    {
        if (!$webhook->asGuest()) {
            return true;
        }

        $this->oldTitles[$discussion] ??= $discussion->posts()
            ->where('type', DiscussionRenamedPost::$type)
            ->whereVisibleTo(new Guest())
            ->get()
            ->map(fn (Post $post) => $post->content[0])
            ->all();

        return in_array($title, $this->oldTitles[$discussion], true);
    }

    /**
     * Guests' webhooks don't name an author whom guests can't see.
     */
    public function includesAuthor(User $author): bool
    {
        $this->answers[$author] ??= $this->ask($author);

        return $this->answers[$author]['guests'];
    }

    public function remember(Discussion|Post|User|Group $subject): void
    {
        if (isset($this->answers[$subject]) || isset($this->unannounced[$subject])) {
            return;
        }

        if ($this->mayAnnounceDeletion($subject)) {
            $this->answers[$subject] = $this->ask($subject);
        } else {
            $this->unannounced[$subject] = true;
        }
    }

    /**
     * Whether a webhook is subscribed to the deletion, or to an event of another extension, which may be about it.
     */
    protected function mayAnnounceDeletion(Discussion|Post|User|Group $subject): bool
    {
        $deleted = match (true) {
            $subject instanceof Discussion => DiscussionDeleted::class,
            $subject instanceof Post       => PostDeleted::class,
            $subject instanceof User       => UserDeleted::class,
            $subject instanceof Group      => GroupDeleted::class,
        };

        foreach (Webhook::query()->get(['service', 'url', 'events']) as $webhook) {
            foreach ($webhook->isValid() ? $webhook->getEvents() : [] as $event) {
                if ($event === $deleted || !preg_match('/^Flarum\\\\(Discussion|Post|User|Group|Approval)\\\\Event\\\\/', $event)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return Answers|null
     */
    public function export(object $event): ?array
    {
        $subject = $this->subject($event);

        if (!$subject) {
            return null;
        }

        return $subject->exists ? $this->ask($subject) : $this->answers[$subject] ?? null;
    }

    /**
     * @param Answers|null $answers
     */
    public function import(object $event, ?array $answers): void
    {
        $subject = $this->subject($event);

        // On the sync queue, jobs for several webhooks share the event.
        if (!$subject || isset($this->answers[$subject])) {
            return;
        }

        // Jobs queued by older versions don't say what guests could see at the time.
        $answers ??= ['guests' => false, 'tags' => $this->tagIds($subject)];
        $answers['guests'] = $answers['guests'] && !$this->isHiddenSince($subject);
        $answers['tags'] = $this->remainingTagIds($subject, $answers['tags']);

        $this->answers[$subject] = $answers;
    }

    protected function isHiddenSince(Discussion|Post|User|Group $subject): bool
    {
        if ($subject->exists) {
            return !$this->isVisibleToGuests($subject);
        }

        // The discussion of a deleted post is named too. It may be gone as well: core deletes it along with its last post.
        $discussion = $subject instanceof Post ? $subject->discussion()->first() : null;

        return $discussion && !$discussion->newQuery()->whereVisibleTo(new Guest())->whereKey($discussion->getKey())->exists();
    }

    /**
     * The content is the current one, which someone may have written for the tags the discussion has now.
     *
     * @param int[] $tagIds
     *
     * @return int[]
     */
    protected function remainingTagIds(Discussion|Post|User|Group $subject, array $tagIds): array
    {
        $current = $this->tagIds($subject);

        if (!array_diff($tagIds, $current)) {
            return $tagIds;
        }

        $discussion = $subject instanceof Post ? $subject->discussion : $subject;

        // The tags of a deleted discussion are gone too.
        return $discussion && $discussion->newQuery()->whereKey($discussion->getKey())->exists()
            ? array_values(array_intersect($tagIds, $current))
            : $tagIds;
    }

    public function subject(object $event): Discussion|Post|User|Group|null
    {
        $subject = $event->post ?? $event->discussion ?? $event->user ?? $event->group ?? null;

        return $subject instanceof Discussion || $subject instanceof Post || $subject instanceof User || $subject instanceof Group
            ? $subject
            : null;
    }

    /**
     * @return Answers
     */
    protected function ask(Discussion|Post|User|Group $subject): array
    {
        return [
            'guests' => $this->isVisibleToGuests($subject),
            'tags'   => $this->tagIds($subject),
        ];
    }

    /**
     * @return int[]
     */
    protected function tagIds(Discussion|Post|User|Group $subject): array
    {
        $discussion = $subject instanceof Post ? $subject->discussion : $subject;

        if (!$discussion instanceof Discussion || !$this->extensions->isEnabled('flarum-tags')) {
            return [];
        }

        /** @phpstan-ignore-next-line */
        return $discussion->tags()->pluck('tags.id')->all();
    }
}
