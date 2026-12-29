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

class UnusableAdapter extends RecordingAdapter
{
    public const NAME = 'unusable';

    public static function isValidURL(string $url): bool
    {
        throw new \RuntimeException('Unusable adapter');
    }
}
