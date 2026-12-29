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
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Renamed;
use Flarum\Extend;
use Flarum\Foundation\ErrorHandling\Reporter;
use Flarum\Group\Event\Created;
use Flarum\Group\Group;
use Flarum\Post\Event\Posted;
use Flarum\Post\Post;
use Flarum\User\User;
use FoF\Webhooks\Jobs\HandleEvent;
use FoF\Webhooks\Models\Webhook;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\RequestInterface;
use Throwable;

class DeliveryTest extends DeliveryTestCase
{
    protected function rename(): int
    {
        return $this->api('PATCH', '/discussions/1', 'discussions', ['title' => 'Better topic']);
    }

    protected function renamed(): Renamed
    {
        return new Renamed(Discussion::query()->findOrFail(1), 'Old', User::query()->findOrFail(1));
    }

    protected function error(int $id = 1): ?string
    {
        return Webhook::query()->findOrFail($id)->error;
    }

    protected static function timeout(): callable
    {
        return fn (RequestInterface $request) => Create::rejectionFor(new ConnectException('cURL error 28: Operation timed out for '.$request->getUri(), $request));
    }

    #[Test]
    public function requests_have_timeouts(): void
    {
        $this->webhook('hook', Group::ADMINISTRATOR_ID);

        $this->rename();

        $this->assertEquals(5, $this->requests[0]['options']['connect_timeout']);
        $this->assertEquals(15, $this->requests[0]['options']['timeout']);
    }

    #[Test]
    public function timeouts_can_be_configured(): void
    {
        $this->config('webhooks', ['connect_timeout' => 2, 'timeout' => 3600]);
        $this->webhook('hook', Group::ADMINISTRATOR_ID);

        $this->rename();

        $this->assertEquals(2, $this->requests[0]['options']['connect_timeout']);
        $this->assertEquals(45, $this->requests[0]['options']['timeout'], 'Longer than a queue worker may run a job.');
    }

    public static function failures(): array
    {
        return [
            'timeout'           => [[], true, 'timed out'],
            'server error'      => [[500], true, 'HTTP 500'],
            'unavailable'       => [[503], true, 'HTTP 503'],
            'too many requests' => [[429], true, 'HTTP 429'],
            'bad request'       => [[400], false, 'HTTP 400'],
            'not found'         => [[404], false, 'HTTP 404'],
            'gone'              => [[410], false, 'HTTP 410'],
            'redirect'          => [[301, ['Location' => 'https://elsewhere.test']], false, 'HTTP 301'],
            'redirect to login' => [[302], false, 'HTTP 404'],
            'error code'        => [[400, [], '{"message":"Invalid","code":"invalid_blocks"}'], false, 'Invalid'],
        ];
    }

    #[Test]
    #[DataProvider('failures')]
    public function failures_are_recorded_and_retried_when_they_may_pass(array $answer, bool $retried, string $error): void
    {
        $this->useDatabaseQueue();
        $this->webhook('hook', Group::ADMINISTRATOR_ID);
        $this->answers['hook'] = [$answer ? new Response(...$answer) : self::timeout(), new Response(200)];

        $this->assertSame(200, $this->rename());
        $this->assertCount(0, $this->requests);

        $this->work();

        $this->assertCount(1, $this->requests);
        $this->assertStringContainsString($error, $this->error());
        $this->assertCount($retried ? 1 : 0, $this->jobs());

        $this->work();

        $this->assertCount($retried ? 2 : 1, $this->requests);
        $this->assertCount(0, $this->jobs());
        $this->assertSame($retried, $this->error() === null);
    }

    #[Test]
    #[DataProviderExternal(EventDeliveryTest::class, 'services')]
    public function every_service_reports_failures(string $service, string $url): void
    {
        $this->webhook('hook', Group::ADMINISTRATOR_ID, compact('service', 'url'));

        foreach ([301, 400, 500] as $status) {
            foreach (['', '{"message":"Invalid","code":"text"}', '[]', 'null', '"text"'] as $body) {
                $this->response = new Response($status, [], $body);
                $this->app();
                $this->database()->table('webhooks')->update(['error' => null]);
                $this->dispatch($this->renamed());

                $this->assertStringStartsWith("HTTP $status", (string) $this->error(), $body);
            }
        }
    }

