<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Actions\Post;

use Carbon\Carbon;
use FoF\Webhooks\Helpers\Post;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;

/**
 * @extends Action<\Flarum\Post\Event\Deleted>
 */
class Deleted extends Action
{
    public const EVENT = \Flarum\Post\Event\Deleted::class;

    public function handle(Webhook $webhook, $event): Response
    {
        return Response::build($event)
            ->setTitle(
                $this->translate('post.deleted', $event->post->discussion->title)
            )
            ->setUrl(
                'discussion',
                [
                    'id' => $event->post->discussion->id,
                ],
                '/'.$event->post->number
            )
            // Guests can no longer read a deleted post, so its text isn't published again.
            ->setDescription($webhook->asGuest() ? null : Post::getContent($event->post, $webhook))
            ->setAuthor($this->actor($webhook, $event))
            ->setColor('26de81')
            ->setTimestamp(Carbon::now());
    }
}
