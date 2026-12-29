<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters;

use FoF\Webhooks\Models\Webhook;
use RuntimeException;
use Throwable;

/**
 * A delivery that failed. Its text is stored with failed jobs, so it doesn't contain the URL, and neither does it refer
 * to the exception that does.
 */
class DeliveryException extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfter = 0)
    {
        parent::__construct($message);
    }

    public static function hidingUrl(Throwable $e, Webhook $webhook, int $retryAfter = 0): self
    {
        return new self($webhook->hideUrl(sprintf('%s: %s in %s:%d', $e::class, $e->getMessage(), $e->getFile(), $e->getLine())), $retryAfter);
    }
}
