<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks;

use FoF\Webhooks\Jobs\HandleEvent;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Snapshots\EventSnapshot;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Database\Eloquent\Collection;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * @phpstan-import-type Answers from Audience
 */
class Deliveries
{
    /**
     * Set only while the sync queue runs the jobs of an event, so that they don't each load it.
     *
     * @var array<string, array{webhooks: Collection<int, Webhook>, events: array<int, object>}>
     */
    protected array $shared = [];

    public function __construct(protected Queue $queue, protected LoggerInterface $log)
    {
    }

    /**
     * @return Collection<int, Webhook>
     */
    public function subscribers(string $name): Collection
    {
        return Webhook::query()->orderBy('id')->get()
            ->filter(fn (Webhook $webhook) => in_array($name, $webhook->getEvents(), true) && $webhook->isValid())
            ->load('group');
    }

    /**
     * @param Collection<int, Webhook> $webhooks
     * @param Answers|null             $audience
     */
    public function queue(string $name, EventSnapshot $event, Collection $webhooks, ?array $audience): void
    {
        $jobs = $webhooks->map(fn (Webhook $webhook) => new HandleEvent($name, $event, $audience, (int) $webhook->id));

        (new Webhook())->getConnection()->afterCommit(function () use ($jobs, $event, $webhooks): void {
            $this->shared[$event->id] = ['webhooks' => $webhooks, 'events' => []];

            try {
                foreach ($jobs as $job) {
                    $this->push($job);
                }
            } finally {
                unset($this->shared[$event->id]);
            }
        });
    }

    public function webhook(EventSnapshot $event, int $id): ?Webhook
    {
        return isset($this->shared[$event->id])
            ? $this->shared[$event->id]['webhooks']->find($id)
            : Webhook::query()->with('group')->find($id);
    }

    public function event(EventSnapshot $event, bool $forGuests): object
    {
        return isset($this->shared[$event->id])
            ? $this->shared[$event->id]['events'][(int) $forGuests] ??= $event->restore($forGuests)
            : $event->restore($forGuests);
    }

    public function logFailure(string $name, Throwable $e, ?Webhook $webhook = null): void
    {
        $error = "{$e->getMessage()}\n{$e->getTraceAsString()}";

        $this->log->error(sprintf('[fof/webhooks] %s%s: %s', $name, $webhook ? " > webhook $webhook->id" : '', $webhook?->hideUrl($error) ?? $error));
    }

    protected function push(HandleEvent $job): void
    {
        try {
            $this->queue->push($job);
        } catch (Throwable $e) {
            // What the user did is already stored, and the other webhooks still need their jobs.
            $this->logFailure($job->name(), $e);
        }
    }
}
