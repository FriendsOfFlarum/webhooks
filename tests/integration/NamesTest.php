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

use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event\Renamed as DiscussionRenamed;
use Flarum\Group\Event\Created;
use Flarum\Group\Group;
use Flarum\Post\Event\Posted;
use Flarum\Post\Post;
use Flarum\User\Event as UserEvent;
use Flarum\User\User;
use FoF\Webhooks\Models\Webhook;
use Illuminate\Queue\WorkerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

class NamesTest extends DeliveryTestCase
{
    protected function everyService(array $attributes = []): void
    {
        foreach (self::SERVICES as $service => $url) {
            $this->webhook('', Group::GUEST_ID, compact('service') + ['url' => $service === 'json' ? "$url-for-guests" : $url, 'extra_text' => 'for-guests'] + $attributes);
            $this->webhook('', Group::ADMINISTRATOR_ID, compact('service', 'url') + $attributes);
        }
    }

    protected function isForGuests(int $request): bool
    {
        ['request' => $request] = $this->requests[$request];

        return str_contains($request->getUri().$request->getBody(), 'for-guests');
    }

    protected function bodies(): array
    {
        return array_map(fn (array $transaction) => stripslashes((string) $transaction['request']->getBody()), $this->requests);
    }

    protected function useQueue(bool $worker): void
    {
        if ($worker) {
            $this->useDatabaseQueue();
        }
    }

    /** Runs the jobs of other extensions too, and what they queue. */
    protected function workAll(): void
    {
        for ($i = 0; $i < 60 && $this->database()->table('queue_jobs')->exists(); $i++) {
            $this->app()->getContainer()->make('queue.worker')->runNextJob('flarum', 'default', new WorkerOptions());
        }
    }

    #[Test]
    public function members_have_their_current_name(): void
    {
        $this->useDatabaseQueue();
        $this->everyService();
        $this->app();
        $this->dispatch(new Posted(Post::query()->findOrFail(12), User::query()->findOrFail(2)));
        $this->database()->table('users')->where('id', 2)->update(['username' => 'somebody']);

        $this->work();

        $this->assertCount(8, $this->bodies());
        foreach ($this->bodies() as $body) {
            $this->assertStringNotContainsString('normal', $body);
            $this->assertStringContainsString('somebody', $body);
            $this->assertStringContainsString('http://localhost/u/somebody', $body);
        }
    }

    #[Test]
    public function an_old_username_is_only_part_of_what_admins_get_about_the_change(): void
    {
        $this->useDatabaseQueue();
        $this->webhook('guest', Group::GUEST_ID);
        $this->webhook('admin', Group::ADMINISTRATOR_ID);

        $this->api('PATCH', '/users/2', 'users', ['username' => 'second']);
        $this->database()->table('users')->where('id', 2)->update(['username' => 'third']);
        $this->work();

        $this->assertSame(['Renamed a user to `third`'], $this->titles('guest'));
        $this->assertSame('Changed username of `normal`', $this->attachment('admin')['title']);
        $this->assertSame('New username: third', $this->attachment('admin')['text']);
    }

    #[Test]
    public function guests_get_current_titles_and_group_names(): void
    {
        $this->useDatabaseQueue();
        $this->webhook('guest', Group::GUEST_ID);
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
        $this->app();
        $this->dispatch(new Posted(Post::query()->findOrFail(12)));
        $this->dispatch(new Created(Group::query()->findOrFail(10)));
        $this->database()->table('discussions')->where('id', 1)->update(['title' => 'Later topic']);
        $this->database()->table('groups')->where('id', 10)->update(['name_plural' => 'Laters']);

        $this->work();

        $this->assertSame(['New post in `Later topic`', 'Created `Laters` group'], $this->titles('guest'));
        $this->assertSame(['New post in `Public topic`', 'Created `Opens` group'], $this->titles('admin'));
    }

    #[Test]
    #[DataProvider('queues')]
    public function who_renamed_a_discussion_goes_with_the_old_title(bool $worker): void
    {
        $this->useQueue($worker);
        $this->everyService();
        $this->app();
        $this->database()->table('posts')->update(['created_at' => '2026-01-01 00:00:00']);
        $this->database()->table('posts')->where('id', 13)->update(['user_id' => 1, 'created_at' => '2026-01-02 00:00:00']);
        $admin = User::query()->findOrFail(1);
        $this->dispatch(new DiscussionRenamed(Discussion::query()->findOrFail(1), 'Old', $admin));
        // Merged into the post about the first one.
        $this->dispatch(new DiscussionRenamed(Discussion::query()->findOrFail(1), 'Unseen', $admin));

        if ($worker) {
            $this->work();
        }

        $bodies = $this->bodies();
        $this->assertCount(16, $bodies);

        foreach ($bodies as $i => $body) {
            $isGuest = $this->isForGuests($i);
            $isSeen = $i < 8;
            $this->assertSame(!$isGuest || $isSeen, str_contains($body, '/u/admin'), $body);
            $this->assertSame(!$isGuest && !$isSeen, str_contains($body, 'Unseen'), $body);
        }
    }

    #[Test]
    public function who_renamed_a_discussion_is_not_someone_else_who_did_from_the_same_title(): void
    {
        $this->useDatabaseQueue();
        $this->everyService();
        $this->app();
        $this->dispatch(new DiscussionRenamed(Discussion::query()->findOrFail(1), 'Old', User::query()->findOrFail(1)));
        // Leaves the one by another member.
        $this->database()->table('posts')->where('type', 'discussionRenamed')->where('user_id', 1)->delete();

        $this->work();

        $this->assertCount(8, $this->bodies());
        foreach ($this->bodies() as $i => $body) {
            $this->assertStringContainsString('Old', $body);
            $this->assertSame(!$this->isForGuests($i), str_contains($body, '/u/admin'), $body);
        }
    }

