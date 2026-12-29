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

use Illuminate\Database\Eloquent\Model;

class ModelSnapshot
{
    /** @var array<string, mixed> What to use when the row is gone. */
    public array $attributes = [];

    /** @var array<string, mixed> */
    public array $relations = [];

    public ?string $displayName = null;

    /**
     * @param class-string<Model> $class
     */
    public function __construct(public string $class, public int|string|null $key, public bool $exists)
    {
    }

    /**
     * Whether it's loaded again. A model without a single key, such as a discussion's state for a user, can't be.
     */
    public function isReloaded(): bool
    {
        return $this->exists && $this->key !== null;
    }
}
