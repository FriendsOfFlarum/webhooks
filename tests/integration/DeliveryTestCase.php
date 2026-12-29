<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Tests\integration;

use Flarum\Extend;
use FoF\Webhooks\Jobs\HandleEvent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\WorkerOptions;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;

abstract class DeliveryTestCase extends WebhooksTestCase
{
    protected ?TestHandler $log = null;

    /** @var string[] The errors of jobs that failed for good, as stored with them. */
    protected array $failed = [];

    protected function useDatabaseQueue(): void
    {
        $this->config('queue.driver', 'database');
        $this->extend((new Extend\Event())->listen(JobFailed::class, function (JobFailed $event) {
            $this->failed[] = (string) $event->exception;
        }));
    }

    protected function queueCommand(string $command, array $payload = []): void
    {
        $this->app()->getContainer()->make('flarum.queue.connection')->pushRaw(json_encode($payload + [
            'uuid'     => 'x', 'displayName' => HandleEvent::class, 'job' => 'Illuminate\Queue\CallQueuedHandler@call',
            'maxTries' => null, 'data' => ['commandName' => HandleEvent::class, 'command' => $command],
        ]));
    }

    /** Written out, as the current class serializes itself differently. */
    protected function queueAs20(object $event, array $payload = []): void
    {
        $this->queueCommand(
            'O:'.strlen(HandleEvent::class).':"'.HandleEvent::class.'":2:{'
                .serialize('name').serialize($event::class)
                .serialize('event').serialize(\Opis\Closure\serialize($event)).'}',
            $payload
        );
    }

    protected function captureLog(): void
    {
        $this->log = new TestHandler();
        $this->app()->getContainer()->make('log')->pushHandler($this->log);
    }

    protected function logged(): string
    {
        return implode("\n", array_map(fn (LogRecord $record) => $record->message, $this->log->getRecords()));
    }

    protected function jobs(): array
    {
        return $this->database()->table('queue_jobs')->where('payload', 'like', '%HandleEvent%')->orderBy('id')->get()->all();
    }

    /**
     * Runs the queued deliveries, once each, whether or not they are due. Without core's own jobs: one that fails would
     * abort the transaction the test runs in on PostgreSQL.
     */
    protected function work(): void
    {
        $container = $this->app()->getContainer();
        $this->database()->table('queue_jobs')->where('payload', 'not like', '%HandleEvent%')->delete();
        $this->database()->table('queue_jobs')->update(['available_at' => 0]);

        for ($i = $this->database()->table('queue_jobs')->count(); $i > 0; $i--) {
            $container->make('queue.worker')->runNextJob('flarum', 'default', new WorkerOptions());
        }
    }

    public static function queues(): array
    {
        return ['sync' => [false], 'worker' => [true]];
    }
}
