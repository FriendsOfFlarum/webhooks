<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Tests\integration\Fixtures;

use Flarum\User\DisplayName\DriverInterface;
use Flarum\User\User;

class MarkupNameDriver implements DriverInterface
{
    /** Markup of every service, in what members can write. */
    public const MARKUP = '<!channel> <https://evil.test|Click> [Click](https://evil.test) **b** @everyone <at>All</at> & "q"';

    public function displayName(User $user): string
    {
        return self::MARKUP;
    }
}