    #[Test]
    public function retries_are_spread_out_and_end(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $this->useDatabaseQueue();
        $this->webhook('hook', Group::ADMINISTRATOR_ID);
        $this->response = new Response(503);

        $this->rename();

        $delays = [];
        for ($i = 0; $i < 10 && $this->jobs(); $i++) {
            $this->work();
            $delays[] = ($this->jobs()[0]->available_at ?? Carbon::now()->timestamp) - Carbon::now()->timestamp;
        }

        $this->assertSame([30, 120, 600, 1800, 0], $delays);
        $this->assertCount(5, $this->requests);
        $this->assertCount(1, $this->failed);
    }

    #[Test]
    public function a_receiver_can_ask_for_a_longer_delay(): void
    {
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        $this->useDatabaseQueue();
        $this->webhook('long', Group::ADMINISTRATOR_ID);
        $this->webhook('absurd', Group::ADMINISTRATOR_ID);
        $this->webhook('date', Group::ADMINISTRATOR_ID);
        $this->answers = [
            'long'   => [new Response(429, ['Retry-After' => '300'])],
            'absurd' => [new Response(429, ['Retry-After' => '99999999'])],
            'date'   => [new Response(503, ['Retry-After' => Carbon::now()->addMinutes(10)->toRfc7231String()])],
        ];

        $this->rename();
        $this->work();

        $this->assertSame([300, 3600, 600], array_map(fn ($job) => $job->available_at - Carbon::now()->timestamp, $this->jobs()));
    }

    #[Test]
    public function a_failing_webhook_does_not_affect_the_others(): void
    {
        $this->useDatabaseQueue();
        foreach (['first', 'failing', 'last'] as $name) {
            $this->webhook($name, Group::ADMINISTRATOR_ID);
        }
        $this->answers['failing'] = [new Response(500), new Response(200)];

        $this->rename();
        $this->assertCount(3, $this->jobs());
        $this->work();
        $this->work();

        $this->assertCount(1, $this->payloads('first'));
        $this->assertCount(2, $this->payloads('failing'));
        $this->assertCount(1, $this->payloads('last'));
        $this->assertSame($this->payloads('failing')[0], $this->payloads('failing')[1]);
    }

