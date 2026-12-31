<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Actions\User;

use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;
use FoF\Webhooks\Snapshots\DeletedUser;

/**
 * @extends Action<\Flarum\User\Event\Renamed>
 */
class Renamed extends Action
{
    public const EVENT = \Flarum\User\Event\Renamed::class;

    /**
     * All it would add for someone who was erased since is a name they had.
     */
    public function ignore(Webhook $webhook, $event): bool
    {
        return parent::ignore($webhook, $event) || DeletedUser::isNameless($event->user) || $event->user->getAttribute('anonymized');
    }

    public function handle($webhook, $event): Response
    {
        $response = Response::build($event)
            ->setUserURL($event->user)
            ->setAuthor($this->actor($webhook, $event))
            ->setColor('4b7bec');

        // The forum doesn't show old usernames.
        if ($webhook->asGuest()) {
            return $response->setTitle($this->translate('user.renamed.title_without_old', $event->user->username));
        }

        return $response
            ->setTitle($this->translate('user.renamed.title', $event->oldUsername))
            ->setDescription($this->translate('user.renamed.description', $event->user->username));
    }
}
