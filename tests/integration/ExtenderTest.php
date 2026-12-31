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
use Flarum\Discussion\Event\UserRead;
use Flarum\Group\Group;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\User\EmailToken;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Webhooks\Extend\FoFWebhooksExtender;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Snapshots\EventSnapshot;
use FoF\Webhooks\Tests\integration\Fixtures\RecordingAdapter;
use FoF\Webhooks\Tests\integration\Fixtures\ThingAction;
use FoF\Webhooks\Tests\integration\Fixtures\ThingHappened;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ExtenderTest extends DeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->extend((new FoFWebhooksExtender())->listener(ThingAction::class)->adapter(RecordingAdapter::class));
        $this->webhook('hook', Group::ADMINISTRATOR_ID, ['service' => 'recording', 'events' => json_encode([ThingHappened::class])]);
    }

    protected function event(): ThingHappened
    {
        $this->app();
        $discussion = Discussion::query()->findOrFail(1);

        return (new ThingHappened(
            $discussion,
            User::query()->findOrFail(2),
            [Post::query()->findOrFail(11), Post::query()->findOrFail(12)],
            Group::query()->whereKey([10, 11])->orderBy('id')->get()->toBase(),
            Carbon::parse('2026-01-02'),
            Fixtures\Level::High
        ))->withDetail('reason', 'Because')->withDetail('discussion', $discussion);
    }

    #[Test]
    #[DataProvider('queues')]
    public function actions_can_read_the_events_properties(bool $worker): void
    {
        if ($worker) {
            $this->useDatabaseQueue();
        }

        $this->dispatch($this->event());

        if ($worker) {
            $payload = $this->jobs()[0]->payload;
            $this->assertStringNotContainsString('machine.local', $payload);
            $this->assertStringNotContainsString('Content of post', $payload);
            $this->work();
        }

        $message = $this->payloads('hook')[0];
        $this->assertSame(ThingHappened::class, $message['event']);
        $this->assertSame('Public topic', $message['attachments'][0]['title']);
        $this->assertSame([
            'email'      => 'normal@machine.local',
            'posts'      => ['Content of post 1 in 1', 'Content of post 2 in 1'],
            'groups'     => ['Opens', 'Secludeds'],
            'when'       => '2026-01-02',
            'level'      => 'high',
            'reason'     => 'Because',
            'same'       => true,
            'discussion' => 'Public topic',
            'actor'      => null,
        ], json_decode($message['attachments'][0]['text'], true));
    }

    #[Test]
    public function deleted_records_keep_their_other_attributes_and_relations(): void
    {
        $this->app();
        $post = Post::query()->with('discussion.tags', 'user')->findOrFail(12);
        $post->setAttribute('custom', 'Kept');
        $private = ['ip_address', 'guest_email', 'edit_token', 'accessToken', 'userEmail', 'APIKey', 'IPAddress', 'userIPs', 'clientIPv6'];
        foreach ($private as $attribute) {
            $post->setAttribute($attribute, 'secret');
        }
        $post->setAttribute('shippingZip', 'Kept');
        $post->exists = $post->discussion->exists = false;

        $restored = unserialize(serialize(new EventSnapshot((object) ['post' => $post])))->restore()->post;

        $this->assertFalse($restored->exists);
        $this->assertSame('Kept', $restored->custom);
        $this->assertSame('Kept', $restored->shippingZip);
        $this->assertSame('Content of post 2 in 1', $restored->content);
        $this->assertSame('Public tag', $restored->discussion->tags[0]->name);
        $this->assertSame('normal', $restored->user->username);
        foreach ($private as $attribute) {
            $this->assertArrayNotHasKey($attribute, $restored->getAttributes());
        }
    }

    protected function restored(mixed $value): mixed
    {
        return unserialize(serialize(new EventSnapshot((object) ['value' => $value])))->restore()->value;
    }

    #[Test]
    public function records_deleted_along_with_another_are_kept(): void
    {
        $this->app();
        $tag = Tag::query()->findOrFail(self::OTHER_TAG);
        $tag->setRelation('parts', new Collection([Webhook::query()->findOrFail(1)]));
        Webhook::query()->delete();
        $tag->delete();

        $this->assertStringNotContainsString('webhooks.test', serialize(new EventSnapshot($tag)));

        $restored = $this->restored($tag);

        $this->assertSame('Other tag', $restored->name);
        $this->assertSame('recording', $restored->parts[0]->service);
    }

    #[Test]
    public function records_without_a_single_key_are_kept(): void
    {
        $this->app();
        $state = Discussion::query()->findOrFail(1)->stateFor(User::query()->findOrFail(2));
        $state->read(2)->save();

        $restored = $this->restored(new UserRead($state))->state;

        $this->assertTrue($restored->exists);
        $this->assertSame([1, 2, 2], [$restored->discussion_id, $restored->user_id, $restored->last_read_post_number]);
    }

    #[Test]
    public function records_deleted_before_the_job_runs_are_kept(): void
    {
        $this->app();
        $snapshot = serialize(new EventSnapshot((object) ['tag' => Tag::query()->findOrFail(self::OTHER_TAG), 'user' => User::query()->findOrFail(2)]));
        Tag::query()->whereKey(self::OTHER_TAG)->delete();
        User::query()->whereKey(2)->delete();

        $event = unserialize($snapshot)->restore();

        $this->assertSame('Other tag', $event->tag->name);
        $this->assertSame('normal', $event->user->display_name);
    }

    #[Test]
    public function records_with_several_keys_are_kept(): void
    {
        $this->app();
        $model = new class() extends Model {
            public $incrementing = false;
            protected $primaryKey = null;
        };
        $post = Post::query()->findOrFail(12);
        $post->setRelation('pivot', $model->setRawAttributes(['a' => 1]));
        $post->exists = false;

        $restored = (new EventSnapshot((object) ['post' => $post]))->restore()->post;

        $this->assertSame(1, $restored->pivot->a);
    }

    #[Test]
    public function guests_and_deleted_users_can_be_used_as_usual(): void
    {
        $this->app();
        $user = User::query()->findOrFail(2);
        $user->delete();

        [$guest, $deleted] = $this->restored([new Guest(), $user]);

        $this->assertInstanceOf(Guest::class, $guest);
        $this->assertTrue($guest->isGuest());
        $this->assertFalse($deleted->isAdmin());
        $this->assertCount(0, $deleted->posts);
    }

    #[Test]
    public function many_records_are_loaded_together(): void
    {
        $this->app();
        $posts = Post::query()->whereIn('id', [11, 12, 21, 22, 62])->orderByDesc('id')->get();

        $this->database()->flushQueryLog();
        $this->database()->enableQueryLog();
        $restored = $this->restored($posts);

        $this->assertSame([62, 22, 21, 12, 11], $restored->modelKeys());
        $this->assertSame('Public topic', $restored[4]->discussion->title);
        // The discussions when capturing, then both when restoring.
        $this->assertCount(3, $this->database()->getQueryLog());
    }

    #[Test]
    public function what_cannot_be_queued_is_refused(): void
    {
        $this->app();
        $token = EmailToken::generate('normal@machine.local', 2);

        foreach ([$token, fn () => $token, new \ArrayObject([$token])] as $value) {
            try {
                new EventSnapshot((object) ['value' => $value]);
                $refused = false;
            } catch (\InvalidArgumentException) {
                $refused = true;
            }

            $this->assertTrue($refused, $value::class);
        }
    }

    #[Test]
    public function an_event_that_cannot_be_queued_does_not_reach_the_request(): void
    {
        $event = $this->event()->withDetail('callback', fn () => null);
        $this->captureLog();

        $this->dispatch($event);

        $this->assertStringContainsString(ThingHappened::class, $this->logged());
        $this->assertCount(0, $this->requests);
    }
}
