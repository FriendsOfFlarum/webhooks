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

use FoF\Webhooks\Response;
use FoF\Webhooks\Snapshots\DeletedUser;

/**
 * @extends Action<\Flarum\User\Event\Deleted>
 */
class Deleted extends Action
{
    public const EVENT = \Flarum\User\Event\Deleted::class;

    public function handle($webhook, $event): Response
    {
        return Response::build($event)
            ->setTitle(
                DeletedUser::isNameless($event->user)
                    ? $this->translate('user.deleted_without_name')
                    : $this->translate('user.deleted', $event->user->display_name)
            )
            ->setAuthor($this->actor($webhook, $event))
            ->setColor('4b7bec');
    }
}
