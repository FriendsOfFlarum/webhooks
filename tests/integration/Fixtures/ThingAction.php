<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Tests\integration\Fixtures;

use FoF\Webhooks\Action;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;

class ThingAction extends Action
{
    public const EVENT = ThingHappened::class;

    public function handle(Webhook $webhook, $event): ?Response
    {
        return Response::build($event)
            ->setTitle($event->discussion->title)
            ->setDescription(json_encode([
                'email'      => $event->member->email,
                'posts'      => array_map(fn ($post) => $post->content, $event->posts),
                'groups'     => $event->groups->pluck('name_plural'),
                'when'       => $event->when->format('Y-m-d'),
                'level'      => $event->level,
                'reason'     => $event->detail('reason'),
                'same'       => $event->detail('discussion') === $event->discussion,
                'discussion' => $event->posts[0]->discussion?->title,
                'actor'      => $event->actor,
            ]));
    }
}
