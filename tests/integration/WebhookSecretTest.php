<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Tests\integration;

use Flarum\Audit\AuditLog;
use Flarum\Audit\Testing\InteractsWithAuditLog;
use Flarum\Group\Group;
use Flarum\Mcp\Capability\CapabilityRegistry;
use FoF\Webhooks\Models\Webhook;
use Illuminate\Database\QueryException;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class WebhookSecretTest extends DeliveryTestCase
{
    use InteractsWithAuditLog;

    protected const SECRET = 'it-is-a-secret-to-everybody';

    protected function tearDown(): void
    {
        try {
            parent::tearDown();
        } finally {
            $this->tearDownAuditLog();
        }
    }

    protected function apiResponse(string $method, string $path, ?string $type = null, array $attributes = [], array $relationships = []): ResponseInterface
    {
        $response = parent::apiResponse($method, $path, $type, $attributes, $relationships);
        $this->assertStringNotContainsString(self::SECRET, (string) $response->getBody());

        return $response;
    }

    protected function attributes(ResponseInterface $response): array
    {
        $body = json_decode((string) $response->getBody(), true)['data'];

        return $body['attributes'] ?? $body[0]['attributes'];
    }

    protected function secret(int $id = 1): ?string
    {
        return Webhook::query()->findOrFail($id)->secret;
    }

    #[Test]
    public function it_can_be_set_when_adding_a_webhook_but_not_read(): void
    {
        $response = $this->apiResponse('POST', '/fof-webhooks', 'fof-webhooks', ['service' => 'json', 'url' => 'https://webhooks.test/x', 'secret' => self::SECRET]);

        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->assertTrue($this->attributes($response)['hasSecret']);
        $this->assertArrayNotHasKey('secret', $this->attributes($response));
        $this->assertSame(self::SECRET, Webhook::query()->sole()->secret);

        $list = $this->attributes($this->apiResponse('GET', '/fof-webhooks'));
        $this->assertTrue($list['hasSecret']);
        $this->assertArrayNotHasKey('secret', $list);
    }

    #[Test]
    public function it_can_be_kept_replaced_and_cleared(): void
    {
        $this->webhook('hook', Group::GUEST_ID, ['service' => 'json', 'secret' => self::SECRET]);
        $patch = fn (array $attributes) => $this->attributes($this->apiResponse('PATCH', '/fof-webhooks/1', 'fof-webhooks', $attributes))['hasSecret'];

        $this->assertTrue($patch(['name' => 'Bot']));
        $this->assertSame(self::SECRET, $this->secret());

        $this->assertTrue($patch(['secret' => 'another secret, with spaces']));
        $this->assertSame('another secret, with spaces', $this->secret());

        $this->assertFalse($patch(['secret' => null]));
        $this->assertNull($this->secret());
    }

    public static function invalid(): array
    {
        return [
            'blank'             => [''],
            'only spaces'       => [str_repeat(' ', 20)],
            'short'             => ['fifteen-letters'],
            'long'              => [str_repeat('x', 256)],
            'surrounding space' => [self::SECRET.' '],
            'line break'        => [self::SECRET."\n"],
            'not ASCII'         => [str_repeat('é', 20)],
            'null byte'         => [self::SECRET."\0x"],
            'a number'          => [1234567890123456],
            'a list'            => [[self::SECRET]],
        ];
    }

    #[Test]
    #[DataProvider('invalid')]
    public function what_may_not_be_the_same_for_the_receiver_is_refused(mixed $secret): void
    {
        $this->webhook('hook', Group::GUEST_ID, ['service' => 'json', 'secret' => 'the-stored-secret']);

        $this->assertSame(422, $this->api('PATCH', '/fof-webhooks/1', 'fof-webhooks', ['secret' => $secret]));
        $this->assertSame('the-stored-secret', $this->secret());
    }

    #[Test]
    public function only_admins_can_set_it(): void
    {
        $this->webhook('hook', Group::GUEST_ID, ['service' => 'json']);

        $response = $this->send($this->request('PATCH', '/api/fof-webhooks/1', [
            'authenticatedAs' => 2,
            'json'            => ['data' => ['type' => 'fof-webhooks', 'id' => '1', 'attributes' => ['secret' => self::SECRET]]],
        ]));

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull($this->secret());
    }

    #[Test]
    public function it_is_kept_out_of_a_failed_query(): void
    {
        $this->webhook('hook', Group::GUEST_ID, ['service' => 'json']);
        $this->captureLog();
        Webhook::saving(function (Webhook $webhook) {
            throw new QueryException('x', 'update webhooks set secret = ?, url = ?', [$webhook->secret, $webhook->url], new PDOException('gone away'));
        });

        try {
            $this->assertSame(500, $this->api('PATCH', '/fof-webhooks/1', 'fof-webhooks', ['secret' => self::SECRET]));
        } finally {
            Webhook::flushEventListeners();
        }

        $log = implode("\n", array_map(fn ($record) => $record->message.($record->context['exception'] ?? ''), $this->log->getRecords()));
        $this->assertStringContainsString('gone away', $log);
        $this->assertStringNotContainsString(self::SECRET, $log);
        $this->assertStringNotContainsString('webhooks.test/hook', $log);
    }

    #[Test]
    public function it_is_not_in_what_the_admin_page_gets(): void
    {
        $this->webhook('hook', Group::GUEST_ID, ['service' => 'json', 'secret' => self::SECRET]);

        $response = $this->send($this->request('GET', '/admin', ['authenticatedAs' => 1]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString('"json"', (string) $response->getBody());
        $this->assertStringNotContainsString(self::SECRET, (string) $response->getBody());
        $this->assertArrayNotHasKey('secret', Webhook::query()->sole()->toArray());
    }

    #[Test]
    public function assistants_do_not_see_webhooks(): void
    {
        $this->extension('flarum-oauth-provider', 'flarum-mcp');

        $this->assertTrue($this->app()->getContainer()->make(CapabilityRegistry::class)->isHidden('fof-webhooks'));
    }

    #[Test]
    public function changes_are_audited_without_their_values(): void
    {
        $this->extension('flarum-audit');
        $this->setUpAuditLog();

        $this->app();
        $this->database()->table('audit_log')->delete();

        $this->api('POST', '/fof-webhooks', 'fof-webhooks', ['service' => 'json', 'url' => 'https://webhooks.test/x', 'name' => 'Bot', 'secret' => self::SECRET]);
        $webhook = Webhook::query()->sole();
        $this->api('PATCH', "/fof-webhooks/$webhook->id", 'fof-webhooks', ['secret' => 'another-secret-value', 'url' => 'https://webhooks.test/y']);
        $this->api('PATCH', "/fof-webhooks/$webhook->id", 'fof-webhooks', ['name' => 'Bot', 'includeTags' => false, 'usePlainText' => false]);
        // What a delivery stores isn't something an admin did.
        $webhook->refresh()->error = 'HTTP 500';
        $webhook->save();
        $this->api('DELETE', "/fof-webhooks/$webhook->id");

        $logs = AuditLog::query()->orderBy('id')->get();
        $about = ['webhook_id' => $webhook->id, 'webhook' => 'Bot', 'service' => 'json'];

        $this->assertSame(['fof_webhook.created', 'fof_webhook.updated', 'fof_webhook.deleted'], $logs->pluck('action')->all());
        $this->assertEquals([$about, $about + ['keys' => ['secret', 'url']], $about], $logs->pluck('payload')->all());
    }
}
