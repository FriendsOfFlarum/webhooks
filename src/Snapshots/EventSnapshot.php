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

use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * An event as a queued job carries it: its own values, and the attributes of the models it refers to that Capture
 * doesn't leave out. They're for models that no longer exist when it's restored: the others are loaded again.
 */
class EventSnapshot
{
    public readonly string $id;

    /** A Unix time. Null for what earlier versions queued. */
    public ?int $occurredAt = null;

    /** Whether it leaves out who was erased. What earlier versions queued doesn't. */
    public bool $marksErasure = false;

    protected mixed $event;

    /** @var ModelSnapshot[] */
    protected array $reloaded;

    public function __construct(object $event)
    {
        $this->id = (string) Str::uuid();
        $this->occurredAt = Carbon::now()->getTimestamp();
        $this->marksErasure = true;
        $capture = new Capture();
        $this->event = $capture->value($event);
        $this->reloaded = $capture->reloaded();
    }

    public function restore(bool $currentNames = false): object
    {
        return (new Restore($this->reloaded, $currentNames, $this->marksErasure))->value($this->event);
    }
}
