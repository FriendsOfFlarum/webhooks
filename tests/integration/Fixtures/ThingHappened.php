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

use Flarum\Discussion\Discussion;
use Flarum\Post\Post;
use Flarum\User\User;
use Illuminate\Support\Collection;

/** An event of another extension, with what such events carry. */
class ThingHappened
{
    private array $details = [];

    public function __construct(
        public readonly Discussion $discussion,
        public User $member,
        /** @var Post[] */
        public array $posts,
        public Collection $groups,
        public \DateTimeInterface $when,
        public Level $level,
        public ?User $actor = null
    ) {
    }

    public function withDetail(string $name, mixed $value): static
    {
        $this->details[$name] = $value;

        return $this;
    }

    public function detail(string $name): mixed
    {
        return $this->details[$name];
    }
}
