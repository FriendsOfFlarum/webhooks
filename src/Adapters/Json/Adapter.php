<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters\Json;

use Flarum\Extension\ExtensionManager;
use Flarum\Http\UrlGenerator;
use FoF\Webhooks\Response;
use SensitiveParameter;

/**
 * For any receiver: the event as data, which it can check came from the forum.
 */
class Adapter extends \FoF\Webhooks\Adapters\Adapter
{
    public const NAME = 'json';

    public function send(string $url, Response $response): void
    {
        $payload = $this->toArray($response);
        $body = $this->encode($payload);
        $secret = $response->getWebhook()?->secret;

        $this->post($url, $body, [
            'User-Agent'        => $this->userAgent(),
            'X-Flarum-Event'    => $payload['event'],
            'X-Flarum-Delivery' => $payload['delivery'],
        ] + ($secret ? ['X-Flarum-Signature-256' => static::sign($body, $secret)] : []));
    }

    public function toArray(Response $response): array
    {
        return resolve(Payload::class)->build($response);
    }

    /**
     * In the format GitHub uses, which receivers may already have code for.
     */
    public static function sign(string $body, #[SensitiveParameter] string $secret): string
    {
        return 'sha256='.hash_hmac('sha256', $body, $secret);
    }

    protected function userAgent(): string
    {
        $version = resolve(ExtensionManager::class)->getExtension('fof-webhooks')?->getVersion() ?: 'dev';

        // That of a branch can have characters a product version can't.
        return sprintf('Flarum-Webhooks/%s (+%s)', preg_replace('/[^\w.+-]/', '-', $version), resolve(UrlGenerator::class)->to('forum')->base());
    }

    public static function isValidURL(string $url): bool
    {
        return static::hasSchemeAndHost($url, 'https');
    }
}
