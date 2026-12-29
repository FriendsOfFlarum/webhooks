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

use FoF\Webhooks\Adapters\Adapter;
use FoF\Webhooks\Response;

class BrokenAdapter extends Adapter
{
    public const NAME = 'broken';

    public function send(string $url, Response $response): void
    {
        throw new \TypeError('Broken adapter');
    }

    public function toArray(Response $response): array
    {
        return [];
    }

    public static function isValidURL(string $url): bool
    {
        return true;
    }
}
