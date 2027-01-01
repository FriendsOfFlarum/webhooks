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
use Flarum\Extend\ExtenderInterface;
use Flarum\Extension\Extension;
use Flarum\Group\Event as GroupEvent;
use Flarum\Group\Group;
use Flarum\Lock\Event\DiscussionWasLocked;
use Flarum\Lock\Event\DiscussionWasUnlocked;
use Flarum\Post\Event as PostEvent;
use Flarum\Post\Post;
use Flarum\Sticky\Event\DiscussionWasStickied;
use Flarum\Sticky\Event\DiscussionWasUnstickied;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\Tags\Tag;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\Event as UserEvent;
use Flarum\User\User;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Contracts\Container\Container;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

abstract class WebhooksTestCase extends TestCase
{
    use RetrievesAuthorizedUsers;

    protected const EVENTS = [
        DiscussionEvent\Started::class,
        DiscussionEvent\Renamed::class,
        DiscussionEvent\Hidden::class,
        DiscussionEvent\Restored::class,
        DiscussionEvent\Deleted::class,
        DiscussionWasLocked::class,
        DiscussionWasUnlocked::class,
        DiscussionWasStickied::class,
        DiscussionWasUnstickied::class,
        DiscussionWasTagged::class,
        PostEvent\Posted::class,
        PostEvent\Revised::class,
        PostEvent\Hidden::class,
        PostEvent\Restored::class,
        PostEvent\Deleted::class,
        PostWasApproved::class,
        GroupEvent\Created::class,
        GroupEvent\Renamed::class,
        GroupEvent\Deleted::class,
        UserEvent\Registered::class,
        UserEvent\Renamed::class,
        UserEvent\Deleted::class,
    ];

    protected const SERVICES = [
        'discord'         => 'https://discord.com/api/webhooks/1/token',
        'slack'           => 'https://webhooks.test/slack',
        'microsoft-teams' => 'https://a.1.environment.api.powerplatform.com:443/powerautomate/automations/direct/workflows/b/triggers/manual/paths/invoke?api-version=1&sig=c',
        'json'            => 'https://webhooks.test/json',
    ];

    protected const PUBLIC_TAG = 1;
    protected const RESTRICTED_TAG = 2;
    protected const OTHER_TAG = 3;

    /** @var array<int, array{request: RequestInterface, options: array}> */
    protected array $requests = [];

    /** What the receivers answer. */
    protected ?Response $response = null;

    /** @var array<string, list<Response|callable>> Answers for the webhook with the given name, in turn; the last one repeats. */
    protected array $answers = [];

    private int $webhookId = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('flarum-tags', 'flarum-flags', 'flarum-approval', 'flarum-lock', 'flarum-sticky', 'fof-webhooks');

        $handler = HandlerStack::create(function (RequestInterface $request) {
            $name = substr($request->getUri()->getPath(), 1);
            $answer = count($this->answers[$name] ?? []) > 1 ? array_shift($this->answers[$name]) : $this->answers[$name][0] ?? null;

            return is_callable($answer) ? $answer($request) : Create::promiseFor($answer ?? $this->response ?? new Response(200));
        });
        $handler->push(Middleware::history($this->requests));
        $client = new Client(['handler' => $handler]);

        $this->extend(new class($client) implements ExtenderInterface {
            public function __construct(private Client $client)
            {
            }

            public function extend(Container $container, ?Extension $extension = null): void
            {
                $container->instance(Client::class, $this->client);
            }
        });

        $now = Carbon::now()->toDateTimeString();
        $discussion = fn (int $id, string $title, array $attributes = []) => array_merge([
            'id'               => $id,
            'title'            => $title,
            'slug'             => "discussion-$id",
            'created_at'       => $now,
            'user_id'          => 2,
            'first_post_id'    => $id * 10 + 1,
            'last_post_id'     => $id * 10 + 2,
            'last_post_number' => 2,
            'comment_count'    => 2,
            'is_private'       => 0,
            'is_approved'      => 1,
        ], $attributes);
        $post = fn (int $discussionId, int $number, array $attributes = []) => array_merge([
            'id'            => $discussionId * 10 + $number,
            'discussion_id' => $discussionId,
            'number'        => $number,
            'created_at'    => $now,
            'user_id'       => 2,
            'type'          => 'comment',
            'content'       => "<t><p>Content of post $number in $discussionId</p></t>",
            'is_private'    => 0,
            'is_approved'   => 1,
        ], $attributes);

