<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters;

use Illuminate\Support\Arr;

class Adapters
{
    /**
     * @var array<string, string>
     */
    private static array $adapters = [
        Discord\Adapter::NAME          => Discord\Adapter::class,
        Slack\Adapter::NAME            => Slack\Adapter::class,
        MicrosoftTeams\Adapter::NAME   => MicrosoftTeams\Adapter::class,
        Json\Adapter::NAME             => Json\Adapter::class,
    ];

    /**
     * @param string $name
     * @param string $adapter
     */
    public static function add(string $name, string $adapter): void
    {
        self::$adapters[$name] = $adapter;
    }

    /**
     * @param string $name
     *
     * @return null|Adapter
     */
    public static function get(string $name): ?Adapter
    {
        $adapter = Arr::get(self::$adapters, $name);

        if (isset($adapter)) {
            return resolve($adapter);
        }

        return null;
    }

    public static function length(): int
    {
        return count(self::$adapters);
    }

    public static function all(): array
    {
        return self::$adapters;
    }
}
