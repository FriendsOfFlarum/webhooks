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

use FoF\Webhooks\Adapters\Adapter;
use FoF\Webhooks\Adapters\Slack\SlackException;
use FoF\Webhooks\Response;

class RecordingAdapter extends Adapter
{
    public const NAME = 'recording';

    protected ?string $exception = SlackException::class;

    public function send(string $url, Response $response): void
    {
        $this->request($url, ['delivery' => $response->deliveryId, 'event' => $response->event::class, 'attachments' => [$this->toArray($response)]]);
    }

    public function toArray(Response $response): array
    {
        return ['title' => $response->title, 'text' => $response->description];
    }

    public static function isValidURL(string $url): bool
    {
        return true;
    }
}
