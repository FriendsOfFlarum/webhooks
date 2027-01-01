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
use Flarum\Lock\Event\DiscussionWasLocked;
use Flarum\Lock\Event\DiscussionWasUnlocked;
use Flarum\Lock\Post\DiscussionLockedPost;
use Flarum\Post\DiscussionRenamedPost;
use Flarum\Post\Event\Deleted as PostDeleted;
use Flarum\Post\Post;
use Flarum\Sticky\Event\DiscussionWasStickied;
use Flarum\Sticky\Event\DiscussionWasUnstickied;
use Flarum\Sticky\Post\DiscussionStickiedPost;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\Tags\Post\DiscussionTaggedPost;
use Flarum\Tags\Tag;
use Flarum\User\Event\Deleted as UserDeleted;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Webhooks\Helpers\Post as PostHelper;
use FoF\Webhooks\Models\Webhook;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Psr\Log\LoggerInterface;
use Throwable;
use WeakMap;

/**
 * Decides which webhooks the subject of an event is for.
 *
 * Its answers are taken when the event happens and travel with the queued job.
 * For a deletion they are taken just before it, as the subject's row, posts and
 * tags can no longer be queried afterwards.
 *
 * @phpstan-type Answers array{guests: bool, admins: bool, tags: int[], post?: ?int}
 */
class Audience
{
    /** The posts in which the forum shows what was done to a discussion, and by whom. */
    protected const EVENT_POSTS = [
        DiscussionWasLocked::class     => DiscussionLockedPost::class,
        DiscussionWasUnlocked::class   => DiscussionLockedPost::class,
        DiscussionWasStickied::class   => DiscussionStickiedPost::class,
        DiscussionWasUnstickied::class => DiscussionStickiedPost::class,
        DiscussionWasTagged::class     => DiscussionTaggedPost::class,
    ];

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
     * @var WeakMap<Discussion, array<array{string, ?int}>> The old titles guests can see, and the IDs of who changed them.
     */
    protected WeakMap $oldTitles;

    /**
     * @var WeakMap<DiscussionWasTagged, array<string, array<int, array{name: string, slug: string}>>> As above, before the change.
     */
    protected WeakMap $oldTags;

    protected ?Group $admins = null;

    public function __construct(protected ExtensionManager $extensions, protected LoggerInterface $log)
    {
        $this->answers = new WeakMap();
        $this->unannounced = new WeakMap();
        $this->tags = new WeakMap();
        $this->oldTitles = new WeakMap();
        $this->oldTags = new WeakMap();
    }

    public function includes(Webhook $webhook, Discussion|Post|User|Group $subject): bool
    {
        return $this->matches($webhook, $subject, $this->answers[$subject] ?? $this->ask($subject, [$this->key($webhook)]));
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
        if (!$answers[$this->key($webhook)]) {
            return false;
        }

        if (!($subject instanceof Discussion || $subject instanceof Post) || empty($webhook->tag_id)) {
            return true;
        }

        // While the extension is disabled, nobody can tell which tags a discussion should have.
        return $this->extensions->isEnabled('flarum-tags') && array_intersect($webhook->tag_id, $answers['tags']);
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

        $audience = $this->key($webhook);
        $tags = $this->tags[$subject] ?? [];
        $tags[$audience] ??= $this->findTags($this->answers[$subject]['tags'] ?? $this->tagIds($subject), $webhook->asGuest());
        // On the sync queue, jobs for several webhooks share the event.
        $this->tags[$subject] = $tags;

        return $tags[$audience];
    }

    /**
     * @return array{added: string[], removed: string[]}
     */
    public function changedTagNames(Webhook $webhook, DiscussionWasTagged $event): array
    {
        $old = $this->oldTags($this->key($webhook), $event);
        $new = $this->tags($webhook, $event);

        return [
            'added'   => array_column(array_diff_key($new, $old), 'name'),
            'removed' => array_column(array_diff_key($old, $new), 'name'),
        ];
    }

    /**
     * @return string[]
     */
    public function oldTagSlugs(Webhook $webhook, DiscussionWasTagged $event): array
    {
        return array_column($this->oldTags($this->key($webhook), $event), 'slug');
    }

    /**
     * @return array<int, array{name: string, slug: string}>
     */
    protected function oldTags(string $audience, DiscussionWasTagged $event): array
    {
        $tags = $this->oldTags[$event] ?? [];
        $tags[$audience] ??= $this->findOldTags($event, $audience === 'guests');
        $this->oldTags[$event] = $tags;

        return $tags[$audience];
    }

