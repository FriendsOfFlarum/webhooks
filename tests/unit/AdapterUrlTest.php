<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Tests\unit;

use FoF\Webhooks\Adapters\Discord\Adapter as Discord;
use FoF\Webhooks\Adapters\Json\Adapter as Json;
use FoF\Webhooks\Adapters\MicrosoftTeams\Adapter as Teams;
use FoF\Webhooks\Adapters\Slack\Adapter as Slack;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

class AdapterUrlTest extends TestCase
{
    public static function urls(): array
    {
        $legacy = '/workflows/0a1b/triggers/manual/paths/invoke?api-version=2016-06-01&sp=%2Ftriggers%2Fmanual%2Frun&sv=1.0&sig=abc';
        $current = '/powerautomate/automations/direct/workflows/0a1b/triggers/manual/paths/invoke?api-version=1&sp=%2Ftriggers%2Fmanual%2Frun&sv=1.0&sig=abc';

        return [
            'slack'                     => [Slack::class, 'https://hooks.slack.com/services/T0/B0/x', true],
            'slack, compatible service' => [Slack::class, 'https://chat.example.com/hooks/x', true],
            'slack, on a local network' => [Slack::class, 'http://chat.local:8065/hooks/x', true],
            'slack, blank'              => [Slack::class, '', false],
            'slack, no scheme'          => [Slack::class, 'hooks.slack.com/services/T0/B0/x', false],
            'slack, no host'            => [Slack::class, 'https:///services/T0/B0/x', false],
            'slack, other scheme'       => [Slack::class, 'ftp://hooks.slack.com/x', false],

            'json'                      => [Json::class, 'https://example.com/hook?key=1', true],
            'json, only a host'         => [Json::class, 'https://example.com', true],
            'json, port'                => [Json::class, 'HTTPS://example.com:8443/hook', true],
            'json, IP address'          => [Json::class, 'https://192.0.2.1/hook', true],
            'json, other alphabet'      => [Json::class, 'https://exämple.com/hök', true],
            'json, not https'           => [Json::class, 'http://example.com/hook', false],
            'json, no host'             => [Json::class, 'https:///hook', false],
            'json, blank'               => [Json::class, '', false],
            'json, leading text'        => [Json::class, 'x https://example.com', false],

            'teams, power platform'     => [Teams::class, "https://default0a1b.2c.environment.api.powerplatform.com:443$current", true],
            'teams, without the port'   => [Teams::class, "https://default0a1b.2c.environment.api.powerplatform.com$current", true],
            'teams, logic apps'         => [Teams::class, "https://prod-12.westeurope.logic.azure.com:443$legacy", true],
            'teams, GCC'                => [Teams::class, "https://a.1.environment.api.gov.powerplatform.microsoft.us$current", true],
            'teams, GCC High'           => [Teams::class, "https://a.1.environment.api.high.powerplatform.microsoft.us$current", true],
            'teams, DoD'                => [Teams::class, "https://a.1.environment.api.appsplatform.us$current", true],
            'teams, China'              => [Teams::class, "https://a.1.environment.api.powerplatform.partner.microsoftonline.cn$current", true],
            'teams, logic apps US'      => [Teams::class, "https://prod-1.usgovtexas.logic.azure.us:443$legacy", true],
            'teams, logic apps China'   => [Teams::class, "https://prod-1.chinaeast2.logic.azure.cn:443$legacy", true],
            'teams, retired connector'  => [Teams::class, 'https://example.webhook.office.com/webhookb2/a@b/IncomingWebhook/c/d', false],
            'teams, host in the path'   => [Teams::class, "https://example.com/x.logic.azure.com$legacy", false],
            'teams, old host in path'   => [Teams::class, 'https://example.com/x.office.com/webhookb2/a@b/IncomingWebhook/c/d', false],
            'teams, host as user name'  => [Teams::class, "https://prod-12.logic.azure.com@example.com$legacy", false],
            'teams, longer host'        => [Teams::class, "https://prod-12.logic.azure.com.example.com$legacy", false],
            'teams, similar host'       => [Teams::class, "https://notlogic.azure.com$legacy", false],
            'teams, no subdomain'       => [Teams::class, "https://logic.azure.com$legacy", false],
            'teams, not https'          => [Teams::class, "http://prod-12.westeurope.logic.azure.com$legacy", false],
            'teams, other path'         => [Teams::class, 'https://prod-12.westeurope.logic.azure.com/', false],
            'teams, similar path'       => [Teams::class, 'https://prod-12.westeurope.logic.azure.com/notworkflows/0a1b', false],
            'teams, path in the query'  => [Teams::class, 'https://prod-12.westeurope.logic.azure.com/other?x=/workflows/0a1b', false],
            'teams, no workflow'        => [Teams::class, 'https://prod-12.westeurope.logic.azure.com/workflows/?x=1', false],
            'teams, line break'         => [Teams::class, "https://prod-12.westeurope.logic.azure.com$legacy\n", false],
        ];
    }

    #[Test]
    #[DataProvider('urls')]
    public function it_recognises_the_urls_of_each_service(string $adapter, string $url, bool $valid): void
    {
        $this->assertSame($valid, $adapter::isValidURL($url));
    }

    public static function discordUrls(): array
    {
        return [
            'its own'          => ['https://discord.com/api/webhooks/123/token', true, true],
            'old domain'       => ['https://discordapp.com/api/webhooks/123/token', true, true],
            'canary'           => ['https://canary.discord.com/api/webhooks/123/token', true, true],
            'thread'           => ['https://discord.com/api/webhooks/123/token?thread_id=4', true, true],
            'API version'      => ['https://discord.com/api/v10/webhooks/123/token', true, true],
            'no token'         => ['https://discord.com/api/webhooks/123/', true, false],
            'no token, thread' => ['https://discord.com/api/webhooks/123/?thread_id=4', true, false],
            'other endpoint'   => ['https://discord.com/api/webhooks/123/token/slack', true, false],
            'other service'    => ['https://chat.example.com/hooks/x', true, false],
            'local network'    => ['http://chat.local:8065/hooks/x', true, false],
            'host in the path' => ['http://example.com/discord.com/api/webhooks/123/token', true, false],
            'longer host'      => ['http://discord.com.example.com/api/webhooks/123/token', true, false],
            'not https'        => ['http://discord.com/api/webhooks/123/token', false, false],
            'canary, no https' => ['HTTP://canary.discord.com:80/api/webhooks/123/token', false, false],
            'user, no https'   => ['http://user@discord.com/api/webhooks/123/token', false, false],
            'dot, no https'    => ['http://discord.com./api/webhooks/123/token', false, false],
            'host as user'     => ['http://discord.com:x@chat.local/hooks/x', true, false],
            'no scheme'        => ['discord.com/api/webhooks/123/token', false, false],
            'no host'          => ['https:///api/webhooks/123/token', false, false],
            'other scheme'     => ['ftp://discord.com/api/webhooks/123/token', false, false],
        ];
    }

    #[Test]
    #[DataProvider('discordUrls')]
    public function it_accepts_other_urls_than_those_of_discord(string $url, bool $valid, bool $expected): void
    {
        $this->assertSame([$valid, $expected], [Discord::isValidURL($url), Discord::isExpectedURL($url)]);
    }

    #[Test]
    public function services_expect_any_valid_url_by_default(): void
    {
        $this->assertTrue(Slack::isExpectedURL('https://chat.example.com/hooks/x'));
    }
}
