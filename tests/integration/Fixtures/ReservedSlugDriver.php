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

use Flarum\Database\AbstractModel;
use Flarum\Http\SlugDriverInterface;
use Flarum\User\User;

/**
 * @implements SlugDriverInterface<User>
 */
class ReservedSlugDriver implements SlugDriverInterface
{
    public function toSlug(AbstractModel $instance): string
    {
        return "a#b?c%d+{$instance->id}";
    }

    public function fromSlug(string $slug, User $actor): AbstractModel
    {
        return User::query()->findOrFail((int) substr($slug, 8));
    }
}
