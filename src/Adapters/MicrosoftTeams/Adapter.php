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
        $extraText = $response->getExtraText() ?? '';
        $before = array_values(array_filter([
            $this->text($this->getTitle($response), ['isSubtle' => true]),
            // The admin's own text can have Markdown, which only a TextBlock supports.
            $extraText === '' ? null : ['type' => 'TextBlock', 'text' => $extraText, 'wrap' => true],
            $this->text($response->title ?? '', ['weight' => 'Bolder', 'size' => 'Medium']),
            $this->author($response),
        ]));
        $after = $response->getIncludeTags() ? [$this->tags($response->getTags())] : [];
        $card = [
            '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
            'type'    => 'AdaptiveCard',
            'version' => '1.2',
            'body'    => [...$before, ...$after],
            'actions' => $response->url ? [$this->link($response->url) + ['title' => $this->label('view')]] : [],
        ];

        $lines = $this->lines($response->description ?? '', static::MAX_SIZE - strlen($this->encode($card)));
        $card['body'] = [...$before, ...$lines, ...$after];

        return $card;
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
     *
     * @param int $room In bytes, for all of them
     */
    protected function lines(string $text, int $room): array
    {
        $elements = [];
        $spacing = 'Default';
        // For the ellipsis of a line that is followed by one that doesn't fit at all.
        $room -= strlen('…');

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            if (trim($line) === '') {
                $spacing = 'Default';

                continue;
            }

            $element = $this->text($line) + ['spacing' => $spacing];
            $size = strlen($this->encode($element)) + 1;

            if ($size > $room) {
                return $this->endWith($elements, $line, $spacing, $room);
            }

            $elements[] = $element;
            $spacing = 'None';
            $room -= $size;
        }

        return $elements;
    }

    /**
     * Adds what fits of the last line.
     */
    protected function endWith(array $elements, string $line, string $spacing, int $room): array
    {
        // A character is at least one byte.
        $length = min(mb_strlen($line), $room);

        while ($length > 1) {
            $element = $this->text(Text::limit($line, $length)) + ['spacing' => $spacing];
            $size = strlen($this->encode($element)) + 1;

            if ($size <= $room) {
                return [...$elements, $element];
            }

            $length = min($length - 1, intdiv($length * $room, $size));
        }

        if ($elements) {
            $elements[array_key_last($elements)]['inlines'][0]['text'] .= '…';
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
        $element['inlines'][] = ['type' => 'TextRun', 'text' => Text::limit(implode(', ', $names), 1024)];

        return $element;
    }

    protected function link(string $url): array
    {
        return ['type' => 'Action.OpenUrl', 'url' => $url];
    }

    /**
     * Not the *.webhook.office.com URLs of connectors, which Microsoft shut down in May 2026.
     */
    public static function isValidURL(string $url): bool
    {
        $hosts = implode('|', array_map(preg_quote(...), self::HOSTS));

        return (bool) preg_match("~^https://(?:[a-z0-9-]+\.)+(?:$hosts)(?::443)?/(?:[^\s?#]*/)?workflows/[^\s?#/]\S*\z~i", $url);
    }
}
