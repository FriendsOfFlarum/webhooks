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

use FoF\Webhooks\Response;

use function SSNepenthe\ColorUtils\color;

class Adapter extends \FoF\Webhooks\Adapters\Adapter
{
    /**
     * {@inheritdoc}
     */
    public const NAME = 'microsoft-teams';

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
        $color = color($this->settings->get('theme_primary_color'));

        $this->request(
            $url,
            [
                '@context'   => 'https://schema.org/extensions',
                '@type'      => 'MessageCard',
                'themeColor' => $color->getRgb()->toHexString(),

                'title'         => $this->getTitle($response),
                'text'          => $response->getExtraText(),
                'summary'       => $response->title,

                'sections' => [
                    $this->toArray($response),
                ],
            ]
        );
    }

    /**
     * @param Response $response
     *
     * @return array
     */
    public function toArray(Response $response): array
    {
        $user = $response->getAuthorUrl();

        return [
            'title' => $response->title,

            'activityImage'    => $response->author?->avatar_url,
            'activityTitle'    => $response->author?->display_name,
            'activitySubtitle' => $user ? "[$user]($user)" : null,
            'activityText'     => $response->description,

            'potentialAction' => $response->url ? [[
                '@type'   => 'OpenUri',
                'name'    => 'View',
                'targets' => [[
                    'os'  => 'default',
                    'uri' => $response->url,
                ]],
            ]] : [],
        ];
    }

    /**
     * @param string $url
     *
     * @return bool
     */
    public static function isValidURL(string $url): bool
    {
        return preg_match('/^https:\/\/\S+\.office\.com\/webhook(b2)?\/\S+@\S+\/IncomingWebhook\/\S+\/\S+$/i', $url);
    }
}
