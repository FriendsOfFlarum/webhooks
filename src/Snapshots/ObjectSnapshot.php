<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Snapshots;

/**
 * The properties of an object, named as in an array cast: "\0Class\0name" when private, "\0*\0name" when protected.
 */
class ObjectSnapshot
{
    /** @var array<string, mixed> */
    public array $properties = [];

    /**
     * @param class-string $class
     */
    public function __construct(public string $class)
    {
    }
}
