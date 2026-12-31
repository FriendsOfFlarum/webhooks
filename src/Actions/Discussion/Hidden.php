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
 * @extends Action<\Flarum\Discussion\Event\Hidden>
 */
class Hidden extends Action
{
    public const EVENT = \Flarum\Discussion\Event\Hidden::class;

    public function handle(Webhook $webhook, $event): Response
    {
        return $this->message($event, 'hidden', $event->discussion->title)
            ->setURL('discussion', [
                'id' => $event->discussion->id,
            ])
            ->setDescription(Post::getContent(resolve(Audience::class)->firstPost($webhook, $event->discussion), $webhook))
            ->setAuthor($event->actor);
    }
}
