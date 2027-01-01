<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters\Discord;

use FoF\Webhooks\Helpers\Text;
use FoF\Webhooks\Response;

class Adapter extends \FoF\Webhooks\Adapters\Adapter
{
    /**
     * {@inheritdoc}
     */
    public const NAME = 'discord';

    protected ?string $exception = DiscordException::class;

    /**
     * Sends a message through the webhook.
     *
     * @param string   $url
     * @param Response $response
     *
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public function send(string $url, Response $response): void
    {
        $this->request($url, [
            'username'         => Text::limit($this->getTitle($response), 80),
            'content'          => $response->getExtraText(),
            // The content is only what the admin entered.
            'allowed_mentions' => ['parse' => $response->getExtraText() ? ['everyone', 'roles', 'users'] : []],
            'embeds'           => [
                $this->toArray($response),
            ],
        ]);
    }

    /**
     * @param Response $response
     *
     * @return array
     */
    public function toArray(Response $response): array
    {
        return [
            'title'       => Text::limit($response->title ?? '', 256),
            'url'         => $response->url,
            'description' => ($response->description ?? '') !== '' ? Text::limit($response->description, 4096) : null,
            'author'      => $response->author?->exists ? [
                'name'     => Text::limit($response->author->display_name, 256),
                'url'      => $response->getAuthorUrl(),
                'icon_url' => $response->author->avatar_url,
            ] : null,
            'color'         => $response->getColor(),
            'fields'        => $response->getIncludeTags() ? [
                [
                    'name'    => $this->label('tags'),
                    'value'   => Text::limit(implode(', ', $response->getTags()), 1024),
                ],
            ] : null,
            'timestamp' => $response->timestamp,
            'type'      => 'rich',
        ];
    }

    /**
     * @param string $url
     *
     * @return bool
     */
    public static function isValidURL(string $url): bool
    {
        // Whoever reads the URL can post to the channel, so Discord's own need https.
        // Other services accept its format too, some of them on a local network.
        $isDiscord = preg_match('~(?:^|\.)discord(?:app)?\.com\.?$~i', parse_url($url, PHP_URL_HOST) ?: '');

        return static::hasSchemeAndHost($url, 'https', ...($isDiscord ? [] : ['http']));
    }

    public static function isExpectedURL(string $url): bool
    {
        return (bool) preg_match('~^https://(?:\w+\.)?discord(?:app)?\.com/api/(?:v\d+/)?webhooks/\d+/[^/?#]+/?(?:[?#]|$)~i', $url);
    }
}
