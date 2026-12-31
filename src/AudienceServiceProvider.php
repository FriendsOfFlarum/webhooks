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
use Flarum\Discussion\Event\Deleting as DiscussionDeleting;
use Flarum\Foundation\AbstractServiceProvider;
use Flarum\Group\Event\Deleting as GroupDeleting;
use Flarum\Group\Group;
use Flarum\Post\Event\Deleting as PostDeleting;
use Flarum\Post\Post;
use Flarum\User\Event\Deleting as UserDeleting;
use Flarum\User\User;
use FoF\Webhooks\Adapters\Json\Payload;
use Illuminate\Contracts\Events\Dispatcher;

class AudienceServiceProvider extends AbstractServiceProvider
{
    public function register(): void
    {
        $this->container->singleton(Audience::class);
        $this->container->singleton(Deliveries::class);
        $this->container->singleton(Erasures::class);
        $this->container->singleton(Payload::ADDITIONS, fn () => []);
    }

    public function boot(Dispatcher $events, Audience $audience): void
    {
        // Core's events come first: another extension's Eloquent listener can end the one below early.
        $events->listen(DiscussionDeleting::class, function (DiscussionDeleting $event) use ($audience): void {
            $audience->remember($event->discussion);
        });
        $events->listen(PostDeleting::class, function (PostDeleting $event) use ($audience): void {
            $audience->remember($event->post);
        });
        $events->listen(UserDeleting::class, function (UserDeleting $event) use ($audience): void {
            $audience->remember($event->user);
        });
        $events->listen(GroupDeleting::class, function (GroupDeleting $event) use ($audience): void {
            $audience->remember($event->group);
        });

        // A wildcard, as Eloquent names the event after the model's own class: posts are subclasses of Post.
        $events->listen('eloquent.deleting: *', function (string $name, array $data) use ($audience): void {
            $model = $data[0];

            if ($model instanceof Discussion || $model instanceof Post || $model instanceof User || $model instanceof Group) {
                $audience->remember($model);
            }
        });
    }
}