    #[Test]
    public function a_retry_keeps_its_delivery_id(): void
    {
        $this->useDatabaseQueue();
        $this->extend((new \FoF\Webhooks\Extend\FoFWebhooksExtender())->adapter(Fixtures\RecordingAdapter::class));
        $this->webhook('first', Group::ADMINISTRATOR_ID, ['service' => 'recording']);
        $this->webhook('second', Group::ADMINISTRATOR_ID, ['service' => 'recording']);
        $this->answers['first'] = [new Response(500), new Response(200)];

        $this->rename();
        $this->work();
        $this->work();

        $ids = fn (string $name) => array_column($this->payloads($name), 'delivery');
        $this->assertCount(2, $ids('first'));
        $this->assertSame($ids('first')[0], $ids('first')[1]);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $ids('first')[0]);
        $this->assertNotSame($ids('first')[0], $ids('second')[0]);
    }

    #[Test]
    public function failures_do_not_reach_the_request_on_the_sync_queue(): void
    {
        $this->extend((new \FoF\Webhooks\Extend\FoFWebhooksExtender())->adapter(Fixtures\BrokenAdapter::class));
        $this->webhook('failing', Group::ADMINISTRATOR_ID);
        $this->webhook('timeout', Group::ADMINISTRATOR_ID);
        $this->webhook('broken', Group::ADMINISTRATOR_ID, ['service' => 'broken']);
        $this->webhook('last', Group::ADMINISTRATOR_ID);
        $this->answers = ['failing' => [new Response(500)], 'timeout' => [self::timeout()]];

        $this->assertSame(200, $this->rename());

        $this->assertCount(1, $this->payloads('failing'));
        $this->assertCount(1, $this->payloads('last'));
        $this->assertStringContainsString('HTTP 500', $this->error(1));
        $this->assertStringContainsString('timed out', $this->error(2));
        $this->assertNull($this->error(4));
    }

    #[Test]
    public function an_action_that_fails_does_not_reach_the_request_on_the_sync_queue(): void
    {
        $this->extend((new \FoF\Webhooks\Extend\FoFWebhooksExtender())->listener(Fixtures\BrokenAction::class));
        $this->webhook('hook', Group::ADMINISTRATOR_ID);
        $this->captureLog();

        $this->assertSame(200, $this->rename());

        $this->assertStringContainsString('Broken action', $this->logged());
        $this->assertStringNotContainsString('webhooks.test/hook', $this->logged());
    }

    #[Test]
    public function an_url_with_other_characters_is_hidden(): void
    {
        $webhook = new Webhook();
        $webhook->url = 'https://webhooks.test/hük/sëcret';

        $this->assertSame('Failed for [webhook URL]', $webhook->hideUrl('Failed for '.new \GuzzleHttp\Psr7\Uri($webhook->url)));
    }

    #[Test]
    public function unreadable_tags_do_not_affect_the_other_webhooks(): void
    {
        $this->webhook('bad', Group::ADMINISTRATOR_ID, ['tag_id' => '{"a":"1"}']);
        $this->webhook('worse', Group::ADMINISTRATOR_ID, ['tag_id' => '"x"']);
        $this->webhook('good', Group::ADMINISTRATOR_ID, ['tag_id' => '1']);

        $this->assertSame(200, $this->rename());
        $this->assertCount(0, $this->payloads('bad'));
        $this->assertCount(0, $this->payloads('worse'));
        $this->assertCount(1, $this->payloads('good'));
        $this->assertSame(200, $this->api('GET', '/fof-webhooks'));
    }

    #[Test]
    public function an_action_that_fails_is_not_repeated(): void
    {
        $this->useDatabaseQueue();
        $this->extend((new \FoF\Webhooks\Extend\FoFWebhooksExtender())->listener(Fixtures\BrokenAction::class));
        $this->webhook('hook', Group::ADMINISTRATOR_ID);

        $this->rename();
        $this->work();

        $this->assertCount(0, $this->jobs());
        $this->assertCount(1, $this->failed);
        $this->assertStringContainsString('Broken action', $this->failed[0]);
        $this->assertStringNotContainsString('webhooks.test/hook', $this->failed[0]);
    }

    #[Test]
    public function an_adapter_that_cannot_check_urls_only_affects_its_own_webhooks(): void
    {
        $this->extend((new \FoF\Webhooks\Extend\FoFWebhooksExtender())->adapter(Fixtures\UnusableAdapter::class));
        $this->webhook('unusable', Group::ADMINISTRATOR_ID, ['service' => 'unusable']);
        $this->webhook('hook', Group::ADMINISTRATOR_ID);

        $this->assertSame(204, $this->api('DELETE', '/posts/12'));
        $this->assertCount(1, $this->payloads('hook'));
        $this->assertCount(0, $this->payloads('unusable'));
        $this->assertSame(200, $this->api('GET', '/fof-webhooks'));
    }

    #[Test]
    public function timeouts_apply_to_a_client_with_its_own(): void
    {
        $this->webhook('hook', Group::ADMINISTRATOR_ID);
        $container = $this->app()->getContainer();
        $container->instance(Client::class, new Client(['timeout' => 0, 'connect_timeout' => 0] + $container->make(Client::class)->getConfig()));

        $this->rename();

        $this->assertEquals(5, $this->requests[0]['options']['connect_timeout']);
        $this->assertEquals(15, $this->requests[0]['options']['timeout']);
    }

    #[Test]
    #[DataProvider('queues')]
    public function a_visitor_who_signs_up_is_announced(bool $worker): void
    {
        if ($worker) {
            $this->useDatabaseQueue();
        }
        $this->webhook('hook', Group::ADMINISTRATOR_ID);
        $this->app();

        $request = $this->request('POST', '/api/users', ['json' => ['data' => ['type' => 'users', 'attributes' => [
            'username' => 'newcomer', 'email' => 'newcomer@machine.local', 'password' => 'too-obscure',
        ]]]]);
        $response = $this->send($request->withAttribute('bypassCsrfToken', true));
        $this->assertSame(201, $response->getStatusCode());

        if ($worker) {
            $this->work();
        }

        $this->assertSame('newcomer', $this->attachment('hook')['author_name']);
    }

    #[Test]
    public function other_extensions_listeners_come_first(): void
    {
        $this->extend((new Extend\Event())->listen(Renamed::class, function (Renamed $event) {
            $event->discussion->hide()->save();
        }));
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
        $this->webhook('guest', Group::GUEST_ID);

        $this->rename();

        $this->assertContains('Renamed discussion `Public topic`', $this->titles('admin'));
        $this->assertSame([], $this->titles('guest'));
    }

    #[Test]
    public function a_discussion_that_left_the_tag_before_the_job_runs(): void
    {
        $this->useDatabaseQueue();
        $this->webhook('hook', Group::ADMINISTRATOR_ID, ['tag_id' => json_encode([self::PUBLIC_TAG])]);

        $this->rename();
        $this->api('PATCH', '/posts/62', 'posts', ['content' => 'Edited']);
        $this->api('DELETE', '/posts/12');
        $this->api('DELETE', '/discussions/3');
        $this->assertCount(4, $this->jobs());
        $this->database()->table('discussion_tag')->where('discussion_id', 1)->update(['tag_id' => self::RESTRICTED_TAG]);
        $this->database()->table('posts')->where('id', 62)->update(['discussion_id' => 5, 'number' => 9]);
        $this->work();

        $this->assertSame(['Deleted discussion `Hidden topic`'], $this->titles('hook'));
    }

    #[Test]
    public function nothing_is_queued_for_webhooks_the_event_is_not_for(): void
    {
        $this->useDatabaseQueue();
        $this->webhook('other tag', Group::ADMINISTRATOR_ID, ['tag_id' => json_encode([self::OTHER_TAG])]);
        $this->webhook('guest', Group::GUEST_ID);
        $this->webhook('tag', Group::ADMINISTRATOR_ID, ['tag_id' => json_encode([self::RESTRICTED_TAG])]);

        $this->api('PATCH', '/discussions/2', 'discussions', ['title' => 'Better topic']);

        $this->assertCount(1, $this->jobs());
        $this->work();
        $this->assertCount(1, $this->payloads('tag'));
    }

    #[Test]
    public function a_new_discussion_is_only_queued_once(): void
    {
        $this->useDatabaseQueue();
        $this->webhook('hook', Group::ADMINISTRATOR_ID);

        $this->api('POST', '/discussions', 'discussions', ['title' => 'New topic', 'content' => 'Hello'], ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]]);

        $this->assertCount(1, $this->jobs());
        $this->work();
        $this->assertSame(['Started discussion `New topic`'], $this->titles('hook'));
    }

    #[Test]
    public function long_answers_are_not_read_whole(): void
    {
        $this->webhook('hook', Group::ADMINISTRATOR_ID);
        $body = \GuzzleHttp\Psr7\Utils::streamFor(str_repeat('x', 100000));
        $this->answers['hook'] = [new Response(500, [], $body)];

        $this->rename();

        $this->assertStringContainsString('HTTP 500', $this->error());
        $this->assertLessThan(20000, $body->tell());
    }

    #[Test]
    public function the_url_is_kept_out_of_logs_errors_and_failed_jobs(): void
    {
        $this->useDatabaseQueue();
        $reported = new \ArrayObject();
        $this->app()->getContainer()->instance('test.reporter', new class($reported) implements Reporter {
            public function __construct(private \ArrayObject $reported)
            {
            }

            public function report(Throwable $error): void
            {
                $this->reported[] = (string) $error;
            }
        });
        $this->app()->getContainer()->tag('test.reporter', Reporter::class);
        $this->captureLog();

        $path = '/services/T0001/B0001/abcdefghijklmnopqrstuvwx?sig=secret%2Fsignature&v=1';
        $echo = fn (RequestInterface $request) => Create::promiseFor(new Response(500, [], "Cannot POST $path ".htmlspecialchars($path).' '.json_encode('https://webhooks.test'.$path).' abcdefghijklmnopqrstuvwx'));
        $this->database()->table('webhooks')->insert([
            ['service' => 'slack', 'url' => "https://webhooks.test$path", 'events' => json_encode([Renamed::class]), 'group_id' => Group::ADMINISTRATOR_ID],
        ]);
        $this->answers[substr(strtok($path, '?'), 1)] = [self::timeout(), $echo];

        $this->rename();
        $errors = [];
        while ($this->jobs()) {
            $this->work();
            $errors[] = Webhook::query()->value('error');
        }

        $this->assertCount(5, $this->requests);
        $this->assertStringContainsString('timed out', $errors[0]);
        $this->assertStringContainsString('Cannot POST', $errors[1]);

        $places = ['log' => $this->logged(), 'errors' => implode("\n", $errors), 'failed job' => implode("\n", $this->failed), 'reporters' => implode("\n", (array) $reported)];
        foreach ($places as $place => $text) {
            $this->assertNotSame('', $text, $place);
            foreach (['abcdefghijkl', 'signature', 'T0001'] as $secret) {
                $this->assertStringNotContainsString($secret, $text, $place);
            }
        }
    }

    #[Test]
    public function payloads_carry_no_private_data(): void
    {
        $this->useDatabaseQueue();
        $this->webhook('hook', Group::ADMINISTRATOR_ID);
        $this->app();
        $this->database()->table('users')->where('id', 2)->update(['password' => '$2y$secret-hash', 'preferences' => '{"locale":"private-preference"}']);
        $this->database()->table('posts')->update(['ip_address' => '203.0.113.7']);

        $this->rename();
        $this->api('POST', '/posts', 'posts', ['content' => 'Not queued'], ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]]);
        $this->api('DELETE', '/posts/12');
        $this->api('DELETE', '/discussions/1');
        $this->api('DELETE', '/users/2');

        $this->assertCount(5, $this->jobs());

        $payloads = stripslashes(implode("\n", array_column($this->jobs(), 'payload')));
        foreach (['$2y$', 'secret-hash', '@machine.local', 'private-preference', '203.0.113.7', '127.0.0.1', 'Not queued', 'webhooks.test'] as $private) {
            $this->assertStringNotContainsString($private, $payloads);
        }

        $this->work();
        $this->assertEqualsCanonicalizing(
            ['Renamed discussion `Public topic`', 'New post in `Better topic`', 'Deleted post in `Better topic`', 'Deleted discussion `Better topic`', 'Deleted user `normal`'],
            $this->titles('hook')
        );
        $texts = array_column(array_column(array_column($this->payloads('hook'), 'attachments'), 0), 'text', 'title');
        $this->assertSame('Content of post 2 in 1', $texts['Deleted post in `Better topic`']);
    }

    #[Test]
    public function the_display_name_of_a_deleted_user(): void
    {
        $this->useDatabaseQueue();
        $this->extend((new Extend\User())->displayNameDriver('test', Fixtures\DisplayNameDriver::class));
        $this->setting('display_name_driver', 'test');
        $this->webhook('hook', Group::ADMINISTRATOR_ID);

        $this->api('DELETE', '/users/2');
        $this->work();

        $this->assertSame(['Deleted user `Member no. 2`'], $this->titles('hook'));
    }

    #[Test]
    public function nothing_is_queued_or_looked_up_without_a_subscriber(): void
    {
        $this->useDatabaseQueue();
        $this->webhook('other', Group::GUEST_ID, ['events' => json_encode([Posted::class])]);
        $this->webhook('none', Group::GUEST_ID, ['events' => '[]']);
        $this->webhook('invalid', Group::GUEST_ID, ['service' => 'discord']);
        $this->app();

        // Core itself has no listeners for these.
        $group = Group::query()->findOrFail(10);
        $admin = User::query()->findOrFail(1);
        $this->database()->flushQueryLog();
        $this->database()->enableQueryLog();
        $this->dispatch(new \Flarum\Group\Event\Renamed($group, 'Old', 'Olds', $admin));
        $this->dispatch(new \Flarum\Group\Event\Deleting($group, $admin, []));
        $this->dispatch(new \Flarum\Group\Event\Deleted($group, $admin));

        foreach (array_column($this->database()->getQueryLog(), 'query') as $query) {
            $this->assertMatchesRegularExpression('/ from .\w*webhooks.$/', $query);
        }
        $this->assertCount(0, $this->jobs());
    }

    #[Test]
    public function many_webhooks_do_not_repeat_queries(): void
    {
        for ($i = 0; $i < 8; $i++) {
            $this->webhook("hook$i", Group::GUEST_ID, ['tag_id' => json_encode([self::PUBLIC_TAG])]);
        }

        // The test case fails requests that repeat a query for each record.
        $this->assertSame(200, $this->rename());
        $this->assertSame(204, $this->api('DELETE', '/posts/12'));
        $this->assertCount(16, $this->requests);
    }

    #[Test]
    public function jobs_wait_for_the_transaction(): void
    {
        $this->webhook('hook', Group::ADMINISTRATOR_ID);
        $this->app();
        $event = $this->renamed();

        $this->database()->transaction(function () use ($event) {
            $this->dispatch($event);
            $this->assertCount(0, $this->requests);
        });
        $this->assertCount(1, $this->requests);

        try {
            $this->database()->transaction(function () use ($event) {
                $this->dispatch($event);

                throw new \RuntimeException('Roll back');
            });
        } catch (\RuntimeException) {
        }
        $this->assertCount(1, $this->requests);
    }

    #[Test]
    #[DataProvider('queues')]
    public function messages_are_in_the_forums_language(bool $worker): void
    {
        if ($worker) {
            $this->useDatabaseQueue();
        }
        $this->setting('default_locale', 'de');
        $this->webhook('hook', Group::ADMINISTRATOR_ID);
        $locales = $this->app()->getContainer()->make('flarum.locales');
        $locales->addLocale('de', 'Deutsch');
        $locales->addLocale('fr', 'Français');
        foreach (['de', 'fr'] as $locale) {
            $locales->getTranslator()->addResource('array', ['fof-webhooks.actions.discussion.renamed.title' => "$locale {1}"], $locale, 'messages+intl-icu');
        }
        $locales->getTranslator()->addLoader('array', new \Symfony\Component\Translation\Loader\ArrayLoader());

        $locales->setLocale('fr');
        $this->dispatch($this->renamed());

        if ($worker) {
            $this->work();
        }

        $this->assertSame(['de Old'], $this->titles('hook'));
        $this->assertSame('fr', $locales->getLocale());
    }

    #[Test]
    public function records_deleted_before_the_job_runs(): void
    {
        $this->useDatabaseQueue();
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
        $this->webhook('guest', Group::GUEST_ID);

        $this->rename();
        $this->api('PATCH', '/posts/62', 'posts', ['content' => 'Edited']);
        $this->database()->table('posts')->whereIn('discussion_id', [1, 6])->delete();
        $this->database()->table('discussions')->whereIn('id', [1, 6])->delete();
        $this->work();

        $this->assertSame([], $this->titles('guest'));
        $this->assertSame(['Renamed discussion `Public topic`', 'Edited post in `Headless public topic`'], $this->titles('admin'));
        $this->assertCount(0, $this->jobs());
        $this->assertSame([], $this->failed);
    }

    #[Test]
    public function a_webhook_changed_before_the_job_runs(): void
    {
        $this->useDatabaseQueue();
        $this->webhook('unsubscribed', Group::ADMINISTRATOR_ID);
        $this->webhook('deleted', Group::ADMINISTRATOR_ID);

        $this->rename();
        $this->database()->table('webhooks')->where('id', 1)->update(['events' => '[]']);
        $this->database()->table('webhooks')->where('id', 2)->delete();
        $this->work();

        $this->assertCount(0, $this->requests);
        $this->assertCount(0, $this->jobs());
    }

    #[Test]
    public function jobs_queued_by_2_0_are_split_up(): void
    {
        $this->useDatabaseQueue();
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
        $this->webhook('failing', Group::ADMINISTRATOR_ID);
        $this->webhook('guest', Group::GUEST_ID);
        $this->answers['failing'] = [new Response(500), new Response(200)];
        $this->app();

        $post = Post::query()->with('discussion')->findOrFail(12);
        $event = new Posted($post, User::query()->findOrFail(1));
        $command = 'O:'.strlen(HandleEvent::class).':"'.HandleEvent::class.'":2:{'
            .serialize('name').serialize(Posted::class)
            .serialize('event').serialize(\Opis\Closure\serialize($event)).'}';
        $this->app()->getContainer()->make('flarum.queue.connection')->pushRaw(json_encode([
            'uuid' => 'legacy', 'displayName' => HandleEvent::class, 'job' => 'Illuminate\Queue\CallQueuedHandler@call',
            'maxTries' => null, 'data' => ['commandName' => HandleEvent::class, 'command' => $command],
        ]));

        $this->work();
        $this->assertCount(0, $this->requests);
        $this->work();
        $this->work();

        $this->assertCount(1, $this->payloads('admin'));
        $this->assertCount(2, $this->payloads('failing'));
        $this->assertCount(0, $this->payloads('guest'));
        $this->assertCount(0, $this->jobs());
    }

    public static function badEvents(): array
    {
        return ['string' => ['"x"'], 'object' => ['{"a":1}'], 'null' => ['null'], 'not JSON' => ['nope'], 'mixed' => ['[1,null,["a"]]']];
    }

    #[Test]
    #[DataProvider('badEvents')]
    public function bad_stored_events_are_harmless(string $events): void
    {
        $this->webhook('bad', Group::ADMINISTRATOR_ID, ['events' => $events]);
        $this->webhook('good', Group::ADMINISTRATOR_ID);

        $this->assertSame(200, $this->rename());
        $this->assertCount(0, $this->payloads('bad'));
        $this->assertCount(1, $this->payloads('good'));

        $response = $this->apiResponse('GET', '/fof-webhooks');
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], json_decode((string) $response->getBody(), true)['data'][0]['attributes']['events']);
    }
}
