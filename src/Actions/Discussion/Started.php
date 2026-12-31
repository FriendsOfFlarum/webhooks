<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Actions\Discussion;

use FoF\Webhooks\Audience;
use FoF\Webhooks\Helpers\Post;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;

/**
 * @extends Action<\Flarum\Discussion\Event\Started>
 */
class Started extends Action
{
    public const EVENT = \Flarum\Discussion\Event\Started::class;

    public function handle(Webhook $webhook, $event): Response
    {
        return $this->message($event, 'started', $event->discussion->title)
            ->setURL('discussion', [
                'id' => $event->discussion->id,
            ])
            ->setDescription(Post::getContent(resolve(Audience::class)->openingPost($webhook, $event->discussion), $webhook))
            ->setAuthor($event->actor)
            ->setTimestamp($event->discussion->created_at);
    }
}
