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

use Flarum\User\User;

/**
 * A user whose row is gone. The display name and avatar drivers would need attributes that aren't queued.
 */
class DeletedUser extends User
{
    protected $table = 'users';

    /** Null, like the username, for someone who was erased. */
    public ?string $displayName = null;

    public static function isNameless(User $user): bool
    {
        return $user instanceof self && $user->username === null;
    }

    public function getDisplayNameAttribute(): string
    {
        return $this->displayName ?? $this->username ?? '';
    }

    /** Eloquent names these after the class. */
    public function getForeignKey(): string
    {
        return 'user_id';
    }

    public function joiningTableSegment(): string
    {
        return 'user';
    }

    public function getAvatarUrlAttribute(?string $value = null): ?string
    {
        return null;
    }
}