    /**
     * @return array<int, array{name: string, slug: string}>
     */
    protected function findOldTags(DiscussionWasTagged $event, bool $forGuests): array
    {
        $ids = $this->oldTagIds($event);
        $tags = $this->findTags($ids, $forGuests);

        // Unlike guests, admins are still told about what was deleted since.
        if (!$forGuests && count($tags) < count($ids)) {
            $stored = Tag::query()->whereKey($ids)->pluck('id')->all();

            foreach ($event->oldTags as $tag) {
                if (!in_array($tag->id, $stored, true)) {
                    $tags[$tag->id] = ['name' => $tag->name, 'slug' => $tag->slug];
                }
            }
        }

        return $tags;
    }

    /**
     * @return int[]
     */
    protected function oldTagIds(DiscussionWasTagged $event): array
    {
        return array_map(fn (Tag $tag) => $tag->id, $event->oldTags);
    }

    /**
     * Not if the discussion's old tags kept it from the audience: that it was somewhere else is not theirs to know.
     *
     * @param array<int, array{name: string, slug: string}> $new
     */
    protected function canSeeTagChange(string $audience, DiscussionWasTagged $event, array $new): bool
    {
        if (!$this->canSeeWhereItWas($this->viewer($audience === 'guests'), $event->discussion, $this->oldTagIds($event))) {
            return false;
        }

        $old = $this->oldTags($audience, $event);

        return array_diff_key($old, $new) || array_diff_key($new, $old);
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
            ->whereVisibleTo($this->viewer($forGuests))
            ->orderBy('id')
            ->get(['id', 'name', 'slug'])
            ->mapWithKeys(fn (Tag $tag) => [$tag->id => ['name' => $tag->name, 'slug' => $tag->slug]])
            ->all();
    }

    /**
     * Whose view decides what a webhook gets. For admins that is what any of them can see by being one, not what a
     * particular admin was let into, such as a private discussion with them.
     */
    public function viewer(bool $asGuest): User
    {
        if ($asGuest) {
            return new Guest();
        }

        $admin = new User();
        // An ID nobody has: extensions compare it with those of authors, which can be null, and of members.
        $admin->setRawAttributes(['id' => 0, 'username' => '', 'is_email_confirmed' => true]);
        $this->admins ??= Group::query()->findOrFail(Group::ADMINISTRATOR_ID);
        $admin->setRelation('groups', new Collection([$this->admins]));

        return $admin;
    }

    protected function isVisibleTo(User $viewer, Discussion|Post|User|Group $subject): bool
    {
        if (!$subject->newQuery()->whereVisibleTo($viewer)->whereKey($subject->getKey())->exists()) {
            return false;
        }

        if ($subject instanceof Discussion) {
            $firstPost = $subject->firstPost()->first(['id', 'type']) ?? $subject->posts()->where('number', 1)->first(['id', 'type']);

            return !$firstPost instanceof Post || $this->isVisibleTo($viewer, $firstPost);
        }

        return true;
    }

    /**
     * The current first post, unless it was deleted or moved elsewhere, or the webhook's audience can't see it. It can be
     * a reply, if the opening post was erased.
     */
    public function firstPost(Webhook $webhook, Discussion $discussion): ?Post
    {
        return $this->visibleFirstPost($webhook, $discussion)->first()?->setRelation('discussion', $discussion);
    }

    public function firstPostId(Webhook $webhook, Discussion $discussion): ?int
    {
        return $this->visibleFirstPost($webhook, $discussion)->value('id');
    }

    /**
     * @return HasMany<Post, Discussion>
     */
    protected function visibleFirstPost(Webhook $webhook, Discussion $discussion): HasMany
    {
        return $discussion->posts()->whereKey($discussion->first_post_id)->whereVisibleTo($this->viewer($webhook->asGuest()));
    }

    /**
     * The first post, if it's the one the discussion was started with.
     */
    public function openingPost(Webhook $webhook, Discussion $discussion): ?Post
    {
        $post = $this->firstPost($webhook, $discussion);

        return $post && PostHelper::isOpening($post) ? $post : null;
    }

    /**
     * Guests can't if the post about the renaming is hidden from them, or if a later change was merged into it.
     */
    public function canSeeOldTitle(Webhook $webhook, Discussion $discussion, string $title): bool
    {
        if (!$webhook->asGuest()) {
            return true;
        }

        return in_array($title, array_column($this->oldTitles($discussion), 0), true);
    }

    /**
     * Someone else can have changed the same title, at another time.
     */
    public function canSeeWhoRenamed(Webhook $webhook, Discussion $discussion, string $title, ?User $actor): bool
    {
        return !$webhook->asGuest() || in_array([$title, $actor?->id], $this->oldTitles($discussion), true);
    }

