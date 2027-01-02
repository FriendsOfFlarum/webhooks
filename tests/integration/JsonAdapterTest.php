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

use Carbon\Carbon;
use Flarum\Approval\Event\PostWasApproved;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event as DiscussionEvent;
use Flarum\Extend;
use Flarum\Group\Event as GroupEvent;
use Flarum\Group\Group;
use Flarum\Post\Event as PostEvent;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\User\Event as UserEvent;
use Flarum\User\User;
use FoF\Webhooks\Audience;
use FoF\Webhooks\Extend\FoFWebhooksExtender;
use FoF\Webhooks\Jobs\HandleEvent;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response as Message;
use FoF\Webhooks\Tests\integration\Fixtures\AddedData;
use FoF\Webhooks\Tests\integration\Fixtures\NamedThingAction;
use FoF\Webhooks\Tests\integration\Fixtures\ThingAction;
use FoF\Webhooks\Tests\integration\Fixtures\ThingHappened;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;

class JsonAdapterTest extends DeliveryTestCase
{
    protected const SECRET = 'it-is-a-secret-to-everybody';

    protected const FORUM = 'http://localhost';

    protected const ADMIN = ['id' => 1, 'username' => 'admin', 'display_name' => 'admin', 'url' => self::FORUM.'/u/admin'];
    protected const NORMAL = ['id' => 2, 'username' => 'normal', 'display_name' => 'normal', 'url' => self::FORUM.'/u/normal'];

    protected function json(string $name, int $groupId, array $attributes = []): void
    {
        $this->webhook($name, $groupId, $attributes + ['service' => 'json', 'include_tags' => 1]);
    }

    protected function both(array $attributes = []): void
    {
        $this->json('guest', Group::GUEST_ID, $attributes);
        $this->json('admin', Group::ADMINISTRATOR_ID, $attributes);
    }

    /** What the payload has besides what every event has. */
    protected function sent(string $name): ?array
    {
        $payloads = $this->payloads($name);
        $this->assertLessThanOrEqual(1, count($payloads), $name);

        return $payloads ? array_diff_key($payloads[0], array_flip(['version', 'delivery', 'occurred_at', 'forum'])) : null;
    }

    protected static function topic(array $attributes = []): array
    {
        return array_merge([
            'id'            => 1,
            'title'         => 'Public topic',
            'slug'          => '1-discussion-1',
            'url'           => self::FORUM.'/d/1-discussion-1',
            'tags'          => ['public'],
            'first_post_id' => 11,
        ], $attributes);
    }

    protected static function reply(array $attributes = []): array
    {
        return array_merge([
            'id'             => 12,
            'number'         => 2,
            'type'           => 'comment',
            'url'            => self::FORUM.'/d/1-discussion-1/2',
            'is_first'       => false,
            'content'        => 'Content of post 2 in 1',
            'content_format' => 'raw',
        ], $attributes);
    }