        $this->prepareDatabase([
            User::class => [
                $this->normalUser(),
            ],
            Tag::class => [
                ['id' => self::PUBLIC_TAG, 'name' => 'Public tag', 'slug' => 'public', 'is_primary' => true, 'position' => 0, 'is_restricted' => false],
                ['id' => self::RESTRICTED_TAG, 'name' => 'Restricted tag', 'slug' => 'restricted', 'is_primary' => true, 'position' => 1, 'is_restricted' => true],
                ['id' => self::OTHER_TAG, 'name' => 'Other tag', 'slug' => 'other', 'is_primary' => true, 'position' => 2, 'is_restricted' => false],
            ],
            Discussion::class => [
                $discussion(1, 'Public topic'),
                $discussion(2, 'Restricted topic'),
                $discussion(3, 'Hidden topic', ['hidden_at' => $now, 'hidden_user_id' => 1, 'is_locked' => 1, 'is_sticky' => 1]),
                $discussion(4, 'Pending topic', ['is_private' => 1, 'is_approved' => 0, 'comment_count' => 0, 'last_post_id' => 41, 'last_post_number' => 1]),
                // Its first post was permanently deleted.
                $discussion(5, 'Headless restricted topic', ['first_post_id' => null, 'comment_count' => 1]),
                $discussion(6, 'Headless public topic', ['first_post_id' => null, 'comment_count' => 1]),
            ],
            Post::class => [
                $post(1, 1),
                $post(1, 2),
                $post(1, 3, ['type' => 'discussionRenamed', 'content' => '["Old","Public topic"]']),
                $post(1, 4, ['hidden_at' => $now, 'hidden_user_id' => 1]),
                $post(2, 1),
                $post(2, 2),
                $post(3, 1),
                $post(3, 2),
                $post(4, 1, ['is_private' => 1, 'is_approved' => 0]),
                $post(5, 2),
                $post(6, 2),
            ],
            'discussion_tag' => [
                ['discussion_id' => 1, 'tag_id' => self::PUBLIC_TAG],
                ['discussion_id' => 2, 'tag_id' => self::RESTRICTED_TAG],
                ['discussion_id' => 3, 'tag_id' => self::PUBLIC_TAG],
                ['discussion_id' => 4, 'tag_id' => self::PUBLIC_TAG],
                ['discussion_id' => 5, 'tag_id' => self::RESTRICTED_TAG],
                ['discussion_id' => 6, 'tag_id' => self::PUBLIC_TAG],
            ],
            Group::class => [
                ['id' => 10, 'name_singular' => 'Open', 'name_plural' => 'Opens', 'is_hidden' => 0],
                ['id' => 11, 'name_singular' => 'Secluded', 'name_plural' => 'Secludeds', 'is_hidden' => 1],
            ],
        ]);
    }

    protected function webhook(string $name, int $groupId, array $attributes = []): void
    {
        $this->prepareDatabase(['webhooks' => [array_merge([
            // Without an ID, the row is looked up by all its columns, and PostgreSQL can't compare JSON.
            'id'             => ++$this->webhookId,
            'service'        => 'slack',
            'url'            => "https://webhooks.test/$name",
            'events'         => json_encode(self::EVENTS),
            'group_id'       => $groupId,
            'tag_id'         => null,
            'extra_text'     => '',
            'use_plain_text' => 0,
            'include_tags'   => 0,
        ], $attributes)]]);
    }

    /**
     * The JSON bodies sent to the webhook with the given name.
     */
    protected function payloads(string $name): array
    {
        $requests = array_filter(
            $this->requests,
            fn (array $transaction) => (string) $transaction['request']->getUri() === "https://webhooks.test/$name"
        );

        return array_values(array_map(
            fn (array $transaction) => json_decode((string) $transaction['request']->getBody(), true),
            $requests
        ));
    }

    /**
     * @return string[]
     */
    protected function titles(string $name): array
    {
        return array_map(fn (array $payload) => $payload['attachments'][0]['title'], $this->payloads($name));
    }

    /**
     * The attachment of the only message sent to the webhook with the given name.
     */
    protected function attachment(string $name): array
    {
        $payloads = $this->payloads($name);

        $this->assertCount(1, $payloads, $name);

        return $payloads[0]['attachments'][0];
    }

    protected function api(string $method, string $path, ?string $type = null, array $attributes = [], array $relationships = []): int
    {
        return $this->apiResponse($method, $path, $type, $attributes, $relationships)->getStatusCode();
    }

    protected function apiResponse(string $method, string $path, ?string $type = null, array $attributes = [], array $relationships = []): ResponseInterface
    {
        $options = ['authenticatedAs' => 1];

        if ($type) {
            $options['json'] = ['data' => array_filter([
                'type'          => $type,
                'attributes'    => $attributes,
                'relationships' => $relationships,
            ])];
        }

        return $this->send($this->request($method, "/api$path", $options));
    }

    /**
     * Makes discussion 1 an imported one, whose other posts have no number.
     */
    protected function importPosts(int $id, ?int $number, ?int $firstPostId): void
    {
        $this->database()->table('posts')->where('discussion_id', 1)->update(['number' => null]);
        $this->database()->table('posts')->where('id', $id)->update(['number' => $number]);
        $this->database()->table('discussions')->where('id', 1)->update(['first_post_id' => $firstPostId]);
    }

    protected function dispatch(object $event): void
    {
        $this->app()->getContainer()->make('events')->dispatch($event);
    }
}
