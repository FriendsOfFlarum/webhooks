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
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;

/**
 * @extends Action<\Flarum\Discussion\Event\Renamed>
 */
class Renamed extends Action
{
    public const EVENT = \Flarum\Discussion\Event\Renamed::class;

    public function handle(Webhook $webhook, $event): ?Response
    {
        $title = $event->discussion->title;
        $audience = resolve(Audience::class);
        $response = $audience->canSeeOldTitle($webhook, $event->discussion, $event->oldTitle)
            ? $this->message($event, 'renamed.title', $event->oldTitle)->setDescription($this->translate('discussion.renamed.description', $title))
            : $this->message($event, 'renamed.title_without_old', $title);

        return $response
            ->setURL('discussion', [
                'id' => $event->discussion->id,
            ])
            ->setAuthor($audience->canSeeWhoRenamed($webhook, $event->discussion, $event->oldTitle, $event->actor) ? $event->actor : null);
    }
}
