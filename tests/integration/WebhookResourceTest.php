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

use Flarum\Approval\Event\PostWasApproved;
use Flarum\Discussion\Event\Started;
use Flarum\Group\Group;
use Flarum\Post\Event\Posted;
use FoF\Webhooks\Extend\FoFWebhooksExtender;
use FoF\Webhooks\Listener\TriggerListener;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Tests\integration\Fixtures\RecordingAdapter;
use FoF\Webhooks\Tests\integration\Fixtures\ThingAction;
use FoF\Webhooks\Tests\integration\Fixtures\ThingHappened;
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

    #[Test]
    public function events_can_be_set_when_creating(): void
    {
        $attributes = ['service' => 'slack', 'url' => 'https://webhooks.test/new'];

        $this->assertSame([Posted::class], $this->webhookRequest('POST', '', $attributes + ['events' => [Posted::class]])['attributes']['events']);
        $this->assertSame([], $this->webhookRequest('POST', '', $attributes)['attributes']['events']);
    }

    #[Test]
    public function what_other_extensions_register_is_valid(): void
    {
        $this->extend((new FoFWebhooksExtender())->listener(ThingAction::class)->adapter(RecordingAdapter::class));

        $created = $this->webhookRequest('POST', '', ['service' => 'recording', 'url' => 'https://webhooks.test/new', 'events' => [ThingHappened::class]]);

        $this->assertSame('recording', $created['attributes']['service']);
        $this->assertSame([ThingHappened::class], $created['attributes']['events']);
    }

    #[Test]
    public function what_a_disabled_extension_registered_can_stay_but_not_be_added(): void
    {
        $this->webhook('hook', Group::GUEST_ID, ['service' => 'gone', 'events' => '["Gone\\\\Event"]']);

        $updated = $this->webhookRequest('PATCH', '/1', ['service' => 'gone', 'events' => ['Gone\\Event', Posted::class]]);

        $this->assertSame(['Gone\\Event', Posted::class], $updated['attributes']['events']);
        $this->assertSame(422, $this->api('PATCH', '/fof-webhooks/1', 'fof-webhooks', ['events' => ['Other\\Event']]));
    }

    #[Test]
    public function approval_events_need_the_approval_extension(): void
    {
        $this->extensions = ['fof-webhooks'];
        $this->databaseContent = array_intersect_key($this->databaseContent, ['webhooks' => true]);
        $this->webhook('hook', Group::GUEST_ID, ['events' => '[]']);

        $this->assertSame(422, $this->api('PATCH', '/fof-webhooks/1', 'fof-webhooks', ['events' => [PostWasApproved::class]]));
        $this->assertArrayNotHasKey(PostWasApproved::class, TriggerListener::$listeners);
    }

    public static function blankAttributes(): array
    {
        return [
            'null group'            => ['groupId', null, Group::GUEST_ID],
            'blank group'           => ['groupId', '', Group::GUEST_ID],
            'blank content length'  => ['maxPostContentLength', '', null],
            'blank name'            => ['name', str_repeat(' ', 600), ''],
            'blank extra text'      => ['extraText', str_repeat(' ', 600), ''],
            'blank tags'            => ['tagId', '  ', []],
            'blank events'          => ['events', '  ', []],
            'padded and same tags'  => ['tagId', ['01', '1', 3], ['1', '3']],
            'repeated events'       => ['events', [Posted::class, Posted::class], [Posted::class]],
            'null name'             => ['name', null, ''],
            'surrounding spaces'    => ['name', ' Bot ', 'Bot'],
        ];
    }

    #[Test]
    #[DataProvider('blankAttributes')]
    public function blank_values_are_normalised(string $name, mixed $value, mixed $expected): void
    {
        $this->webhook('hook', Group::ADMINISTRATOR_ID, ['name' => 'Old', 'max_post_content_length' => 5]);

        $this->assertEquals($expected, $this->webhookRequest('PATCH', '/1', [$name => $value])['attributes'][$name]);
        $this->assertEquals($expected, $this->webhookRequest('POST', '', ['service' => 'slack', 'url' => 'https://webhooks.test/new', $name => $value])['attributes'][$name]);
    }

    #[Test]
    public function deleted_tags_can_stay_but_not_be_added(): void
    {
        $this->webhook('hook', Group::GUEST_ID, ['tag_id' => '["404"]']);

        $this->assertSame(['404', '1'], $this->webhookRequest('PATCH', '/1', ['tagId' => ['404', '1']])['attributes']['tagId']);
        $this->assertSame(422, $this->api('PATCH', '/fof-webhooks/1', 'fof-webhooks', ['tagId' => ['404', '405']]));
        $this->assertSame(['1'], $this->webhookRequest('PATCH', '/1', ['tagId' => ['1']])['attributes']['tagId']);
        $this->assertSame(422, $this->api('PATCH', '/fof-webhooks/1', 'fof-webhooks', ['tagId' => ['1', '404']]));
    }

    #[Test]
    public function a_blank_url_does_not_block_other_changes(): void
    {
        $this->webhook('hook', Group::GUEST_ID, ['url' => '']);

        $this->assertSame('Bot', $this->webhookRequest('PATCH', '/1', ['name' => 'Bot'])['attributes']['name']);
    }

    #[Test]
    public function tags_are_not_looked_up_without_the_tags_extension(): void
    {
        $this->extensions = ['fof-webhooks'];
        $this->databaseContent = array_intersect_key($this->databaseContent, ['webhooks' => true]);
        $this->webhook('hook', Group::GUEST_ID, ['tag_id' => '["1"]']);

        $this->assertSame(['1', '2'], $this->webhookRequest('PATCH', '/1', ['tagId' => ['1', '2']])['attributes']['tagId']);
        $this->assertSame(422, $this->api('PATCH', '/fof-webhooks/1', 'fof-webhooks', ['tagId' => ['x']]));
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
            'a tag that is not a list'  => [['tagId' => '1']],
            'tags that are not numbers' => [['tagId' => ['1', 'x']]],
            'tags that are lists'       => [['tagId' => [['1']]]],
            'blank tags'                => [['tagId' => ['']]],
            'too large tags'            => [['tagId' => ['99999999999999999999']]],
            'tags beyond an integer'    => [['tagId' => ['2147483648']]],
            'unknown tags'              => [['tagId' => ['1', '404']]],
            'events as a string'        => [['events' => 'x']],
            'events as an event'        => [['events' => Posted::class]],
            'events as an object'       => [['events' => ['a' => Posted::class]]],
            'events as null'            => [['events' => null]],
            'unknown events'            => [['events' => [Posted::class, 'nope']]],
            'events that are lists'     => [['events' => [[Posted::class]]]],
            'unknown service'           => [['service' => 'nope']],
            'blank service'             => [['service' => ' ']],
            'null service'              => [['service' => null]],
            'blank url'                 => [['url' => ' ']],
            'null url'                  => [['url' => null]],
            'unknown group'             => [['groupId' => 3]],
            'group that is a boolean'   => [['groupId' => true]],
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
