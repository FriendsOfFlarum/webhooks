<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters\MicrosoftTeams;

use FoF\Webhooks\Helpers\Text;
use FoF\Webhooks\Response;

/**
 * Sends Adaptive Cards to a Teams workflow. It also accepts the older MessageCard, but not with buttons.
 *
 * @link https://learn.microsoft.com/en-us/connectors/teams/#when-a-teams-webhook-request-is-received
 */
class Adapter extends \FoF\Webhooks\Adapters\Adapter
{
    /**
     * {@inheritdoc}
     */
    public const NAME = 'microsoft-teams';

    /**
     * Where workflows are, in each of Microsoft's clouds.
     *
     * @link https://learn.microsoft.com/en-us/power-automate/ip-address-configuration#allow-users-on-your-network-to-use-when-an-http-request-is-received-trigger
     */
    protected const HOSTS = [
        'api.powerplatform.com',
        'api.gov.powerplatform.microsoft.us',
        'api.high.powerplatform.microsoft.us',
        'api.appsplatform.us',
        'api.powerplatform.partner.microsoftonline.cn',
        'logic.azure.com',
        'logic.azure.us',
        'logic.azure.cn',
    ];

    /** Teams refuses messages over 28 KB. */
    protected const MAX_SIZE = 27000;

    /**
     * {@inheritdoc}
     */
    protected ?string $exception = TeamsException::class;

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
            'type'        => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl'  => null,
                'content'     => $this->toArray($response),
            ]],
        ]);
    }

    /**
     * @param Response $response
     *
     * @return array
     */
    public function toArray(Response $response): array
    {
        $description = $response->description ?? '';
        $card = $this->card($response, $description);

        for ($length = mb_strlen($description); $length > 1 && $this->size($card) > static::MAX_SIZE;) {
            $length = intdiv($length * 4, 5);
            $card = $this->card($response, Text::limit($description, $length));
        }

        return $card;
    }

    protected function card(Response $response, string $description): array
    {
        $body = [
            $this->text($this->getTitle($response), ['isSubtle' => true]),
            // The admin's own text can have Markdown, which only a TextBlock supports.
            $response->getExtraText() ? ['type' => 'TextBlock', 'text' => $response->getExtraText(), 'wrap' => true] : null,
            $this->text($response->title ?? '', ['weight' => 'Bolder', 'size' => 'Medium']),
            $this->author($response),
            ...$this->lines($description),
            $response->getIncludeTags() ? $this->tags($response->getTags()) : null,
        ];

        return [
            '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
            'type'    => 'AdaptiveCard',
            'version' => '1.2',
            'body'    => array_values(array_filter($body)),
            'actions' => $response->url ? [$this->link($response->url) + ['title' => $this->label('view')]] : [],
        ];
    }

    /**
     * Text without any markup: a TextRun is shown as it is.
     */
    protected function text(string $text, array $style = []): array
    {
        return ['type' => 'RichTextBlock', 'inlines' => [['type' => 'TextRun', 'text' => $text] + $style]];
    }

    /**
     * An element for each line, as the schema doesn't say what a line break does within one.
     */
    protected function lines(string $text): array
    {
        $elements = [];
        $spacing = 'Default';

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            if (trim($line) === '') {
                $spacing = 'Default';

                continue;
            }

            $elements[] = $this->text($line) + ['spacing' => $spacing];
            $spacing = 'None';
        }

        return $elements;
    }

    protected function author(Response $response): ?array
    {
        $author = $response->author;

        if (!$author) {
            return null;
        }

        $url = $response->getAuthorUrl();
        $name = $this->text($author->display_name, $url ? ['selectAction' => $this->link($url)] : []);

        if (!$author->avatar_url) {
            return $name;
        }

        return ['type' => 'ColumnSet', 'columns' => [
            ['type' => 'Column', 'width' => 'auto', 'items' => [
                ['type' => 'Image', 'url' => $author->avatar_url, 'altText' => '', 'size' => 'Small', 'style' => 'Person'],
            ]],
            ['type' => 'Column', 'width' => 'stretch', 'verticalContentAlignment' => 'Center', 'items' => [$name]],
        ]];
    }

    /**
     * @param string[] $names
     */
    protected function tags(array $names): array
    {
        $element = $this->text($this->label('tags').' ', ['weight' => 'Bolder']);
        $element['inlines'][] = ['type' => 'TextRun', 'text' => implode(', ', $names)];

        return $element;
    }

    protected function link(string $url): array
    {
        return ['type' => 'Action.OpenUrl', 'url' => $url];
    }

    protected function size(array $card): int
    {
        return strlen((string) json_encode($card, JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Not the *.webhook.office.com URLs of connectors, which Microsoft shut down in May 2026.
     *
     * @param string $url
     *
     * @return bool
     */
    public static function isValidURL(string $url): bool
    {
        $hosts = implode('|', array_map(preg_quote(...), self::HOSTS));

        return (bool) preg_match("~^https://(?:[a-z0-9-]+\.)+(?:$hosts)(?::443)?/\S*workflows/\S+\z~i", $url);
    }
}
