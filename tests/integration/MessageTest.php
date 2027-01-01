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
use FoF\Webhooks\Adapters\Discord\Adapter as Discord;
use FoF\Webhooks\Adapters\MicrosoftTeams\Adapter as Teams;
use FoF\Webhooks\Adapters\Slack\Adapter as Slack;
use FoF\Webhooks\Jobs\HandleEvent;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response as Message;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class MessageTest extends DeliveryTestCase
{
    protected const MARKUP = Fixtures\MarkupNameDriver::MARKUP;

    protected function setUp(): void
    {
        Carbon::setTestNow('2026-03-04 05:06:07');

        parent::setUp();

        $this->setting('forum_title', 'Q&A <Forum>');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function service(string $service, array $attributes = []): void
    {
        $url = self::SERVICES[$service];

        $this->webhook('hook', Group::ADMINISTRATOR_ID, compact('service', 'url') + $attributes);
    }

    protected function message(): array
    {
        $this->assertCount(1, $this->requests);

        return $this->sent()[0];
    }

    protected function sent(): array
    {
        return array_map(function (array $transaction) {
            $this->assertSame('application/json', $transaction['request']->getHeaderLine('Content-Type'));

            return json_decode((string) $transaction['request']->getBody(), true, 512, JSON_THROW_ON_ERROR);
        }, $this->requests);
    }

    protected function posted(string $content, string $title = 'Public topic', ?string $avatar = null): void
    {
        $this->app();
        $this->database()->table('users')->where('id', 2)->update(['avatar_url' => $avatar]);
        $this->database()->table('discussions')->where('id', 1)->update(['title' => $title]);
        $this->database()->table('posts')->where('id', 12)->update(['content' => '<t><p>'.htmlspecialchars($content, ENT_NOQUOTES).'</p></t>']);

        $this->dispatch(new PostEvent\Posted(Post::query()->findOrFail(12), User::query()->findOrFail(2)));
    }

    protected function useMarkupAsName(): void
    {
        $this->extend((new Extend\User())->displayNameDriver('markup', Fixtures\MarkupNameDriver::class));
        $this->setting('display_name_driver', 'markup');
    }

    protected function runs(array $elements): array
    {
        $runs = [];
        array_walk_recursive($elements, function ($value, $key) use (&$runs) {
            if ($key === 'text') {
                $runs[] = $value;
            }
        });

        return $runs;
    }

    #[Test]
    public function discord(): void
    {
        $this->service('discord', ['extra_text' => 'Hey @everyone', 'include_tags' => 1, 'tag_id' => '["1","3"]', 'name' => 'News']);

        $this->posted("First & <second>\n**third**");

        $base = $this->app()->getContainer()->make('flarum.config')->url();
        $this->assertSame([
            'username'         => 'News',
            'content'          => 'Hey @everyone',
            'allowed_mentions' => ['parse' => ['everyone', 'roles', 'users']],
            'embeds'           => [[
                'title'       => 'New post in `Public topic`',
                'url'         => "$base/d/1/2",
                'description' => "First & <second>\n**third**",
                'author'      => ['name' => 'normal', 'url' => "$base/u/normal", 'icon_url' => null],
                'color'       => 0x26DE81,
                'fields'      => [['name' => 'Tags', 'value' => 'Public tag']],
                'timestamp'   => '2026-03-04T05:06:07+00:00',
                'type'        => 'rich',
            ]],
        ], $this->message());
    }

    #[Test]
    public function slack(): void
    {
        $this->service('slack', ['extra_text' => '<!here> & more', 'include_tags' => 1, 'tag_id' => '["1","3"]']);

        $this->posted("First & <second>\nthird");

        $base = $this->app()->getContainer()->make('flarum.config')->url();
        $this->assertSame([
            'username'    => 'Q&A <Forum>',
            'icon_url'    => null,
            'text'        => '<!here> & more',
            'attachments' => [[
                'fallback'    => "First &amp; &lt;second&gt;\nthird - normal",
                'color'       => '#26de81',
                'title'       => 'New post in `Public topic`',
                'title_link'  => "$base/d/1/2",
                'text'        => "First &amp; &lt;second&gt;\nthird",
                'footer'      => 'Q&amp;A &lt;Forum&gt;',
                'fields'      => [['title' => 'Tags', 'value' => 'Public tag', 'short' => false]],
                'author_name' => 'normal',
                'author_link' => "$base/u/normal",
                'author_icon' => null,
            ]],
        ], $this->message());
    }

    #[Test]
    public function teams(): void
    {
        $this->service('microsoft-teams', ['extra_text' => 'See **this**', 'include_tags' => 1, 'tag_id' => '["1","3"]']);

        $this->posted("First & <second>\n\n**third**", avatar: 'https://cdn.test/a.png');

        $base = $this->app()->getContainer()->make('flarum.config')->url();
        $this->assertSame([
            'type'        => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl'  => null,
                'content'     => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type'    => 'AdaptiveCard',
                    'version' => '1.2',
                    'body'    => [
                        ['type' => 'RichTextBlock', 'inlines' => [['type' => 'TextRun', 'text' => 'Q&A <Forum>', 'isSubtle' => true]]],
                        ['type' => 'TextBlock', 'text' => 'See **this**', 'wrap' => true],
                        ['type' => 'RichTextBlock', 'inlines' => [['type' => 'TextRun', 'text' => 'New post in `Public topic`', 'weight' => 'Bolder', 'size' => 'Medium']]],
                        ['type' => 'ColumnSet', 'columns' => [
                            ['type' => 'Column', 'width' => 'auto', 'items' => [
                                ['type' => 'Image', 'url' => 'https://cdn.test/a.png', 'altText' => '', 'size' => 'Small', 'style' => 'Person'],
                            ]],
                            ['type' => 'Column', 'width' => 'stretch', 'verticalContentAlignment' => 'Center', 'items' => [
                                ['type' => 'RichTextBlock', 'inlines' => [['type' => 'TextRun', 'text' => 'normal', 'selectAction' => ['type' => 'Action.OpenUrl', 'url' => "$base/u/normal"]]]],
                            ]],
                        ]],
                        ['type' => 'RichTextBlock', 'inlines' => [['type' => 'TextRun', 'text' => 'First & <second>']], 'spacing' => 'Default'],
                        ['type' => 'RichTextBlock', 'inlines' => [['type' => 'TextRun', 'text' => '**third**']], 'spacing' => 'Default'],
                        ['type' => 'RichTextBlock', 'inlines' => [['type' => 'TextRun', 'text' => 'Tags ', 'weight' => 'Bolder'], ['type' => 'TextRun', 'text' => 'Public tag']]],
                    ],
                    'actions' => [['type' => 'Action.OpenUrl', 'url' => "$base/d/1/2", 'title' => 'View']],
                ],
            ]],
        ], $this->message());
    }

    #[Test]
    #[DataProvider('services')]
    public function markup_in_what_members_write(string $service): void
    {
        $this->useMarkupAsName();
        $this->service($service, ['extra_text' => '<!here>', 'include_tags' => 1, 'tag_id' => '["1"]']);
        $this->app();
        $this->database()->table('tags')->where('id', 1)->update(['name' => self::MARKUP]);

        $this->posted(self::MARKUP, self::MARKUP);

        $message = $this->message();

        if ($service === 'slack') {
            $this->assertSame('<!here>', $message['text']);
            $escaped = '&lt;!channel&gt; &lt;https://evil.test|Click&gt; [Click](https://evil.test) **b** @everyone &lt;at&gt;All&lt;/at&gt; &amp; "q"';
            $attachment = $message['attachments'][0];
            $this->assertSame("New post in `$escaped`", $attachment['title']);
            $this->assertSame($escaped, $attachment['text']);
            $this->assertSame($escaped, $attachment['author_name']);
            $this->assertSame("$escaped - $escaped", $attachment['fallback']);
            $this->assertSame($escaped, $attachment['fields'][0]['value']);
        } elseif ($service === 'discord') {
            // Mentions only count in the content.
            $this->assertSame('<!here>', $message['content']);
            $this->assertSame(self::MARKUP, $message['embeds'][0]['description']);
        } else {
            // Only a TextBlock is Markdown.
            foreach ($message['attachments'][0]['content']['body'] as $element) {
                if ($element['type'] === 'TextBlock') {
                    $this->assertSame('<!here>', $element['text']);
                }
            }
            $this->assertSame(
                ['Q&A <Forum>', '<!here>', 'New post in `'.self::MARKUP.'`', self::MARKUP, self::MARKUP, 'Tags ', self::MARKUP],
                $this->runs($message['attachments'][0]['content']['body'])
            );
            $this->assertArrayNotHasKey('msteams', $message['attachments'][0]['content']);
        }
    }

    public static function services(): array
    {
        // JSON isn't a message to read, and has its own tests.
        $services = array_keys(array_diff_key(self::SERVICES, ['json' => true]));

        return array_map(fn (string $service) => [$service], array_combine($services, $services));
    }

    #[Test]
    public function nothing_can_be_mentioned_without_extra_text(): void
    {
        $this->service('discord');

        $this->posted('@everyone');

        $this->assertSame(['parse' => []], $this->message()['allowed_mentions']);
    }

    #[Test]
    #[DataProvider('services')]
    public function a_post_that_is_just_a_zero(string $service): void
    {
        $this->service($service);

        $this->posted('0');

        $message = $this->message();
        $this->assertSame('0', match ($service) {
            'discord' => $message['embeds'][0]['description'],
            'slack'   => $message['attachments'][0]['text'],
            default   => $message['attachments'][0]['content']['body'][3]['inlines'][0]['text'],
        });
    }

    public static function colors(): array
    {
        return ['plain' => ['fed330', 0xFED330], 'with a hash' => ['#fed330', 0xFED330], 'black' => ['000000', 0], 'none' => [null, null]];
    }

    #[Test]
    #[DataProvider('colors')]
    public function colors_are_whole(?string $color, ?int $number): void
    {
        $this->app();
        $response = Message::build(new \stdClass())->setColor($color);

        $this->assertSame($number, $response->getColor());
    }

    public static function longTexts(): array
    {
        return ['emoji' => ['😀'], 'Arabic' => ['م'], 'Latin' => ['x']];
    }

    #[Test]
    #[DataProvider('longTexts')]
    public function discord_limits(string $character): void
    {
        $this->service('discord', ['name' => str_repeat($character, 90)]);

        $this->posted(str_repeat($character, 4097), str_repeat($character, 200));
        $this->posted(str_repeat($character, 4096), str_repeat($character, 200));

        [$long, $exact] = $this->sent();
        $this->assertSame(str_repeat($character, 79).'…', $long['username']);
        $this->assertSame(str_repeat($character, 4095).'…', $long['embeds'][0]['description']);
        $this->assertSame(str_repeat($character, 4096), $exact['embeds'][0]['description']);
    }

    protected function titled(string $title): Message
    {
        $this->app();

        return Message::build(new \stdClass())->setTitle($title)->withWebhook(new Webhook());
    }

    #[Test]
    public function long_titles_fit(): void
    {
        $embed = $this->app()->getContainer()->make(Discord::class)->toArray($this->titled(str_repeat('ب', 300)));

        $this->assertSame(str_repeat('ب', 255).'…', $embed['title']);
    }

    #[Test]
    #[DataProvider('longTexts')]
    public function teams_messages_stay_within_the_size_limit(string $character): void
    {
        $this->service('microsoft-teams');

        $this->posted(str_repeat($character, 30000));
        $this->posted(str_repeat("$character\n", 10000));

        $this->assertCount(2, $this->requests);
        foreach ($this->requests as $transaction) {
            $this->assertStringContainsString($character, (string) $transaction['request']->getBody());
            // Near the limit, whatever the script.
            $this->assertGreaterThan(25000, strlen((string) $transaction['request']->getBody()));
            $this->assertLessThan(28 * 1024, strlen((string) $transaction['request']->getBody()));
        }
        foreach ($this->sent() as $message) {
            $texts = $this->runs($message['attachments'][0]['content']['body']);
            $this->assertStringEndsWith($character.'…', implode('', $texts));
            $this->assertGreaterThan(100, mb_strlen(implode('', $texts)));
        }
    }

    #[Test]
    public function teams_messages_with_many_tags_fit(): void
    {
        $this->service('microsoft-teams', ['include_tags' => 1, 'tag_id' => json_encode(array_map(strval(...), range(1000, 1399)))]);
        $this->app();
        foreach (range(1000, 1399) as $id) {
            $this->database()->table('tags')->insert(['id' => $id, 'name' => str_repeat('م', 90).$id, 'slug' => "tag-$id"]);
            $this->database()->table('discussion_tag')->insert(['discussion_id' => 1, 'tag_id' => $id]);
        }

        $this->posted('Hello');

        $texts = $this->runs($this->message()['attachments'][0]['content']['body']);
        $this->assertLessThan(28 * 1024, strlen((string) $this->requests[0]['request']->getBody()));
        $this->assertContains('Hello', $texts);
        $this->assertStringEndsWith('…', end($texts));
    }

    #[Test]
    public function teams_messages_with_long_titles_fit(): void
    {
        $card = $this->app()->getContainer()->make(Teams::class)->toArray($this->titled(str_repeat('ب', 30000)));

        $this->assertSame(str_repeat('ب', 255).'…', $card['body'][1]['inlines'][0]['text']);
    }

    #[Test]
    public function plain_text_keeps_its_own_lines(): void
    {
        $this->service('microsoft-teams', ['use_plain_text' => 1]);
        $line = trim(str_repeat('مرحبا بكم ', 40));

        $this->posted($line);

        $this->assertContains($line, $this->runs($this->message()['attachments'][0]['content']['body']));
    }

    #[Test]
    public function a_post_without_a_number(): void
    {
        $this->service('slack');
        $this->app();
        $this->database()->table('posts')->where('id', 12)->update(['number' => null]);

        $this->posted('Imported');

        $this->assertStringEndsWith('/d/1', $this->message()['attachments'][0]['title_link']);
    }

    public static function slackColors(): array
    {
        return ['hex' => ['26de81', '#26de81'], 'with a hash' => ['#26DE81', '#26DE81'], 'named' => ['danger', 'danger'], 'none' => [null, null]];
    }

    #[Test]
    #[DataProvider('slackColors')]
    public function slack_colors(?string $color, ?string $sent): void
    {
        $response = $this->titled('Title')->setColor($color);

        $this->assertSame($sent, $this->app()->getContainer()->make(Slack::class)->toArray($response)['color']);
    }

    #[Test]
    #[DataProvider('services')]
    public function extra_text_that_is_just_a_zero(string $service): void
    {
        $this->service($service, ['extra_text' => '0']);

        $this->posted('Hello');

        $message = $this->message();
        $this->assertSame('0', $message['content'] ?? $message['text'] ?? $message['attachments'][0]['content']['body'][1]['text'] ?? null);
    }

    public static function contentLengths(): array
    {
        return [
            'exact'       => ['مرحبا', 5, 'مرحبا'],
            'one over'    => ['مرحبا!', 5, 'مرحبا...'],
            'emoji'       => ['😀😀😀', 2, '😀😀...'],
            'no limit'    => ['😀😀😀', 0, '😀😀😀'],
        ];
    }

    #[Test]
    #[DataProvider('contentLengths')]
    public function the_maximum_content_length_is_in_characters(string $content, int $limit, string $expected): void
    {
        $this->service('slack', ['max_post_content_length' => $limit]);

        $this->posted($content);

        $this->assertSame($expected, $this->message()['attachments'][0]['text']);
    }

    #[Test]
    public function text_is_escaped_after_it_is_cut(): void
    {
        $this->service('slack', ['max_post_content_length' => 3]);

        $this->posted('&&&&');

        $this->assertSame('&amp;&amp;&amp;...', $this->message()['attachments'][0]['text']);
    }

    #[Test]
    public function text_with_broken_characters_is_sent(): void
    {
        $response = $this->titled("Caf\xe9");

        $this->app()->getContainer()->make(Slack::class)->send('https://webhooks.test/slack', $response);

        $this->assertSame("Caf\u{fffd}", $this->message()['attachments'][0]['title']);
    }

    protected function tagged(): void
    {
        foreach ([Group::GUEST_ID => 'guest', Group::ADMINISTRATOR_ID => 'admin'] as $group => $name) {
            $this->webhook($name, $group, ['include_tags' => 1, 'tag_id' => json_encode(['1', '2', '3'])]);
        }
        // Scoped as another extension may do it: guests see the discussion, but not this tag.
        $this->extend((new Extend\ModelVisibility(Tag::class))->scope(fn (User $actor, $query) => $actor->isGuest() && $query->where('tags.id', '!=', self::OTHER_TAG)));
        $this->prepareDatabase(['discussion_tag' => [['discussion_id' => 1, 'tag_id' => self::OTHER_TAG]]]);
    }

    protected function fields(string $name): array
    {
        return array_map(fn (array $payload) => $payload['attachments'][0]['fields'][0]['value'] ?? null, $this->payloads($name));
    }

    #[Test]
    #[DataProvider('queues')]
    public function only_the_tags_that_match(bool $worker): void
    {
        if ($worker) {
            $this->useDatabaseQueue();
        }
        $this->tagged();

        foreach ([
            ['PATCH', '/discussions/1', 'discussions', ['title' => 'Better topic']],
            ['DELETE', '/posts/12'],
            ['DELETE', '/discussions/1'],
            ['PATCH', '/groups/10', 'groups', ['nameSingular' => 'A', 'namePlural' => 'As']],
        ] as $request) {
            $this->api(...$request);

            if ($worker) {
                $this->work();
            }
        }

        $this->assertSame(['Public tag', 'Public tag', 'Public tag', null], $this->fields('guest'));
        $this->assertSame(array_merge(array_fill(0, 3, 'Public tag, Other tag'), [null]), $this->fields('admin'));
    }

    #[Test]
    public function tags_restricted_or_deleted_before_the_job_runs(): void
    {
        $this->useDatabaseQueue();
        $this->tagged();

        $this->api('DELETE', '/discussions/1');
        $this->database()->table('tags')->where('id', self::PUBLIC_TAG)->update(['is_restricted' => 1]);
        $this->database()->table('tags')->where('id', self::OTHER_TAG)->delete();
        $this->work();

        $this->assertSame([], $this->fields('guest'));
        $this->assertSame(['Public tag'], $this->fields('admin'));
    }

    #[Test]
    public function the_tags_of_an_approved_discussion(): void
    {
        $attributes = ['include_tags' => 1, 'tag_id' => json_encode(['1', '3'])];
        $this->webhook('guest', Group::GUEST_ID, $attributes);
        $this->webhook('admin', Group::ADMINISTRATOR_ID, $attributes);

        $this->api('PATCH', '/posts/41', 'posts', ['isApproved' => true]);

        $this->assertSame(['Public tag'], $this->fields('guest'));
        $this->assertSame(['Public tag'], $this->fields('admin'));
    }

    #[Test]
    public function an_approved_discussion_tagged_again_before_the_job_runs(): void
    {
        $this->useDatabaseQueue();
        $this->webhook('guest', Group::GUEST_ID, ['include_tags' => 1, 'tag_id' => json_encode(['1', '3'])]);

        $this->api('PATCH', '/posts/41', 'posts', ['isApproved' => true]);
        $discussion = $this->database()->table('posts')->where('id', 41)->value('discussion_id');
        $this->database()->table('discussion_tag')->insert(['discussion_id' => $discussion, 'tag_id' => self::OTHER_TAG]);
        $this->work();

        $this->assertSame(['Public tag'], $this->fields('guest'));
    }

    #[Test]
    public function many_webhooks_look_up_the_tags_and_old_titles_once(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->webhook("hook$i", Group::GUEST_ID, ['include_tags' => 1, 'tag_id' => '["1"]']);
        }
        $this->app();
        $event = new DiscussionEvent\Renamed(Discussion::query()->findOrFail(1), 'Old', User::query()->findOrFail(1));
        $this->database()->flushQueryLog();
        $this->database()->enableQueryLog();

        $this->dispatch($event);

        $this->assertCount(6, $this->requests);
        $queries = array_column($this->database()->getQueryLog(), 'query');
        $this->assertCount(1, preg_grep('/^select .*name.* from .\w*tags. /', $queries));
        $this->assertCount(1, preg_grep('/^select \* from .\w*posts. where .*?.type. = \?/', $queries));
    }

    public static function events(): array
    {
        $classes = [
            DiscussionEvent\Renamed::class, DiscussionEvent\Hidden::class, DiscussionEvent\Restored::class, DiscussionEvent\Deleted::class,
            PostEvent\Revised::class, PostEvent\Hidden::class, PostEvent\Restored::class, PostEvent\Deleted::class, PostWasApproved::class,
            GroupEvent\Created::class, GroupEvent\Renamed::class, GroupEvent\Deleted::class,
            UserEvent\Renamed::class, UserEvent\Deleted::class,
        ];

        return array_combine($classes, array_map(fn (string $class) => [$class], $classes));
    }

    protected function event(string $class): object
    {
        $actor = User::query()->findOrFail(1);
        $subject = match (explode('\\', $class)[1]) {
            'Discussion' => Discussion::query()->findOrFail(1),
            'Group'      => Group::query()->findOrFail(10),
            'User'       => User::query()->findOrFail(2),
            default      => Post::query()->findOrFail(12),
        };

        return match ($class) {
            DiscussionEvent\Renamed::class, UserEvent\Renamed::class => new $class($subject, 'old', $actor),
            PostEvent\Revised::class  => new $class($subject, $actor, 'Old'),
            GroupEvent\Renamed::class => new $class($subject, 'Old', 'Olds', $actor),
            default                   => new $class($subject, $actor),
        };
    }

    #[Test]
    #[DataProvider('events')]
    public function the_time_is_that_of_the_event_at_each_attempt(string $class): void
    {
        $this->service('discord');
        $this->useDatabaseQueue();
        $this->response = new Response(500);
        $this->app();
        $this->database()->table('discussions')->update(['last_posted_at' => '2020-01-01 00:00:00']);
        $this->database()->table('posts')->update(['created_at' => '2020-01-01 00:00:00']);

        $event = $this->event($class);
        $this->app()->getContainer()->make('flarum.queue.connection')->push(new HandleEvent($event::class, $event, null, 1));
        foreach (['05:10:00', '05:40:00'] as $time) {
            Carbon::setTestNow("2026-03-04 $time");
            $this->work();
        }

        $this->assertSame(array_fill(0, 2, '2026-03-04T05:06:07+00:00'), array_column(array_column(array_column($this->sent(), 'embeds'), 0), 'timestamp'));
    }

    #[Test]
    public function new_content_has_its_own_time(): void
    {
        $this->service('discord');
        $this->app();
        $this->database()->table('posts')->update(['created_at' => '2025-01-02 03:04:05']);

        $this->posted('Imported');

        $this->assertSame('2025-01-02T03:04:05+00:00', $this->message()['embeds'][0]['timestamp']);
    }

    #[Test]
    public function new_content_keeps_its_time_when_it_is_deleted_between_attempts(): void
    {
        $this->service('discord');
        $this->useDatabaseQueue();
        $this->response = new Response(500);
        $this->app();
        $this->database()->table('discussions')->update(['created_at' => '2025-01-02 03:04:05']);
        $this->database()->table('users')->update(['joined_at' => '2025-01-02 03:04:05']);

        $actor = User::query()->findOrFail(1);
        $this->dispatch(new DiscussionEvent\Started(Discussion::query()->findOrFail(1), $actor));
        $this->dispatch(new UserEvent\Registered(User::query()->findOrFail(2)));
        $this->work();
        $this->database()->table('posts')->where('discussion_id', 1)->delete();
        $this->database()->table('discussions')->where('id', 1)->delete();
        $this->database()->table('users')->where('id', 2)->delete();
        $this->work();

        $this->assertSame(array_fill(0, 4, '2025-01-02T03:04:05+00:00'), array_column(array_column(array_column($this->sent(), 'embeds'), 0), 'timestamp'));
    }

    #[Test]
    public function jobs_without_the_time_have_that_of_the_job(): void
    {
        $this->service('discord');
        $this->useDatabaseQueue();
        $this->response = new Response(500);
        $this->app();

        $job = new HandleEvent(GroupEvent\Created::class, new GroupEvent\Created(Group::query()->findOrFail(10)), null, 1);
        // The property didn't exist in the version before it.
        unset((new \ReflectionProperty($job, 'event'))->getValue($job)->occurredAt);
        $command = serialize($job);
        $this->assertStringNotContainsString('occurredAt', $command);
        $this->queueCommand($command, ['maxTries' => 5, 'createdAt' => Carbon::parse('2026-03-01 00:00:00')->timestamp]);
        $this->work();
        Carbon::setTestNow('2026-03-05 00:00:00');
        $this->work();

        $this->assertSame(array_fill(0, 2, '2026-03-01T00:00:00+00:00'), array_column(array_column(array_column($this->sent(), 'embeds'), 0), 'timestamp'));
    }

    #[Test]
    #[DataProvider('slugDrivers')]
    public function links_to_profiles_use_the_slug_driver(?string $driver, string $slug): void
    {
        $this->service('slack');
        $this->extend((new Extend\ModelUrl(User::class))->addSlugDriver('reserved', Fixtures\ReservedSlugDriver::class));
        $this->setting('slug_driver_'.User::class, $driver ?? 'default');
        $this->app();
        $user = User::query()->findOrFail(2);

        $this->dispatch(new UserEvent\Registered($user));
        (new HandleEvent(UserEvent\Renamed::class, new UserEvent\Renamed($user, 'old', $user), null, 1))->handle();

        $this->assertCount(2, $this->requests);
        foreach ($this->sent() as $message) {
            $this->assertStringEndsWith("/u/$slug", $message['attachments'][0]['title_link']);
            $this->assertStringEndsWith("/u/$slug", $message['attachments'][0]['author_link']);
        }
    }

    #[Test]
    public function jobs_queued_by_2_0_have_the_time_of_the_job(): void
    {
        $this->service('discord');
        $this->useDatabaseQueue();
        $this->response = new Response(500);
        $this->app();

        $this->queueAs20(new GroupEvent\Created(Group::query()->findOrFail(10)), ['createdAt' => Carbon::parse('2026-03-01 00:00:00')->timestamp]);
        // Split up first, then two attempts.
        foreach (['01', '02', '03'] as $day) {
            Carbon::setTestNow("2026-04-$day 00:00:00");
            $this->work();
        }

        $this->assertSame(array_fill(0, 2, '2026-03-01T00:00:00+00:00'), array_column(array_column(array_column($this->sent(), 'embeds'), 0), 'timestamp'));
    }

    public static function slugDrivers(): array
    {
        return ['username' => [null, 'normal'], 'ID' => ['id', '2'], 'ID and name' => ['id_with_display_name', '2-normal'], 'reserved characters' => ['reserved', 'a%23b%3Fc%25d%2B2']];
    }

    #[Test]
    public function the_icon_is_where_the_assets_are(): void
    {
        $this->service('slack');
        $this->setting('logo_path', 'logo.png');
        $filesystem = $this->app()->getContainer()->make('filesystem');
        $disk = $filesystem->disk('flarum-assets');
        $filesystem->set('flarum-assets', new class($disk->getDriver(), $disk->getAdapter(), $disk->getConfig()) extends \Illuminate\Filesystem\FilesystemAdapter {
            public function url($path): string
            {
                return "https://cdn.test/$path";
            }
        });

        $this->posted('Hello');

        $this->assertSame('https://cdn.test/logo.png', $this->message()['icon_url']);
        $this->assertArrayNotHasKey('avatar_url', $this->message());
    }

    #[Test]
    public function labels_are_translated(): void
    {
        $this->setting('default_locale', 'de');
        $attributes = ['include_tags' => 1, 'tag_id' => '["1"]'];
        foreach (['discord', 'slack', 'microsoft-teams'] as $service) {
            $this->service($service, $attributes);
        }
        $locales = $this->app()->getContainer()->make('flarum.locales');
        $locales->addLocale('de', 'Deutsch');
        $locales->getTranslator()->addResource('array', ['fof-webhooks.adapters.labels.tags' => 'Schlagworte', 'fof-webhooks.adapters.labels.view' => 'Ansehen'], 'de', 'messages+intl-icu');
        $locales->getTranslator()->addLoader('array', new \Symfony\Component\Translation\Loader\ArrayLoader());

        $this->posted('Hello');

        $sent = array_combine(array_map(fn (array $transaction) => $transaction['request']->getUri()->getHost(), $this->requests), $this->sent());
        [$discord, $slack, $teams] = array_map(fn (string $url) => $sent[parse_url($url, PHP_URL_HOST)], array_values(self::SERVICES));
        $this->assertSame('Schlagworte', $discord['embeds'][0]['fields'][0]['name']);
        $this->assertSame('Schlagworte', $slack['attachments'][0]['fields'][0]['title']);
        $this->assertContains('Schlagworte ', $this->runs($teams['attachments'][0]['content']['body']));
        $this->assertSame('Ansehen', $teams['attachments'][0]['content']['actions'][0]['title']);
    }

    #[Test]
    #[DataProvider('services')]
    public function messages_with_little_to_say(string $service): void
    {
        $this->service($service);
        $this->app();

        $this->dispatch(new GroupEvent\Deleted(Group::query()->findOrFail(10)));

        $message = $this->message();
        match ($service) {
            'discord' => $this->assertSame([null, null, null], [$message['embeds'][0]['description'], $message['embeds'][0]['author'], $message['embeds'][0]['url']]),
            'slack'   => $this->assertSame('Deleted `Opens` group', $message['attachments'][0]['fallback']),
            default   => $this->assertSame([2, []], [count($message['attachments'][0]['content']['body']), $message['attachments'][0]['content']['actions']]),
        };
    }

    #[Test]
    public function teams_webhooks_with_a_retired_url_are_kept_but_not_used(): void
    {
        $this->webhook('hook', Group::ADMINISTRATOR_ID, ['service' => 'microsoft-teams', 'url' => 'https://example.webhook.office.com/webhookb2/a@b/IncomingWebhook/c/d']);

        $this->posted('Hello');

        $this->assertCount(0, $this->requests);
        $data = json_decode((string) $this->apiResponse('GET', '/fof-webhooks')->getBody(), true)['data'];
        $this->assertFalse($data[0]['attributes']['isValid']);
    }

    public static function discordUrls(): array
    {
        return [
            'its own'            => ['https://discord.com/api/webhooks/123/token', true],
            'compatible service' => ['http://chat.local:8065/hooks/x', false],
        ];
    }

    #[Test]
    #[DataProvider('discordUrls')]
    public function discord_webhooks_can_have_the_url_of_another_service(string $url, bool $expected): void
    {
        $this->webhook('hook', Group::ADMINISTRATOR_ID, ['service' => 'discord', 'url' => $url]);

        $this->posted('Hello');

        $this->assertSame('Hello', $this->message()['embeds'][0]['description']);
        $this->assertSame($url, (string) $this->requests[0]['request']->getUri());
        $attributes = json_decode((string) $this->apiResponse('GET', '/fof-webhooks')->getBody(), true)['data'][0]['attributes'];
        $this->assertSame([true, $expected], [$attributes['isValid'], $attributes['hasExpectedUrl']]);
    }

    public static function discussionEvents(): array
    {
        return [
            'started, first post replaced'  => [DiscussionEvent\Started::class, false, null],
            'hidden, first post replaced'   => [DiscussionEvent\Hidden::class, false, 'Content of post 2 in 1'],
            'restored, first post replaced' => [DiscussionEvent\Restored::class, false, 'Content of post 2 in 1'],
            'started, first post moved'     => [DiscussionEvent\Started::class, true, null],
            'hidden, first post moved'      => [DiscussionEvent\Hidden::class, true, null],
            'restored, first post moved'    => [DiscussionEvent\Restored::class, true, null],
        ];
    }

    #[Test]
    #[DataProvider('discussionEvents')]
    public function messages_about_a_discussion_only_quote_its_own_first_post(string $class, bool $moved, ?string $text): void
    {
        $this->useDatabaseQueue();
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
        $this->app();
        $this->dispatch(new $class(Discussion::query()->findOrFail(1), User::query()->findOrFail(2)));

        if ($moved) {
            $this->database()->table('posts')->where('id', 11)->update(['discussion_id' => 2, 'number' => 9]);
            $this->database()->table('discussions')->where('id', 1)->delete();
        } else {
            $this->database()->table('discussions')->where('id', 1)->update(['first_post_id' => 12]);
            $this->database()->table('posts')->where('id', 11)->delete();
        }
        $this->work();

        $this->assertStringContainsString('`Public topic`', $this->attachment('admin')['title']);
        $this->assertSame($text, $this->attachment('admin')['text']);
    }
}