    public static function events(): array
    {
        $ofPublic = ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]];
        $tags = ['tags' => ['data' => [['type' => 'tags', 'id' => '1'], ['type' => 'tags', 'id' => '3']]]];
        $open = ['id' => 10, 'name_singular' => 'Open', 'name_plural' => 'Opens'];
        $new = ['id' => 'new', 'slug' => 'new-new-topic', 'title' => 'New topic', 'url' => self::FORUM.'/d/new-new-topic', 'tags' => ['public', 'other'], 'first_post_id' => 'new'];
        $member = ['id' => 'new', 'username' => 'newcomer', 'display_name' => 'newcomer', 'url' => self::FORUM.'/u/newcomer'];
        $renamed = ['id' => 2, 'username' => 'renamed', 'display_name' => 'renamed', 'url' => self::FORUM.'/u/renamed'];
        $gone = ['id' => 2, 'username' => 'normal', 'display_name' => 'normal', 'url' => null];
        $hidden = ['id' => 3, 'title' => 'Hidden topic', 'slug' => '3-discussion-3', 'url' => self::FORUM.'/d/3-discussion-3', 'first_post_id' => 31];
        $pending = ['id' => 4, 'title' => 'Pending topic', 'slug' => '4-discussion-4', 'url' => self::FORUM.'/d/4-discussion-4', 'first_post_id' => 41];
        $approved = ['id' => 41, 'number' => 1, 'url' => self::FORUM.'/d/4-discussion-4/1', 'is_first' => true, 'content' => 'Content of post 1 in 4'];

        // The request, what the admins' webhook gets, and how the guests' differs, or null if it gets nothing.
        return [
            'discussion.started' => [
                ['POST', '/discussions', 'discussions', ['title' => 'New topic', 'content' => 'Hello **you**'], $tags],
                [
                    'discussion' => self::topic($new),
                    'post'       => self::reply(['id' => 'new', 'number' => 1, 'url' => self::FORUM.'/d/new-new-topic/1', 'is_first' => true, 'content' => 'Hello **you**']),
                    'actor'      => self::ADMIN,
                ],
                [],
            ],
            'discussion.renamed' => [
                ['PATCH', '/discussions/1', 'discussions', ['title' => 'Better topic']],
                ['discussion' => self::topic(['title' => 'Better topic', 'slug' => '1-better-topic', 'url' => self::FORUM.'/d/1-better-topic']), 'previous' => ['title' => 'Public topic'], 'actor' => self::ADMIN],
                [],
            ],
            'discussion.hidden' => [
                ['PATCH', '/discussions/1', 'discussions', ['isHidden' => true]],
                ['discussion' => self::topic(), 'actor' => self::ADMIN],
                null,
            ],
            'discussion.restored' => [
                ['PATCH', '/discussions/3', 'discussions', ['isHidden' => false]],
                ['discussion' => self::topic($hidden), 'actor' => self::ADMIN],
                ['actor'      => null],
            ],
            'discussion.deleted' => [
                ['DELETE', '/discussions/1'],
                ['discussion' => self::topic(['slug' => null, 'url' => null, 'first_post_id' => null]), 'actor' => self::ADMIN],
                ['actor'      => null],
            ],
            'discussion.locked' => [
                ['PATCH', '/discussions/1', 'discussions', ['isLocked' => true]],
                ['discussion' => self::topic(), 'actor' => self::ADMIN],
                [],
            ],
            'discussion.unlocked' => [
                ['PATCH', '/discussions/3', 'discussions', ['isLocked' => false]],
                ['discussion' => self::topic($hidden), 'actor' => self::ADMIN],
                null,
            ],
            'discussion.stickied' => [
                ['PATCH', '/discussions/1', 'discussions', ['isSticky' => true]],
                ['discussion' => self::topic(), 'actor' => self::ADMIN],
                [],
            ],
            'discussion.unstickied' => [
                ['PATCH', '/discussions/3', 'discussions', ['isSticky' => false]],
                ['discussion' => self::topic($hidden), 'actor' => self::ADMIN],
                null,
            ],
            'discussion.tagged' => [
                ['PATCH', '/discussions/1', 'discussions', [], $tags],
                ['discussion' => self::topic(['tags' => ['public', 'other']]), 'previous' => ['tags' => ['public']], 'actor' => self::ADMIN],
                [],
            ],
            'post.posted' => [
                ['POST', '/posts', 'posts', ['content' => 'A reply'], $ofPublic],
                ['discussion' => self::topic(), 'post' => self::reply(['id' => 'new', 'number' => 5, 'url' => self::FORUM.'/d/1-discussion-1/5', 'content' => 'A reply']), 'actor' => self::ADMIN],
                [],
            ],
            'post.revised' => [
                ['PATCH', '/posts/12', 'posts', ['content' => 'Edited']],
                ['discussion' => self::topic(), 'post' => self::reply(['content' => 'Edited']), 'actor' => self::ADMIN],
                [],
            ],
            'post.hidden' => [
                ['PATCH', '/posts/12', 'posts', ['isHidden' => true]],
                ['discussion' => self::topic(), 'post' => self::reply(), 'actor' => self::ADMIN],
                null,
            ],
            'post.restored' => [
                ['PATCH', '/posts/14', 'posts', ['isHidden' => false]],
                ['discussion' => self::topic(), 'post' => self::reply(['id' => 14, 'number' => 4, 'url' => self::FORUM.'/d/1-discussion-1/4', 'content' => 'Content of post 4 in 1']), 'actor' => self::ADMIN],
                ['actor'      => null],
            ],
            'post.deleted' => [
                ['DELETE', '/posts/12'],
                ['discussion' => self::topic(), 'post' => self::reply(['url' => null]), 'actor' => self::ADMIN],
                ['post'       => self::reply(['url' => null, 'content' => null]), 'actor' => null],
            ],
            'post.deleted, not a comment' => [
                ['DELETE', '/posts/13'],
                ['discussion' => self::topic(), 'post' => self::reply(['id' => 13, 'number' => 3, 'type' => 'discussionRenamed', 'url' => null, 'content' => null]), 'actor' => self::ADMIN],
                ['actor'      => null],
            ],
            'post.approved' => [
                ['PATCH', '/posts/41', 'posts', ['isApproved' => true]],
                ['discussion' => self::topic($pending), 'post' => self::reply($approved), 'actor' => self::ADMIN],
                // To guests it's new, and who approved it isn't shown.
                ['event' => 'discussion.started', 'actor' => self::NORMAL],
            ],
            'user.registered' => [
                ['POST', '/users', 'users', ['username' => 'newcomer', 'email' => 'newcomer@machine.local', 'password' => 'too-obscure', 'isEmailConfirmed' => true]],
                ['user' => $member, 'actor' => $member],
                [],
            ],
            'user.renamed' => [
                ['PATCH', '/users/2', 'users', ['username' => 'renamed']],
                ['user'     => $renamed, 'previous' => ['username' => 'normal'], 'actor' => self::ADMIN],
                ['previous' => null, 'actor' => null],
            ],
            'user.deleted' => [
                ['DELETE', '/users/2'],
                ['user'  => $gone, 'actor' => self::ADMIN],
                ['actor' => null],
            ],
            'group.created' => [
                ['POST', '/groups', 'groups', ['nameSingular' => 'Tester', 'namePlural' => 'Testers']],
                ['group' => ['id' => 'new', 'name_singular' => 'Tester', 'name_plural' => 'Testers'], 'actor' => self::ADMIN],
                ['actor' => null],
            ],
            'group.renamed' => [
                ['PATCH', '/groups/10', 'groups', ['nameSingular' => 'Closed', 'namePlural' => 'Closeds']],
                ['group'    => ['id' => 10, 'name_singular' => 'Closed', 'name_plural' => 'Closeds'], 'previous' => ['name_singular' => 'Open', 'name_plural' => 'Opens'], 'actor' => self::ADMIN],
                ['previous' => null, 'actor' => null],
            ],
            'group.deleted' => [
                ['DELETE', '/groups/10'],
                ['group' => $open, 'actor' => self::ADMIN],
                ['actor' => null],
            ],
        ];
    }

    public static function eventsAndQueues(): array
    {
        $cases = [];

        foreach (self::events() as $name => $case) {
            foreach (self::queues() as $queue => $worker) {
                $cases["$name, $queue"] = [explode(',', $name)[0], ...$case, ...$worker];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('eventsAndQueues')]
    public function every_event_for_both_audiences(string $name, array $request, array $admin, ?array $guest, bool $worker): void
    {
        if ($worker) {
            $this->useDatabaseQueue();
        }

        $this->both();
        $response = $this->apiResponse(...$request);
        $this->assertLessThan(300, $response->getStatusCode(), (string) $response->getBody());

        if ($worker) {
            $this->work();
        }

        // IDs of new records differ between databases.
        $data = json_decode((string) $response->getBody(), true)['data'] ?? [];
        $admin = ['event' => $name] + $this->withNewIds($admin, $data);
        $this->assertSame(self::sorted($admin), self::sorted($this->sent('admin')));
        $this->assertSame($guest === null ? null : self::sorted(array_merge($admin, $guest)), self::sorted($this->sent('guest')));

        foreach ($this->requests as ['request' => $sent]) {
            $this->assertStringNotContainsString('machine.local', (string) $sent->getBody());
        }

        $this->assertNull(Webhook::query()->whereNotNull('error')->value('error'));
        $this->assertSame([], $this->failed);
    }

    /** For a comparison that includes the types. */
    protected static function sorted(mixed $value): mixed
    {
        if (is_array($value)) {
            ksort($value);
            $value = array_map(self::sorted(...), $value);
        }

        return $value;
    }

    protected function withNewIds(array $expected, array $data): array
    {
        $first = $data['relationships']['firstPost']['data']['id'] ?? null;

        foreach ($expected as $object => &$values) {
            $id = $object === 'post' && $first ? $first : $data['id'] ?? null;

            foreach ($values as $key => &$value) {
                $value = match (true) {
                    $value === 'new' => (int) ($key === 'first_post_id' ? $first : $id),
                    $key === 'slug', $key === 'url' => $value === null ? null : str_replace('new-new-topic', ($data['id'] ?? '').'-new-topic', $value),
                    default => $value,
                };
            }
        }

        return $expected;
    }

    #[Test]
    public function what_every_event_has(): void
    {
        Carbon::setTestNow('2026-03-04T05:06:07+02:00');

        try {
            $this->both();
            $this->api('PATCH', '/groups/10', 'groups', ['nameSingular' => 'A', 'namePlural' => 'As']);
            $payload = $this->payloads('admin')[0];
        } finally {
            Carbon::setTestNow();
        }

        $this->assertSame(['version', 'event', 'delivery', 'occurred_at', 'forum', 'group', 'previous', 'actor'], array_keys($payload));
        $this->assertSame(1, $payload['version']);
        $this->assertSame('2026-03-04T03:06:07Z', $payload['occurred_at']);
        $this->assertSame(['url' => self::FORUM, 'title' => $this->app()->getContainer()->make('flarum.settings')->get('forum_title')], $payload['forum']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $payload['delivery']);
        $this->assertNotSame($payload['delivery'], $this->payloads('guest')[0]['delivery']);
    }

    #[Test]
    public function what_guests_cannot_see_is_not_sent_to_them(): void
    {
        $this->both();
        $this->app();
        $this->database()->table('discussion_tag')->insert(['discussion_id' => 1, 'tag_id' => self::OTHER_TAG]);
        $this->database()->table('posts')->where('id', 11)->update(['hidden_at' => '2026-01-01 00:00:00']);

        // Restricted, hidden and pending ones.
        foreach ([21, 22, 31, 32, 41, 14] as $id) {
            $this->assertSame(200, $this->apiResponse('PATCH', "/posts/$id", 'posts', ['content' => 'Secret edit'])->getStatusCode());
        }
        foreach ([2, 3, 4, 5] as $id) {
            $this->assertSame(200, $this->apiResponse('PATCH', "/discussions/$id", 'discussions', ['title' => 'Secret title'])->getStatusCode());
        }
        $this->api('PATCH', '/groups/11', 'groups', ['nameSingular' => 'Secret', 'namePlural' => 'Secrets']);

        $this->assertSame([], $this->payloads('guest'));
        $this->assertCount(11, $this->payloads('admin'));

        // In a discussion they can see, the hidden first post isn't theirs to know of.
        $this->requests = [];
        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Edited']);

        $this->assertNull($this->sent('guest')['discussion']['first_post_id']);
        $this->assertSame(11, $this->sent('admin')['discussion']['first_post_id']);
    }

    #[Test]
    public function restricted_tags_are_only_listed_for_admins(): void
    {
        $this->both();
        // Guests may see discussions with this one, but not the tag itself.
        $this->extend((new Extend\ModelVisibility(Tag::class))->scope(
            fn ($actor, $query) => $actor->isGuest() ? $query->where('tags.id', '!=', self::OTHER_TAG) : null
        ));
        $this->app();
        $this->database()->table('discussion_tag')->insert(['discussion_id' => 1, 'tag_id' => self::OTHER_TAG]);

        $this->dispatch(new PostEvent\Restored(Post::query()->findOrFail(12)));

        $this->assertSame(['public', 'other'], $this->sent('admin')['discussion']['tags']);
        $this->assertSame(['public'], $this->sent('guest')['discussion']['tags']);
    }

    #[Test]
    public function tags_are_left_out_unless_they_are_included(): void
    {
        $this->json('hook', Group::GUEST_ID, ['include_tags' => 0]);

        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Edited']);

        $this->assertNull($this->sent('hook')['discussion']['tags']);
    }

    #[Test]
    public function a_webhook_for_some_tags_lists_all_of_them(): void
    {
        $this->json('tagged', Group::GUEST_ID, ['tag_id' => json_encode([self::OTHER_TAG])]);
        $this->json('elsewhere', Group::GUEST_ID, ['tag_id' => json_encode([self::RESTRICTED_TAG])]);
        $this->app();
        $this->database()->table('discussion_tag')->insert(['discussion_id' => 1, 'tag_id' => self::OTHER_TAG]);

        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Edited']);

        $this->assertSame(['public', 'other'], $this->sent('tagged')['discussion']['tags']);
        $this->assertNull($this->sent('elsewhere'));
    }

    #[Test]
    public function content_follows_the_settings_of_the_webhook(): void
    {
        $this->json('plain', Group::GUEST_ID, ['use_plain_text' => 1]);
        $this->json('short', Group::GUEST_ID, ['max_post_content_length' => 7]);

        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Content']);
        $this->requests = [];
        $this->api('PATCH', '/posts/12', 'posts', ['content' => "Longer **content**\n\nwith “quotes”"]);

        $this->assertSame(['Longer **content**', 'plain'], [explode("\n", $this->sent('plain')['post']['content'])[0], $this->sent('plain')['post']['content_format']]);
        $this->assertSame(['Longer...', 'raw'], [$this->sent('short')['post']['content'], $this->sent('short')['post']['content_format']]);
    }

    public static function deletedSince(): array
    {
        return [
            'discussion started' => [DiscussionEvent\Started::class, ['discussions' => 1], ['discussion', 'post', 'actor']],
            'discussion renamed' => [DiscussionEvent\Renamed::class, ['discussions' => 1], ['discussion', 'previous', 'actor']],
            'post posted'        => [PostEvent\Posted::class, ['posts' => 12], ['discussion', 'post', 'actor']],
            'its discussion too' => [PostEvent\Restored::class, ['posts' => 12, 'discussions' => 1], ['discussion', 'post', 'actor']],
            'approved post'      => [PostWasApproved::class, ['posts' => 12], ['discussion', 'post', 'actor']],
            'user renamed'       => [UserEvent\Renamed::class, ['users' => 2], ['user', 'previous', 'actor']],
            'group created'      => [GroupEvent\Created::class, ['groups' => 10], ['group', 'actor']],
        ];
    }

    protected function eventBy(string $class): object
    {
        $actor = User::query()->findOrFail(2);
        $subject = match (true) {
            str_contains($class, 'Discussion') => Discussion::query()->findOrFail(1),
            str_contains($class, 'Post')       => Post::query()->findOrFail(12),
            str_contains($class, 'Group')      => Group::query()->findOrFail(10),
            default                            => User::query()->findOrFail(2),
        };

        return str_ends_with($class, 'Renamed') ? new $class($subject, 'old', $actor) : new $class($subject, $actor);
    }

    #[Test]
    #[DataProvider('deletedSince')]
    public function records_deleted_before_the_job_runs(string $class, array $deleted, array $objects): void
    {
        $this->both();
        $this->app();
        $event = $this->eventBy($class);
        $answers = $this->app()->getContainer()->make(Audience::class)->export($event, Webhook::query()->get());
        $jobs = array_map(fn (int $id) => serialize(new HandleEvent($event::class, $event, $answers, $id)), [1, 2]);

        foreach ($deleted + ['users' => 2] as $table => $id) {
            $this->database()->table($table)->where('id', $id)->delete();
        }

        foreach ($jobs as $job) {
            unserialize($job)->handle();
        }

        $this->assertNull(Webhook::query()->whereNotNull('error')->value('error'));
        $this->assertSame([], $this->payloads('guest'));

        $payload = $this->sent('admin');
        $this->assertSame(['event', ...$objects], array_keys($payload));

        $subject = $payload[$objects[0] === 'discussion' && isset($deleted['posts']) ? 'post' : $objects[0]];
        $this->assertSame(reset($deleted), $subject['id']);
        $this->assertNull($subject['url'] ?? null);

        if (isset($payload['actor']) && $payload['actor']['id'] === 2) {
            $this->assertSame(['id' => 2, 'username' => 'normal', 'display_name' => 'normal', 'url' => null], $payload['actor']);
        }
        if (isset($payload['post'])) {
            $this->assertNull($payload['post']['content']);
        }
    }

    #[Test]
    public function events_without_an_actor(): void
    {
        $this->both();
        $this->app();

        $this->dispatch(new PostEvent\Restored(Post::query()->findOrFail(12)));

        $this->assertNull($this->sent('admin')['actor']);
        $this->assertArrayHasKey('actor', $this->sent('admin'));
    }

    #[Test]
    public function a_post_without_a_number(): void
    {
        $this->json('hook', Group::ADMINISTRATOR_ID);
        $this->app();
        $this->database()->table('posts')->where('id', 12)->update(['number' => null]);

        $this->dispatch(new PostEvent\Restored(Post::query()->findOrFail(12)));

        $post = $this->sent('hook')['post'];
        $this->assertNull($post['number']);
        $this->assertSame(self::FORUM.'/d/1-discussion-1', $post['url']);
    }

    #[Test]
    #[DataProvider('queues')]
    public function requests_are_signed(bool $worker): void
    {
        if ($worker) {
            $this->useDatabaseQueue();
        }

        $this->json('hook', Group::GUEST_ID, ['secret' => self::SECRET]);
        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Ünïcödé / 😀']);

        if ($worker) {
            $this->assertStringNotContainsString(self::SECRET, $this->jobs()[0]->payload);
            $this->work();
        }

        $request = $this->requests[0]['request'];
        $body = (string) $request->getBody();
        $payload = json_decode($body, true);

        $this->assertSame('sha256='.hash_hmac('sha256', $body, self::SECRET), $request->getHeaderLine('X-Flarum-Signature-256'));
        $this->assertSame('post.revised', $request->getHeaderLine('X-Flarum-Event'));
        $this->assertSame($payload['delivery'], $request->getHeaderLine('X-Flarum-Delivery'));
        $this->assertMatchesRegularExpression('~^Flarum-Webhooks/[\w.+-]+ \(\+http://localhost\)$~', $request->getHeaderLine('User-Agent'));
        $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertStringNotContainsString(self::SECRET, $body);
    }

    #[Test]
    public function without_a_secret_only_the_signature_is_missing(): void
    {
        $this->json('hook', Group::GUEST_ID);
        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Edited']);

        $request = $this->requests[0]['request'];

        $this->assertFalse($request->hasHeader('X-Flarum-Signature-256'));
        $this->assertSame('post.revised', $request->getHeaderLine('X-Flarum-Event'));
        $this->assertTrue($request->hasHeader('X-Flarum-Delivery'));
    }

    #[Test]
    public function other_services_are_not_signed(): void
    {
        $this->webhook('hook', Group::GUEST_ID, ['secret' => self::SECRET]);
        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Edited']);

        $this->assertSame([], preg_grep('/flarum/i', array_keys($this->requests[0]['request']->getHeaders())));
    }

    #[Test]
    public function a_retry_repeats_the_delivery(): void
    {
        $this->useDatabaseQueue();
        $this->json('hook', Group::GUEST_ID, ['secret' => self::SECRET]);
        $this->answers['hook'] = [new Response(503), new Response(204)];

        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Edited']);
        $this->work();
        $this->assertSame('HTTP 503 – Service Unavailable', Webhook::query()->findOrFail(1)->error);
        Carbon::setTestNow(Carbon::now()->addHour());

        try {
            $this->work();
        } finally {
            Carbon::setTestNow();
        }

        [$first, $second] = array_column($this->requests, 'request');
        $this->assertSame((string) $first->getBody(), (string) $second->getBody());
        $this->assertSame($first->getHeaders(), $second->getHeaders());
        $this->assertNull(Webhook::query()->findOrFail(1)->error);
    }

    #[Test]
    public function the_secret_is_kept_out_of_errors(): void
    {
        $this->json('hook', Group::GUEST_ID, ['secret' => self::SECRET]);
        $this->captureLog();
        $this->response = new Response(400, [], self::SECRET, '1.1', 'No '.self::SECRET);

        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Edited']);

        $this->assertSame('HTTP 400 – No [webhook secret]', Webhook::query()->findOrFail(1)->error);
        $this->assertStringNotContainsString(self::SECRET, $this->logged());
    }

    protected function thing(): ThingHappened
    {
        $this->app();

        return new ThingHappened(
            Discussion::query()->findOrFail(1),
            User::query()->findOrFail(2),
            [Post::query()->findOrFail(12)],
            Group::query()->whereKey(10)->get()->toBase(),
            Carbon::parse('2026-01-02'),
            Fixtures\Level::High
        );
    }

    protected function happen(): void
    {
        $event = $this->thing();
        $this->dispatch($event->withDetail('reason', 'Because')->withDetail('discussion', $event->discussion));
    }

    #[Test]
    public function events_of_other_extensions_have_the_message_of_their_action(): void
    {
        $this->extend((new FoFWebhooksExtender())->listener(ThingAction::class));
        $this->json('hook', Group::ADMINISTRATOR_ID, ['events' => json_encode([ThingHappened::class])]);

        $this->happen();

        $payload = $this->sent('hook');
        $this->assertSame(['event', 'message', 'actor'], array_keys($payload));
        $this->assertSame(ThingHappened::class, $payload['event']);
        $this->assertSame(['title', 'url', 'text'], array_keys($payload['message']));
        $this->assertSame('Public topic', $payload['message']['title']);
        $this->assertSame(ThingHappened::class, $this->requests[0]['request']->getHeaderLine('X-Flarum-Event'));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function other_extensions_can_name_their_events_and_add_data(bool $gdpr): void
    {
        $this->extend(
            (new FoFWebhooksExtender())
                ->listener(NamedThingAction::class)
                ->payload(fn (Message $response, Webhook $webhook) => $response->event instanceof ThingHappened
                    ? ['level' => $response->event->level, 'public' => $webhook->asGuest(), 'username' => 'normal', 'email' => 'a@example.com', 'by' => [['ipAddress' => '203.0.113.7', 'userIP' => 'x', 'IPAddress' => 'x', 'email-address' => 'x', 'E-Mail' => 'x', 'APIKey' => 'x', 'password' => 'x', 'id' => 2, 'shipping' => 'x']]]
                    : null)
        );
        if ($gdpr) {
            $this->extension('flarum-gdpr');
        }
        $this->both(['events' => json_encode([ThingHappened::class, PostEvent\Restored::class])]);

        $this->happen();

        $this->assertSame('things.happened', $this->sent('admin')['event']);
        $this->assertSame(['local' => ['level' => 'high', 'public' => false] + ($gdpr ? [] : ['username' => 'normal']) + ['by' => [['id' => 2, 'shipping' => 'x']]]], $this->sent('admin')['extensions']);
        $this->assertTrue($this->sent('guest')['extensions']['local']['public']);

        $this->requests = [];
        $this->dispatch(new PostEvent\Restored(Post::query()->findOrFail(12)));
        $this->assertArrayNotHasKey('extensions', $this->sent('admin'));
    }

    #[Test]
    public function data_that_fails_does_not_stop_the_webhook(): void
    {
        $this->extend(
            (new FoFWebhooksExtender())
                ->payload(fn () => throw new RuntimeException('Broken by '.self::SECRET))
                ->payload(AddedData::class)
        );
        $this->json('hook', Group::GUEST_ID, ['secret' => self::SECRET]);
        $this->captureLog();

        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Edited']);

        $this->assertStringContainsString('"extensions":{"local":{"event":"post.revised","none":{},"list":[]}}', (string) $this->requests[0]['request']->getBody());
        $this->assertStringContainsString('Broken by [webhook secret]', $this->logged());
        $this->assertStringNotContainsString('Notice', $this->logged());
    }

    #[Test]
    public function guests_only_get_an_old_title_they_can_see(): void
    {
        $this->useDatabaseQueue();
        $this->both();

        // The forum merges the renames into one post, from the first title to the last, if no other post is as recent.
        $this->database()->table('posts')->update(['created_at' => '2025-01-02 03:04:05']);
        $this->api('PATCH', '/discussions/1', 'discussions', ['title' => 'Mistake']);
        $this->api('PATCH', '/discussions/1', 'discussions', ['title' => 'Better topic']);
        $this->work();

        $this->assertSame([['title' => 'Public topic'], ['title' => 'Mistake']], array_column($this->payloads('admin'), 'previous'));
        $this->assertSame([['title' => 'Public topic'], null], array_column($this->payloads('guest'), 'previous'));
    }

    #[Test]
    public function data_keeps_its_keys(): void
    {
        $this->extend((new FoFWebhooksExtender())->payload(fn () => [12 => 'a', 15 => 'b']));
        $this->json('hook', Group::GUEST_ID);

        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Edited']);

        $this->assertSame([12 => 'a', 15 => 'b'], $this->sent('hook')['extensions']['local']);
    }

    #[Test]
    public function data_with_nothing_left_is_left_out(): void
    {
        $this->extend((new FoFWebhooksExtender())->payload(fn () => ['email' => 'a@example.com']));
        $this->json('hook', Group::GUEST_ID);

        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Edited']);

        $this->assertArrayNotHasKey('extensions', $this->sent('hook'));
    }

    #[Test]
    public function someone_renamed_before_the_job_runs_has_the_new_name(): void
    {
        $this->useDatabaseQueue();
        $this->both();
        $this->app();
        $this->dispatch(new PostEvent\Posted(Post::query()->findOrFail(12), User::query()->findOrFail(2)));
        $this->database()->table('users')->where('id', 2)->update(['username' => 'renamed']);

        $this->work();

        foreach (['guest', 'admin'] as $name) {
            $this->assertSame(['id' => 2, 'username' => 'renamed', 'display_name' => 'renamed', 'url' => self::FORUM.'/u/renamed'], $this->sent($name)['actor']);
        }
    }

    #[Test]
    public function a_reply_that_became_the_first_post_is_not_what_a_discussion_was_started_with(): void
    {
        $this->json('hook', Group::ADMINISTRATOR_ID);
        $this->app();
        $this->database()->table('discussions')->where('id', 1)->update(['first_post_id' => 12]);

        $this->dispatch(new DiscussionEvent\Started(Discussion::query()->findOrFail(1), User::query()->findOrFail(2)));

        $this->assertNull($this->sent('hook')['post']);
        $this->assertSame(12, $this->sent('hook')['discussion']['first_post_id']);
    }

    #[Test]
    public function an_imported_opening_post_without_a_number_is_what_the_discussion_was_started_with(): void
    {
        $this->json('hook', Group::GUEST_ID);
        $this->app();
        $this->database()->table('posts')->where('id', 11)->update(['number' => null]);

        $this->dispatch(new DiscussionEvent\Started(Discussion::query()->findOrFail(1), User::query()->findOrFail(2)));

        $this->assertSame(11, $this->sent('hook')['post']['id']);
        $this->assertTrue($this->sent('hook')['post']['is_first']);
    }

    #[Test]
    public function a_deleted_discussion_has_no_first_post_even_if_it_was_loaded(): void
    {
        $this->useDatabaseQueue();
        $this->json('hook', Group::ADMINISTRATOR_ID);
        $this->app();
        $discussion = Discussion::query()->with('firstPost')->findOrFail(1);
        $discussion->delete();
        $this->dispatch(new DiscussionEvent\Deleted($discussion, User::query()->findOrFail(1)));

        $this->work();

        $this->assertNull($this->sent('hook')['discussion']['first_post_id']);
    }

    #[Test]
    public function only_https_urls_are_used(): void
    {
        $this->json('hook', Group::GUEST_ID, ['url' => 'http://webhooks.test/hook']);

        $this->api('PATCH', '/posts/12', 'posts', ['content' => 'Edited']);

        $this->assertSame([], $this->requests);
        $this->assertFalse(Webhook::query()->findOrFail(1)->isValid());
    }

    /**
     * @return array<string, array{int, ?int, ?int, bool}> The post, its number, the discussion's first post, and whether that's the post
     */
    public static function firstPosts(): array
    {
        return [
            'the first post'                               => [11, 1, 11, true],
            'a reply'                                      => [12, 2, 11, false],
            'a reply that became the first post'           => [12, 2, 12, true],
            'imported, the first post'                     => [11, 1, null, true],
            'imported without numbers, the first new post' => [12, 1, null, false],
        ];
    }

    #[Test]
    #[DataProvider('firstPosts')]
    public function posts_say_whether_they_are_the_first(int $id, ?int $number, ?int $firstPostId, bool $isFirst): void
    {
        $this->json('hook', Group::ADMINISTRATOR_ID);
        $this->app();
        $this->importPosts($id, $number, $firstPostId);

        $this->dispatch(new PostEvent\Revised(Post::query()->findOrFail($id), User::query()->findOrFail(1), 'Old'));

        $this->assertSame($isFirst, $this->sent('hook')['post']['is_first']);
    }
}
