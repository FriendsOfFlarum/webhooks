<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Jobs;

use Carbon\Carbon;
use Flarum\Queue\AbstractJob;
use Flarum\Settings\SettingsRepositoryInterface;
use FoF\Webhooks\Action;
use FoF\Webhooks\Adapters\Adapters;
use FoF\Webhooks\Adapters\DeliveryException;
use FoF\Webhooks\Audience;
use FoF\Webhooks\Deliveries;
use FoF\Webhooks\Listener\TriggerListener;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Snapshots\DeletedUser;
use FoF\Webhooks\Snapshots\EventSnapshot;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;
use Throwable;

/**
 * Sends an event to one webhook. Without a webhook, as version 2.0 queued it, it queues a job for each of them.
 *
 * @phpstan-import-type Answers from Audience
 */
class HandleEvent extends AbstractJob
{
    use Localizable;

    /** Seconds before each retry. */
    protected const BACKOFF = [30, 120, 600, 1800];

    protected const LONGEST_DELAY = 3600;

    public int $tries = 5;

    protected EventSnapshot $event;

    /** The same for every attempt, so that a receiver can recognise a repeated delivery. */
    protected string $deliveryId;

    /**
     * @param Answers|null $audience
     */
    public function __construct(protected string $name, object $event, protected ?array $audience = null, protected ?int $webhookId = null)
    {
        parent::__construct();

        $this->event = $event instanceof EventSnapshot ? $event : new EventSnapshot($event);
        $this->deliveryId = (string) Str::uuid();
    }

    public function name(): string
    {
        return $this->name;
    }

    public function handle(): void
    {
        $deliveries = resolve(Deliveries::class);
        $this->event->occurredAt ??= $this->job?->payload()['createdAt'] ?? Carbon::now()->getTimestamp();

        if ($this->webhookId === null) {
            $deliveries->queue($this->name, $this->event, $deliveries->subscribers($this->name), $this->audience);

            return;
        }

        $webhook = $deliveries->webhook($this->event, $this->webhookId);

        if (!$webhook || !in_array($this->name, $webhook->getEvents(), true) || !$webhook->isValid()) {
            TriggerListener::debug("{$this->name}: webhook $this->webhookId --> no longer subscribed / invalid URL");

            return;
        }

        try {
            $this->withLocale(
                resolve(SettingsRepositoryInterface::class)->get('default_locale') ?: 'en',
                fn () => $this->send($webhook, $deliveries)
            );
        } catch (DeliveryException $e) {
            $this->retry($e);
        } catch (Throwable $e) {
            $deliveries->logFailure($this->name, $e, $webhook);

            if ($this->isQueued()) {
                $this->fail(DeliveryException::hidingUrl($e, $webhook));
            }
        }
    }

    protected function send(Webhook $webhook, Deliveries $deliveries): void
    {
        $class = TriggerListener::$listeners[$this->name] ?? null;
        $adapter = Adapters::get($webhook->service);

        if (!$class || !$adapter) {
            return;
        }

        /** @var Action $action */
        $action = resolve($class);
        $audience = resolve(Audience::class);

        $event = $deliveries->event($this->event, $webhook->asGuest());
        $audience->import($webhook, $event, $this->audience);

        TriggerListener::debug("{$this->name}: webhook $webhook->id --> handling with $class");

        $response = $action->ignore($webhook, $event) ? null : $action->handle($webhook, $event);

        if (!$response) {
            TriggerListener::debug("{$this->name}: webhook $webhook->id --> ignored event / no response");

            return;
        }

        if ($response->author && (DeletedUser::isNameless($response->author) || !$audience->includesAuthor($webhook, $response->author))) {
            $response->setAuthor(null);
        }

        if (!$response->timestamp) {
            $response->setTimestamp(Carbon::createFromTimestamp($this->event->occurredAt));
        }

        $response->deliveryId = $this->deliveryId;
        $adapter->handle($webhook, $response->withWebhook($webhook));
    }

    /**
     * The sync queue runs the job in the user's request, once: there's no later to try again.
     */
    protected function isQueued(): bool
    {
        return $this->job && !$this->job instanceof SyncJob;
    }

    protected function retry(DeliveryException $e): void
    {
        if (!$this->isQueued()) {
            return;
        }

        $delay = static::BACKOFF[$this->attempts() - 1] ?? null;

        if ($delay === null || $this->attempts() >= $this->tries) {
            $this->fail($e);
        } else {
            $this->release(max($delay, min($e->retryAfter, static::LONGEST_DELAY)));
        }
    }

    public function __serialize(): array
    {
        return [
            'name'       => $this->name,
            'event'      => $this->event,
            'audience'   => $this->audience,
            'webhookId'  => $this->webhookId,
            'deliveryId' => $this->deliveryId,
        ];
    }

    public function __unserialize(array $values): void
    {
        $event = $values['event'];

        if (is_string($event)) {
            // Queued by version 2.0. Also reads what it had in turn from the version before it.
            \Opis\Closure\init(null, true);
            $event = new EventSnapshot(\Opis\Closure\unserialize($event));
            $event->occurredAt = null;
            $event->marksErasure = false;
        }

        $this->name = $values['name'];
        $this->event = $event;
        $this->audience = $values['audience'] ?? null;
        $this->webhookId = $values['webhookId'] ?? null;
        $this->deliveryId = $values['deliveryId'] ?? (string) Str::uuid();
    }
}
