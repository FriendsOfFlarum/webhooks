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

use Flarum\User\User;
use FoF\Webhooks\Audience;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;

/**
 * Something the forum adds a post about to the discussion.
 *
 * @template T
 *
 * @extends Action<T>
 */
abstract class Moderated extends Action
{
    /** The translation of the title, under `discussion`. */
    public const TITLE = '';

    public function handle(Webhook $webhook, $event): Response
    {
        return $this->message($event, static::TITLE, $event->discussion->title)
            ->setURL('discussion', [
                'id' => $event->discussion->id,
            ])
            ->setAuthor($this->actor($webhook, $event));
    }

    protected function actor(Webhook $webhook, $event): ?User
    {
        return resolve(Audience::class)->canSeeWhoDidIt($webhook, $event->discussion) ? $event->actor ?? $event->user : null;
    }
}
