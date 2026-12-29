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

use FoF\Webhooks\Audience;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;

/**
 * @template T
 *
 * @extends \FoF\Webhooks\Action<T>
 */
abstract class Action extends \FoF\Webhooks\Action
{
    /**
     * @inheritdoc
     */
    public function ignore(Webhook $webhook, $event): bool
    {
        return !$event->post->discussion || !resolve(Audience::class)->includes($webhook, $event->post);
    }

    /**
     * @param T $event
     */
    protected function message($event, string $id): Response
    {
        $discussion = $event->post->discussion;

        return Response::build($event)
            ->setTitle($this->translate("post.$id", $discussion->title))
            // Imported posts can be without a number.
            ->setURL('discussion', array_filter(['id' => $discussion->id, 'near' => $event->post->number]))
            ->setColor('26de81');
    }
}