    /**
     * @return array<array{string, ?int}>
     */
    protected function oldTitles(Discussion $discussion): array
    {
        return $this->oldTitles[$discussion] ??= $discussion->posts()
            ->where('type', DiscussionRenamedPost::$type)
            ->whereVisibleTo(new Guest())
            ->get()
            ->map(fn (Post $post) => [$post->content[0], $post->user_id])
            ->all();
    }

    /**
     * Guests can't if the forum's post about it is hidden from them or was deleted, for example because the same person
     * undid it right away.
     */
    public function canSeeWhoDidIt(Webhook $webhook, Discussion $discussion): bool
    {
        if (!$webhook->asGuest()) {
            return true;
        }

        $postId = $this->answers[$discussion]['post'] ?? null;

        return $postId !== null && $discussion->posts()->whereKey($postId)->whereVisibleTo(new Guest())->exists();
    }

    /**
     * Webhooks don't name an author whom their audience can't see. Admins are still told who wrote something if the
     * account was deleted.
     */
    public function includesAuthor(Webhook $webhook, User $author): bool
    {
        $this->answers[$author] ??= $this->answer(
            $webhook,
            $author->isGuest() || $this->isVisibleTo($this->viewer($webhook->asGuest()), $author) || (!$webhook->asGuest() && !$this->isStored($author)),
            []
        );

        return $this->answers[$author][$this->key($webhook)];
    }

    public function remember(Discussion|Post|User|Group $subject): void
    {
        if (isset($this->answers[$subject]) || isset($this->unannounced[$subject])) {
            return;
        }

        try {
            $audiences = $this->audiencesOfDeletion($subject);

            if (!$audiences) {
                $this->unannounced[$subject] = true;

                return;
            }

            $this->answers[$subject] = $this->ask($subject, $audiences);
        } catch (Throwable $e) {
            // Neither the webhooks nor what another extension adds to the query may stop the deletion.
            $this->log->error("[fof/webhooks] Can't tell who could see what is deleted, so no webhook is told: $e");
            $this->answers[$subject] = ['guests' => false, 'admins' => false, 'tags' => []];
        }
    }

    /**
     * Those of the webhooks subscribed to the deletion, or to an event of another extension, which may be about it.
     *
     * @return string[]
     */
    protected function audiencesOfDeletion(Discussion|Post|User|Group $subject): array
    {
        $deleted = match (true) {
            $subject instanceof Discussion => DiscussionDeleted::class,
            $subject instanceof Post       => PostDeleted::class,
            $subject instanceof User       => UserDeleted::class,
            $subject instanceof Group      => GroupDeleted::class,
        };

        $mayAnnounce = fn (string $event) => $event === $deleted || !preg_match('/^Flarum\\\\(Discussion|Post|User|Group|Approval|Lock|Sticky|Tags)\\\\Event\\\\/', $event);

        return $this->audiences(Webhook::query()->get(['service', 'url', 'events', 'group_id'])->filter(
            fn (Webhook $webhook) => $webhook->isValid() && array_filter($webhook->getEvents(), $mayAnnounce)
        )->load('group'));
    }

    /**
     * @param Collection<int, Webhook> $webhooks
     *
     * @return string[]
     */
    protected function audiences(Collection $webhooks): array
    {
        return array_unique($webhooks->map($this->key(...))->all());
    }

    /**
     * @param Collection<int, Webhook> $webhooks The ones that may be told, whose audiences are asked.
     *
     * @return Answers|null
     */
    public function export(object $event, Collection $webhooks): ?array
    {
        $subject = $this->subject($event);

        if (!$subject) {
            return null;
        }

        if (!$subject->exists) {
            return $this->answers[$subject] ?? null;
        }

        $answers = $this->ask($subject, $this->audiences($webhooks));

        if ($event instanceof DiscussionWasTagged) {
            $answers['guests'] = $answers['guests'] && $this->canSeeTagChange('guests', $event, $this->findTags($answers['tags'], true));
            $answers['admins'] = $answers['admins'] && $this->canSeeTagChange('admins', $event, $this->findTags($answers['tags'], false));
        }

        return isset(static::EVENT_POSTS[$event::class]) ? $answers + ['post' => $this->eventPostId($event)] : $answers;
    }

    /**
     * The post the forum just added about the event, or merged it into. Null if that undid the change in the post before,
     * which is then deleted.
     */
    protected function eventPostId(object $event): ?int
    {
        $type = static::EVENT_POSTS[$event::class];
        $post = Arr::last($event->discussion->getModifiedPosts(), fn (Post $post) => $post instanceof $type);

        return $post?->exists ? $post->id : null;
    }

