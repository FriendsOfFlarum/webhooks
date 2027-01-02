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
 * @extends Moderated<\Flarum\Sticky\Event\DiscussionWasStickied>
 */
class Stickied extends Moderated
{
    public const EVENT = \Flarum\Sticky\Event\DiscussionWasStickied::class;

    public const TITLE = 'stickied';
}
