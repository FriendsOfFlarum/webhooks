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
 * @extends Moderated<\Flarum\Sticky\Event\DiscussionWasUnstickied>
 */
class Unstickied extends Moderated
{
    public const EVENT = \Flarum\Sticky\Event\DiscussionWasUnstickied::class;

    public const TITLE = 'unstickied';
}