    /**
     * @param array{guests: bool, admins?: bool, tags: int[], post?: ?int}|null $answers
     */
    public function import(Webhook $webhook, object $event, ?array $answers): void
    {
        $subject = $this->subject($event);

        // On the sync queue, jobs for several webhooks with the same audience share the event.
        if (!$subject || isset($this->answers[$subject])) {
            return;
        }

        // Jobs queued by older versions don't say what guests, or admins, could see at the time.
        $answers ??= ['guests' => false, 'tags' => $this->tagIds($subject)];

        $isVisible = ($answers[$this->key($webhook)] ?? $this->isKnownNotToBePrivate($subject))
            && $this->isStillVisibleTo($this->viewer($webhook->asGuest()), $subject, $answers['tags']);

        if ($event instanceof DiscussionWasTagged) {
            // Those of this change, even if the tags were changed again since.
            $new = $this->findTags($answers['tags'], $webhook->asGuest());
            $this->tags[$subject] = [$this->key($webhook) => $new];
            $isVisible = $isVisible && $this->canSeeTagChange($this->key($webhook), $event, $new);
        }

        $this->answers[$subject] = $this->answer($webhook, $isVisible, $this->remainingTagIds($subject, $answers['tags']), $answers['post'] ?? null);
    }

    /**
     * For the audience of one webhook. The other one isn't asked, so it's told nothing.
     *
     * @param int[] $tags
     *
     * @return Answers
     */
    protected function answer(Webhook $webhook, bool $isVisible, array $tags, ?int $postId = null): array
    {
        return [
            'guests' => $webhook->asGuest() && $isVisible,
            'admins' => !$webhook->asGuest() && $isVisible,
            'tags'   => $tags,
            'post'   => $postId,
        ];
    }

    protected function key(Webhook $webhook): string
    {
        return $webhook->asGuest() ? 'guests' : 'admins';
    }

    /**
     * @param int[] $tagIds The tags at the time of the event
     */
    protected function isStillVisibleTo(User $viewer, Discussion|Post|User|Group $subject, array $tagIds): bool
    {
        if ($subject->exists) {
            if ($this->isVisibleTo($viewer, $subject)) {
                return true;
            }

            // Unlike guests, admins are still told about what was deleted since.
            if ($viewer->isGuest() || $this->isStored($subject)) {
                return false;
            }
        }

        // The discussion of a deleted post is named too. It may be gone as well: core deletes it along with its last post.
        $discussion = $subject instanceof Post ? $subject->discussion()->withoutGlobalScopes()->first() : null;

        return $discussion
            ? $discussion->newQuery()->whereVisibleTo($viewer)->whereKey($discussion->getKey())->exists()
            : $this->canSeeWhereItWas($viewer, $subject, $tagIds);
    }

    /**
     * Of what was deleted, or had other tags, only the access to the forum and to the tags it had can still be asked. As
     * in core, that doesn't matter for groups.
     *
     * @param int[] $tagIds
     */
    protected function canSeeWhereItWas(User $viewer, Discussion|Post|User|Group $subject, array $tagIds): bool
    {
        if ($subject instanceof Group) {
            return true;
        }

        if ($viewer->cannot('viewForum')) {
            return false;
        }

        if ($subject instanceof User || !$this->extensions->isEnabled('flarum-tags')) {
            return true;
        }

        $existing = Tag::query()->whereKey($tagIds)->pluck('id')->all();

        // Someone who is only let in by a restricted tag can't see discussions without tags.
        return $existing
            ? Tag::query()->whereKey($existing)->whereHasPermission($viewer, 'viewForum')->count() === count($existing)
            : $viewer->hasPermission('viewForum');
    }

    /**
     * Of what still exists, the visibility can be looked up. Of what was deleted, only the attributes it had are left.
     */
    protected function isKnownNotToBePrivate(Discussion|Post|User|Group $subject): bool
    {
        if ($subject instanceof User || $subject instanceof Group || $this->isStored($subject)) {
            return true;
        }

        if ($subject->getAttributes()['is_private'] ?? true) {
            return false;
        }

        return $subject instanceof Discussion || ($subject->discussion && $this->isKnownNotToBePrivate($subject->discussion));
    }

    /**
     * Without scopes such as core's, which leaves out posts of a type whose extension is disabled.
     */
    protected function isStored(Discussion|Post|User|Group $subject): bool
    {
        return $subject->newQueryWithoutScopes()->whereKey($subject->getKey())->exists();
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
        return $discussion && $this->isStored($discussion)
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
     * @param string[] $audiences The others are told nothing.
     *
     * @return Answers
     */
    protected function ask(Discussion|Post|User|Group $subject, array $audiences): array
    {
        return [
            'guests' => in_array('guests', $audiences, true) && $this->isVisibleTo($this->viewer(true), $subject),
            'admins' => in_array('admins', $audiences, true) && $this->isVisibleTo($this->viewer(false), $subject),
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
