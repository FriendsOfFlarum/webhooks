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

use Flarum\Discussion\Event\Started;
use Flarum\Group\Group;
use Flarum\Post\Event\Posted;
use FoF\Webhooks\Models\Webhook;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class WebhookResourceTest extends WebhooksTestCase
{
    private function webhookRequest(string $method, string $path = '', array $attributes = []): array
    {
        $response = $this->apiResponse($method, "/fof-webhooks$path", $attributes ? 'fof-webhooks' : null, $attributes);
        $body = (string) $response->getBody();

        $this->assertContains($response->getStatusCode(), [200, 201], $body);

        return json_decode($body, true)['data'];
    }

    public static function tagIds(): array
    {
        return [
            'several tags' => [['1', '3'], ['1', '3']],
            'one tag'      => [['1'], ['1']],
            'no tags'      => [[], []],
            'null'         => [null, []],
        ];
    }

    #[Test]
    #[DataProvider('tagIds')]
    public function tags_can_be_set_when_creating(?array $tagId, array $expected): void
    {
        $created = $this->webhookRequest('POST', '', [
            'service' => 'slack',
            'url'     => 'https://webhooks.test/new',
            'tagId'   => $tagId,
        ]);

        $this->assertSame($expected, $created['attributes']['tagId']);
        $this->assertSame($expected, Webhook::query()->findOrFail($created['id'])->tag_id);
    }

    #[Test]
    #[DataProvider('tagIds')]
    public function tags_can_be_changed(?array $tagId, array $expected): void
    {
        $this->webhook('hook', Group::GUEST_ID, ['tag_id' => '["3"]']);

        $updated = $this->webhookRequest('PATCH', '/1', ['tagId' => $tagId]);

        $this->assertSame($expected, $updated['attributes']['tagId']);
        $this->assertSame($expected, Webhook::query()->findOrFail(1)->tag_id);
    }

    #[Test]
    public function events_are_stored_and_listed(): void
    {
        $this->webhook('hook', Group::GUEST_ID, ['events' => '[]']);

        $this->webhookRequest('PATCH', '/1', ['events' => [Started::class, Posted::class]]);

        $this->assertSame([Started::class, Posted::class], $this->webhookRequest('GET')[0]['attributes']['events']);
        $this->assertSame([Started::class, Posted::class], Webhook::query()->findOrFail(1)->getEvents());
    }

    public static function invalidAttributes(): array
    {
        return [
            'service'                   => [['service' => str_repeat('x', 256)]],
            'url'                       => [['url' => 'https://webhooks.test/'.str_repeat('x', 500)]],
            'extra text'                => [['extraText' => str_repeat('x', 257)]],
            'name'                      => [['name' => str_repeat('x', 129)]],
            'fractional content length' => [['maxPostContentLength' => 10.5]],
            'boolean content length'    => [['maxPostContentLength' => true]],
            'too large content length'  => [['maxPostContentLength' => 2147483648]],
            'tags that are not a list'  => [['tagId' => ['a' => '1']]],
        ];
    }

    #[Test]
    #[DataProvider('invalidAttributes')]
    public function values_that_do_not_fit_their_column_are_refused(array $attributes): void
    {
        $this->webhook('hook', Group::GUEST_ID);

        $this->assertSame(422, $this->api('PATCH', '/fof-webhooks/1', 'fof-webhooks', $attributes));
    }

    public static function errors(): array
    {
        return [
            'long'        => [str_repeat('x', 600), str_repeat('x', 200)],
            'wide'        => [str_repeat('あ', 200), str_repeat('あ', 200)],
            'multibyte'   => [str_repeat('é', 600), str_repeat('é', 200)],
            'not UTF-8'   => ["caf\xE9 closed", 'caf? closed'],
            'a null byte' => ["nul\0byte", 'nulbyte'],
        ];
    }

    #[Test]
    #[DataProvider('errors')]
    public function errors_from_the_receiver_are_stored(string $body, string $expected): void
    {
        $this->response = new Response(500, [], $body);
        $this->webhook('hook', Group::GUEST_ID);

        $this->assertSame(200, $this->api('PATCH', '/discussions/1', 'discussions', ['title' => 'New title']));

        $error = Webhook::query()->findOrFail(1)->error;

        $this->assertStringContainsString($expected, $error);
        $this->assertLessThanOrEqual(255, mb_strlen($error));
    }
}
