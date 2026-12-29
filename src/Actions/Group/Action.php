<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Actions\Group;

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
        return !resolve(Audience::class)->includes($webhook, $event->group);
    }

    /**
     * @param T $event
     */
    protected function message(Webhook $webhook, $event, string $id, string $name): Response
    {
        return Response::build($event)
            ->setTitle($this->translate("group.$id", $name))
            ->setAuthor($this->actor($webhook, $event))
            ->setColor('34495e');
    }
}
