<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Listener;

use Flarum\Foundation\Event\ApplicationBooted;
use Flarum\Post\Event\Posted;
use FoF\Webhooks\Actions;
use FoF\Webhooks\Audience;
use FoF\Webhooks\Deliveries;
use FoF\Webhooks\Snapshots\EventSnapshot;
use Illuminate\Contracts\Events\Dispatcher;
use Throwable;

class TriggerListener
{
    /**
     * @var array<string, string>
     */
    public static ?array $listeners = null;

    protected static ?bool $isDebugging = null;

    public function __construct(protected Deliveries $deliveries, protected Audience $audience)
    {
        if (self::$listeners === null) {
            self::setupDefaultListeners();
        }
    }

    /**
     * Subscribes to the Flarum events, once every extension has: their listeners may still change the subject.
     *
     * @param Dispatcher $events
     */
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(ApplicationBooted::class, fn () => $events->listen(array_keys(self::$listeners), [$this, 'run']));
    }

    public function run(object $event): void
    {
        $name = $event::class;

        try {
            $webhooks = $this->deliveries->subscribers($name);

            if ($webhooks->isEmpty()) {
                return;
            }

            $answers = $this->audience->export($event);

            // Actions of other extensions decide for themselves which webhooks an event is for.
            if ($answers && str_starts_with(self::$listeners[$name], 'FoF\\Webhooks\\Actions\\')) {
                // The first post of a discussion is announced with it.
                $webhooks = $event instanceof Posted && $event->post->number === 1
                    ? $webhooks->take(0)
                    : $this->audience->filter($webhooks, $event, $answers);
            }

            if ($webhooks->isEmpty()) {
                return;
            }

            self::debug("$name: queuing for {$webhooks->count()} webhooks");

            $this->deliveries->queue($name, new EventSnapshot($event), $webhooks, $answers);
        } catch (Throwable $e) {
            $this->deliveries->logFailure($name, $e);
        }
    }

    public static function setupDefaultListeners(): void
    {
        self::addListener(Actions\Discussion\Deleted::class);
        self::addListener(Actions\Discussion\Hidden::class);
        self::addListener(Actions\Discussion\Renamed::class);
        self::addListener(Actions\Discussion\Restored::class);
        self::addListener(Actions\Discussion\Started::class);

        self::addListener(Actions\Group\Created::class);
        self::addListener(Actions\Group\Renamed::class);
        self::addListener(Actions\Group\Deleted::class);

        self::addListener(Actions\Post\Posted::class);
        self::addListener(Actions\Post\Revised::class);
        self::addListener(Actions\Post\Hidden::class);
        self::addListener(Actions\Post\Restored::class);
        self::addListener(Actions\Post\Deleted::class);
        self::addListener(Actions\Post\Approved::class);

        self::addListener(Actions\User\Renamed::class);
        self::addListener(Actions\User\Registered::class);
        self::addListener(Actions\User\Deleted::class);
    }

    public static function addListener(string $action): void
    {
        $clazz = @constant("$action::EVENT");

        if (isset($clazz) && class_exists($clazz)) {
            self::$listeners[$clazz] = $action;
        } elseif (!isset($clazz)) {
            echo "$action::EVENT does not exist";
        }
    }

    public static function debug(string $message): void
    {
        if (is_null(self::$isDebugging)) {
            self::$isDebugging = (bool) (int) resolve('flarum.settings')->get('fof-webhooks.debug');
        }

        if (self::$isDebugging) {
            resolve('log')->info('[fof/webhooks] #DEBUG# '.$message);
        }
    }
}
