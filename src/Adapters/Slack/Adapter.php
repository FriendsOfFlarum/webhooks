<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters\Slack;

use FoF\Webhooks\Helpers\Text;
use FoF\Webhooks\Response;

class Adapter extends \FoF\Webhooks\Adapters\Adapter
{
    /**
     * {@inheritdoc}
     */
    public const NAME = 'slack';

    /**
     * {@inheritdoc}
     */
    protected ?string $exception = SlackException::class;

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
            'username'    => $this->getTitle($response),
            'icon_url'    => $this->getAvatarUrl(),
            'text'        => $response->getExtraText(),
            'attachments' => [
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
        $author = $response->author?->exists ? $response->author->display_name : null;
        $summary = ($response->description ?? '') === '' ? $response->title : $response->description;

        $data = [
            'fallback'   => $this->escape(implode(' - ', array_filter([$summary, $author], fn (?string $part) => $part !== null))),
            'color'      => $this->color($response->color),
            'title'      => $this->escape($response->title),
            'title_link' => $response->url,
            'text'       => $this->escape($response->description),
            'footer'     => $this->escape(Text::limit($this->settings->get('forum_title') ?? '', 300)),
            'fields'     => $response->getIncludeTags() ? [
                [
                    // Slack escapes this one itself.
                    'title' => $this->label('tags'),
                    'value' => $this->escape(implode(', ', $response->getTags())),
                    'short' => false,
                ],
            ] : null,
        ];

        if ($author !== null) {
            $data['author_name'] = $this->escape($author);
            $data['author_link'] = $response->getAuthorUrl();
            $data['author_icon'] = $response->author->avatar_url;
        }

        return $data;
    }

    /**
     * Slack also has colours with a name, such as "danger".
     */
    protected function color(?string $color): ?string
    {
        return $color && ctype_xdigit($color) ? "#$color" : $color;
    }

    /**
     * Without this, members could write mentions and links with other addresses than they show.
     *
     * @link https://docs.slack.dev/messaging/formatting-message-text/#escaping
     */
    protected function escape(?string $text): ?string
    {
        return $text === null ? null : htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE);
    }

    /**
     * @param string $url
     *
     * @return bool
     */
    public static function isValidURL(string $url): bool
    {
        // Other services accept Slack's format too, some of them on a local network.
        return static::hasSchemeAndHost($url, 'http', 'https');
    }
}