    protected function erase(string $mode, int $actor = 1): void
    {
        $response = $this->send($this->request('DELETE', '/api/users/2', ['authenticatedAs' => $actor, 'json' => ['gdprMode' => $mode]]));
        $this->assertSame(204, $response->getStatusCode(), (string) $response->getBody());
    }

    protected function withGdpr(): void
    {
        $this->extension('flarum-gdpr');
        $this->setting('flarum-gdpr.allow-deletion', '1');

        foreach ($this->databaseContent[User::class] as &$user) {
            $user = array_merge($user, $user['id'] === 2 ? ['username' => 'erasable'] : []);
        }
        // An erasure deletes what they wrote as well.
        foreach ([Discussion::class, Post::class] as $class) {
            foreach ($this->databaseContent[$class] as &$row) {
                $row['user_id'] = 1;
            }
        }
    }

    public static function erasures(): array
    {
        return ['sync' => [false, 1], 'worker' => [true, 1], 'sync, by themselves' => [false, 2], 'worker, by themselves' => [true, 2]];
    }

    #[Test]
    #[DataProvider('erasures')]
    public function a_deletion_does_not_name_someone_erased(bool $worker, int $actor): void
    {
        $this->withGdpr();
        $this->useQueue($worker);
        $this->everyService(['events' => json_encode([UserEvent\Deleted::class])]);
        $this->app();

        if ($actor === 2) {
            $this->database()->table('group_user')->insert(['user_id' => 2, 'group_id' => Group::ADMINISTRATOR_ID]);
        }

        $this->erase('deletion', $actor);

        if ($worker) {
            // Up to the erasure, which queues the deliveries.
            for ($i = 0; $i < 20 && !$this->jobs(); $i++) {
                $this->app()->getContainer()->make('queue.worker')->runNextJob('flarum', 'default', new WorkerOptions());
            }
            $this->assertCount(8, $this->jobs());
            foreach ($this->jobs() as $job) {
                $this->assertStringNotContainsString('erasable', $job->payload);
            }
            $this->workAll();
        }

        $this->assertNull(User::query()->find(2));
        $bodies = $this->bodies();
        $this->assertCount(8, $bodies);
        $this->assertNull(Webhook::query()->whereNotNull('error')->value('error'));

        foreach ($bodies as $i => $body) {
            $this->assertStringNotContainsString('erasable', $body);
            $this->assertSame(!$this->isForGuests($i) && $actor === 1, str_contains($body, '/u/admin'), $body);
            $payload = json_decode((string) $this->requests[$i]['request']->getBody(), true);

            if (isset($payload['event'])) {
                $this->assertSame('user.deleted', $payload['event']);
                $this->assertSame(['id' => 2, 'username' => null, 'display_name' => null, 'url' => null], $payload['user']);
            } else {
                $this->assertStringContainsString('"Deleted a user"', $body);
            }
        }
    }

    #[Test]
    public function an_ordinary_deletion_has_the_name_with_gdpr_too(): void
    {
        $this->withGdpr();
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
        $this->app();

        $user = User::query()->findOrFail(2);
        $user->delete();
        array_map($this->dispatch(...), $user->releaseEvents());

        $this->assertSame(['Deleted user `erasable`'], $this->titles('admin'));
    }

    #[Test]
    #[TestWith([true])]
    #[TestWith([false])]
    public function a_deletion_queued_by_an_earlier_version_has_no_name_with_gdpr(bool $withGdpr): void
    {
        $this->useDatabaseQueue();
        if ($withGdpr) {
            $this->withGdpr();
        }
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
        $this->app();
        $user = User::query()->findOrFail(2);
        $name = $user->username;
        $user->delete();

        $this->queueAs20(new UserEvent\Deleted($user));
        // The first one queues a job for each webhook.
        $this->work();
        $this->work();

        $this->assertSame([$withGdpr ? 'Deleted a user' : "Deleted user `$name`"], $this->titles('admin'));
    }

    public static function modes(): array
    {
        return ['deletion' => ['deletion'], 'anonymization' => ['anonymization']];
    }

    #[Test]
    #[DataProvider('modes')]
    public function deliveries_queued_before_an_erasure_do_not_name_them(string $mode): void
    {
        $this->withGdpr();
        $this->useDatabaseQueue();
        $this->everyService(['events' => json_encode([Posted::class, UserEvent\Registered::class, UserEvent\Renamed::class])]);
        $this->app();

        $user = User::query()->findOrFail(2);
        $this->dispatch(new Posted(Post::query()->findOrFail(12), $user));
        $this->dispatch(new UserEvent\Registered($user));
        $this->dispatch(new UserEvent\Renamed($user, 'erasable-before'));
        $queued = $this->database()->table('queue_jobs')->get()->map(fn ($job) => (array) $job)->all();
        $this->assertCount(24, $this->jobs());
        $this->database()->table('queue_jobs')->delete();

        $this->erase($mode);
        $this->workAll();
        $this->assertSame([], $this->requests);

        $this->database()->table('queue_jobs')->insert($queued);
        $this->work();

        $this->assertSame([], $this->failed);
        $this->assertNull(Webhook::query()->whereNotNull('error')->value('error'));
        // Nothing about the renaming, or to guests about an account that is gone.
        $this->assertCount($mode === 'anonymization' ? 16 : 12, $this->bodies());
        foreach ($this->bodies() as $body) {
            $this->assertStringNotContainsString('erasable', $body);
            $this->assertStringNotContainsString('/u/"', $body);
            $this->assertSame($mode === 'anonymization', str_contains($body, 'Anonymous'), $body);
        }
    }
}
