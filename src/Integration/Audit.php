<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Integration;

use Flarum\Audit\AuditLogger;
use FoF\Webhooks\Models\Webhook;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;

/**
 * Records in the audit log who changes where the forum sends its events. It names the settings that changed, but not
 * their values: the URL and the secret are credentials.
 */
class Audit
{
    /** @var string[] */
    public static array $actions = ['fof_webhook.created', 'fof_webhook.updated', 'fof_webhook.deleted'];

    public function __invoke(Container $container): void
    {
        $events = $container->make(Dispatcher::class);

        $events->listen('eloquent.created: '.Webhook::class, fn (Webhook $webhook) => $this->log('created', $webhook));
        $events->listen('eloquent.deleted: '.Webhook::class, fn (Webhook $webhook) => $this->log('deleted', $webhook));
        $events->listen('eloquent.updated: '.Webhook::class, function (Webhook $webhook): void {
            // Deliveries store the error.
            $changed = array_values(array_diff(array_keys($webhook->getChanges()), ['error']));
            sort($changed);

            if ($changed) {
                $this->log('updated', $webhook, ['keys' => $changed]);
            }
        });
    }

    /**
     * @param array<string, mixed> $details
     */
    protected function log(string $action, Webhook $webhook, array $details = []): void
    {
        AuditLogger::log("fof_webhook.$action", [
            'webhook_id' => (int) $webhook->id,
            'webhook'    => $webhook->name ?: $webhook->service,
            'service'    => $webhook->service,
        ] + $details);
    }
}
