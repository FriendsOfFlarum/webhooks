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
use Flarum\Extension\ExtensionManager;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Webhooks\Models\Webhook;
use Illuminate\Database\Eloquent\Model;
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

    public function __construct(protected ExtensionManager $extensions)
    {
        $this->answers = new WeakMap();
    }

    public function includes(Webhook $webhook, Discussion|Post|User|Group $subject): bool
    {
        $answers = $this->answers[$subject] ?? $this->ask($subject);

        if ($webhook->asGuest() && !$answers['guests']) {
            return false;
        }

        if (!($subject instanceof Discussion || $subject instanceof Post) || empty($webhook->tag_id) || !$this->extensions->isEnabled('flarum-tags')) {
            return true;
        }

        return (bool) array_intersect($webhook->tag_id, $answers['tags']);
    }

    public function isVisibleToGuests(Discussion|Post|User|Group $subject): bool
    {
        if (!$subject->newQuery()->whereVisibleTo(new Guest())->whereKey($subject->getKey())->exists()) {
            return false;
        }

        if ($subject instanceof Discussion) {
            // Not through the relation, which would put the post's content in the queued job.
            $firstPost = $subject->firstPost()->first(['id', 'type']) ?? $subject->posts()->where('number', 1)->first(['id', 'type']);

            return !$firstPost instanceof Post || $this->isVisibleToGuests($firstPost);
        }

        return true;
    }

    public function remember(Discussion|Post|User|Group $subject): void
    {
        $this->answers[$subject] ??= $this->ask($subject);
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

        if (!$subject) {
            return;
        }

        // Jobs queued by older versions don't say what guests could see at the time.
        $answers ??= ['guests' => false, 'tags' => $this->tagIds($subject)];
        $answers['guests'] = $answers['guests'] && !$this->isHiddenSince($subject);

        $this->answers[$subject] = $answers;
    }

    protected function isHiddenSince(Discussion|Post|User|Group $subject): bool
    {
        if ($subject->exists) {
            return !$this->isVisibleToGuests($subject);
        }

        // The discussion of a deleted post is named too, and usually still there.
        $discussion = $subject instanceof Post ? $subject->discussion()->first() : null;

        return $discussion && !$discussion->newQuery()->whereVisibleTo(new Guest())->whereKey($discussion->getKey())->exists();
    }

    protected function subject(object $event): Discussion|Post|User|Group|null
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
