<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Extend;

use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Flarum\Foundation\ContainerUtil;
use FoF\Webhooks\Action;
use FoF\Webhooks\Adapters\Adapter;
use FoF\Webhooks\Adapters\Adapters;
use FoF\Webhooks\Adapters\Json\Payload;
use FoF\Webhooks\Listener\TriggerListener;
use Illuminate\Contracts\Container\Container;

class FoFWebhooksExtender implements ExtenderInterface
{
    private array $listeners = [];
    private array $adapters = [];
    protected array $payloads = [];

    public function __construct()
    {
    }

    /**
     * @param string|Action $action
     *
     * @return $this
     */
    public function listener(Action|string $action): self
    {
        $clazz = @constant("$action::EVENT");

        if (isset($clazz)) {
            $this->listeners[$clazz] = $action;
        }

        return $this;
    }

    /**
     * @param string|Adapter $adapter
     *
     * @return $this
     */
    public function adapter(Adapter|string $adapter): self
    {
        $name = @constant("$adapter::NAME");

        if (isset($name)) {
            $this->adapters[$name] = $adapter;
        }

        return $this;
    }

    /**
     * Adds data to what the JSON adapter sends, under `extensions.<ID of your extension>`.
     *
     * The callback gets the FoF\Webhooks\Response and the FoF\Webhooks\Models\Webhook, and returns the data, or null to
     * add nothing to this event. It must leave out what guests can't see when `$webhook->asGuest()`.
     *
     * @param (callable(\FoF\Webhooks\Response, \FoF\Webhooks\Models\Webhook): ?array<string, mixed>)|class-string $callback
     *
     * @return $this
     */
    public function payload(callable|string $callback): self
    {
        $this->payloads[] = $callback;

        return $this;
    }

    public function extend(Container $container, ?Extension $extension = null): void
    {
        if (TriggerListener::$listeners === null) {
            TriggerListener::setupDefaultListeners();
        }

        foreach ($this->listeners as $action) {
            TriggerListener::addListener($action);
        }

        foreach ($this->adapters as $name => $adapter) {
            Adapters::add($name, $adapter);
        }

        if ($this->payloads) {
            $container->extend(Payload::ADDITIONS, fn (array $additions) => [
                ...$additions,
                // The forum's own extend.php has no ID.
                ...array_map(fn ($callback) => [$extension?->getId() ?? 'local', ContainerUtil::wrapCallback($callback, $container)], $this->payloads),
            ]);
        }
    }
}
