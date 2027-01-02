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

/**
 * @extends Moderated<\Flarum\Lock\Event\DiscussionWasUnlocked>
 */
class Unlocked extends Moderated
{
    public const EVENT = \Flarum\Lock\Event\DiscussionWasUnlocked::class;

    public const TITLE = 'unlocked';
}
