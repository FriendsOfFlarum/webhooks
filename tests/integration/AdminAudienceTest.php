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
use Flarum\Discussion\Event as DiscussionEvent;
use Flarum\Extend;
use Flarum\Extension\ExtensionManager;
use Flarum\Group\Event\Renamed as GroupRenamed;
use Flarum\Group\Group;
use Flarum\Post\Event as PostEvent;
use Flarum\Post\Post;
use Flarum\Tags\Tag;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Webhooks\Audience;
use FoF\Webhooks\Jobs\HandleEvent;
use FoF\Webhooks\Models\Webhook;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

class AdminAudienceTest extends DeliveryTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->webhook('guest', Group::GUEST_ID);
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
    }

    protected function setPrivate(int $discussion = 1, array $attributes = []): void
    {
        $this->app();
        $this->database()->table('discussions')->where('id', $discussion)->update(['is_private' => 1] + $attributes);
    }

    protected function renamed(int $id = 1): DiscussionEvent\Renamed
    {
        return new DiscussionEvent\Renamed(Discussion::query()->findOrFail($id), 'Old', User::query()->findOrFail(1));
    }

    protected function deleteWithEvents(Discussion|Post $model): void
    {
        $model->delete();
        array_map($this->dispatch(...), $model->releaseEvents());
    }

    public static function grants(): array
    {
        $cases = [];

        foreach (self::queues() as $queue => [$worker]) {
            foreach ([true, false] as $granted) {
                $cases[$queue.($granted ? ', granted to admins' : ', not granted')] = [$worker, $granted];
            }
        }

        return $cases;
    }

    #[Test]
    #[DataProvider('grants')]
    public function private_discussions_are_for_the_admins_who_can_see_them(bool $worker, bool $granted): void
    {
        if ($worker) {
            $this->useDatabaseQueue();
        }

        // As an extension lets the members of a private discussion, or some groups, see it.
        $this->extend((new Extend\ModelVisibility(Discussion::class))->scope(function (User $actor, $query) use ($granted): void {
            $query->orWhere('discussions.user_id', $actor->id);

            if ($granted && $actor->groups->contains(Group::ADMINISTRATOR_ID)) {
                $query->orWhere('discussions.id', 1);
            }
        }, 'viewPrivate'));
        $this->extend((new Extend\ModelPrivate(Discussion::class))->checker(fn (Discussion $discussion) => $discussion->id === 1));
        // One without an author isn't that of an admin without an ID.
        $this->setPrivate(1, ['user_id' => null]);

        $this->dispatch(new DiscussionEvent\Started(Discussion::query()->findOrFail(1)));
        $this->dispatch($this->renamed());
        $this->dispatch(new PostEvent\Posted(Post::query()->findOrFail(12)));
        $this->deleteWithEvents(Post::query()->findOrFail(12));
        $this->deleteWithEvents(Discussion::query()->findOrFail(1));

        if ($worker) {
            $this->assertCount($granted ? 5 : 0, $this->jobs());
            $this->work();
        }

        $this->assertSame([], $this->titles('guest'));
        $this->assertSame($granted ? [
            'Started discussion `Public topic`',
            'Renamed discussion `Old`',
            'New post in `Public topic`',
            'Deleted post in `Public topic`',
            'Deleted discussion `Public topic`',
        ] : [], $this->titles('admin'));
    }

    #[Test]
    public function private_posts(): void
    {
        $this->app();
        $this->database()->table('posts')->whereIn('id', [12, 21])->update(['is_private' => 1]);

        $this->dispatch(new PostEvent\Posted(Post::query()->findOrFail(12)));
        $this->dispatch(new DiscussionEvent\Started(Discussion::query()->findOrFail(2)));
        $this->deleteWithEvents(Post::query()->findOrFail(12));

        $this->assertSame([], $this->requests);
    }

    #[Test]
    public function a_discussion_made_private_before_the_job_runs(): void
    {
        $this->useDatabaseQueue();
        $this->app();

        $this->dispatch($this->renamed());
        $this->deleteWithEvents(Post::query()->findOrFail(12));
        $this->setPrivate();
        $this->work();

        $this->assertSame([], $this->requests);
        $this->assertSame([], $this->failed);
    }

    #[Test]
    public function posts_of_a_type_that_is_no_longer_registered(): void
    {
        $this->useDatabaseQueue();
        $this->app();

        $this->dispatch(new PostEvent\Posted(Post::query()->findOrFail(12)));
        // As when the extension that adds the type is disabled.
        $this->database()->table('posts')->where('id', 12)->update(['type' => 'unknown']);
        $this->work();

        $this->assertSame([], $this->requests);
        $this->assertSame([], $this->failed);
    }

    #[Test]
    public function authors_whom_admins_cannot_see(): void
    {
        $this->extend((new Extend\ModelVisibility(User::class))->scope(fn (User $actor, $query) => $query->where('users.id', '!=', 2)));
        $this->app();

        foreach ([User::query()->findOrFail(1), User::query()->findOrFail(2), new Guest()] as $actor) {
            $this->dispatch(new PostEvent\Posted(Post::query()->findOrFail(12), $actor));
        }

        $authors = array_map(fn (array $payload) => $payload['attachments'][0]['author_name'] ?? null, $this->payloads('admin'));
        $this->assertCount(3, $authors);
        $this->assertSame(['admin', null], array_slice($authors, 0, 2));
        $this->assertCount(3, $this->payloads('guest'));
    }

    #[Test]
    public function a_visibility_scope_that_fails_does_not_stop_a_deletion(): void
    {
        $this->useDatabaseQueue();
        $this->extend((new Extend\ModelVisibility(Post::class))->scope(function (User $actor): void {
            if (!$actor->isGuest() && !$actor->joined_at) {
                throw new RuntimeException('No join date');
            }
        }));
        $this->app();

        $this->deleteWithEvents(Post::query()->findOrFail(12));
        // Guests' webhooks don't need what fails.
        $this->database()->table('webhooks')->where('id', 2)->delete();
        $this->deleteWithEvents(Post::query()->findOrFail(62));

        $this->assertFalse($this->database()->table('posts')->where('id', 12)->exists());
        $this->work();
        $this->assertContains('Deleted post in `Headless public topic`', $this->titles('guest'));
    }

    #[Test]
    public function a_failed_lookup_of_the_webhooks_does_not_stop_a_deletion(): void
    {
        $this->app();
        $this->captureLog();
        Webhook::retrieved(fn () => throw new RuntimeException('Unreadable webhook'));

        try {
            $this->deleteWithEvents(Post::query()->findOrFail(12));
        } finally {
            Webhook::flushEventListeners();
        }

        $this->assertFalse($this->database()->table('posts')->where('id', 12)->exists());
        $this->assertStringContainsString('Unreadable webhook', $this->logged());
        $this->assertSame([], $this->requests);
    }

    #[Test]
    public function what_awaits_approval_is_for_admins(): void
    {
        $this->useDatabaseQueue();
        $this->app();
        $tags = ['tags' => ['data' => [['type' => 'tags', 'id' => (string) self::PUBLIC_TAG]]]];

        // By a member whose content needs approval, and who last posted a while ago.
        $this->database()->table('posts')->update(['created_at' => '2026-01-01 00:00:00']);
        $this->database()->table('group_permission')->whereIn('permission', ['discussion.startWithoutApproval', 'discussion.replyWithoutApproval'])->delete();
        $response = $this->send($this->request('POST', '/api/discussions', ['authenticatedAs' => 2, 'json' => ['data' => [
            'type' => 'discussions', 'attributes' => ['title' => 'New pending topic', 'content' => 'Hello'], 'relationships' => $tags,
        ]]]));
        $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
        $this->deleteWithEvents(Post::query()->findOrFail(41));
        $this->work();

        $this->assertSame([], $this->titles('guest'));
        $this->assertContains('Started discussion `New pending topic`', $this->titles('admin'));
        $this->assertContains('Deleted post in `Pending topic`', $this->titles('admin'));
    }

    /**
     * What earlier versions queued says nothing of what admins could see.
     */
    public static function earlierAnswers(): array
    {
        return ['none' => [null], 'without admins' => [['guests' => false, 'tags' => [self::PUBLIC_TAG]]]];
    }

    #[Test]
    #[DataProvider('earlierAnswers')]
    public function jobs_queued_by_earlier_versions(?array $answers): void
    {
        $this->app();
        $handle = fn (object $event) => unserialize(serialize(new HandleEvent($event::class, $event, $answers, 2)))->handle();

        $handle($this->renamed());
        $this->assertSame(['Renamed discussion `Old`'], $this->titles('admin'));

        $public = Discussion::query()->findOrFail(6);
        $public->delete();
        $handle(new DiscussionEvent\Deleted($public));
        $this->assertSame(['Renamed discussion `Old`', 'Deleted discussion `Headless public topic`'], $this->titles('admin'));

        $this->setPrivate();
        $handle($this->renamed());
        $post = Post::query()->with('discussion')->findOrFail(12);
        $post->delete();
        $handle(new PostEvent\Deleted($post));
        $private = Discussion::query()->findOrFail(1);
        $private->delete();
        $handle(new DiscussionEvent\Deleted($private));
        $this->assertCount(2, $this->payloads('admin'));
        $this->assertSame([], $this->payloads('guest'));
    }

    #[Test]
    public function the_first_post_is_only_named_to_admins_who_can_see_it(): void
    {
        $this->app();
        $audience = $this->app()->getContainer()->make(Audience::class);
        $webhook = Webhook::query()->findOrFail(2);
        $discussion = Discussion::query()->findOrFail(1);

        $this->assertSame(11, $audience->firstPostId($webhook, $discussion));
        $this->database()->table('posts')->where('id', 11)->update(['is_private' => 1]);
        $this->assertNull($audience->firstPostId($webhook, $discussion));
    }

    protected function restrictToTags(): void
    {
        foreach (['guest-tagged' => Group::GUEST_ID, 'admin-tagged' => Group::ADMINISTRATOR_ID] as $name => $group) {
            $this->webhook($name, $group, ['tag_id' => json_encode([self::PUBLIC_TAG])]);
        }
    }

    #[Test]
    public function webhooks_for_some_tags_wait_for_the_tags_extension(): void
    {
        $this->extensions = array_values(array_diff($this->extensions, ['flarum-tags']));
        $this->databaseContent = array_diff_key($this->databaseContent, [Tag::class => true, 'discussion_tag' => true]);
        $this->restrictToTags();
        $this->app();

        $this->dispatch($this->renamed());
        $this->dispatch(new PostEvent\Posted(Post::query()->findOrFail(12)));
        $this->deleteWithEvents(Post::query()->findOrFail(12));
        $this->deleteWithEvents(Discussion::query()->findOrFail(1));
        $this->dispatch(new GroupRenamed(Group::query()->findOrFail(10), 'Old', 'Olds'));

        foreach (['guest', 'admin'] as $name) {
            $this->assertCount(5, $this->payloads($name));
            $this->assertSame(['Renamed a group to `Open`'], $this->titles("$name-tagged"));
        }

        $this->requests = [];
        $this->assertSame(200, $this->api('PATCH', '/fof-webhooks/4', 'fof-webhooks', ['tagId' => []]));
        $this->dispatch($this->renamed(2));
        $this->assertSame(['Renamed discussion `Old`'], $this->titles('admin-tagged'));
        $this->assertSame([], $this->titles('guest-tagged'));
    }

    #[Test]
    public function the_tags_extension_is_disabled_before_the_job_runs(): void
    {
        $this->useDatabaseQueue();
        $this->restrictToTags();
        $this->app();

        $this->dispatch($this->renamed());
        $this->deleteWithEvents(Discussion::query()->findOrFail(6));
        $this->dispatch(new GroupRenamed(Group::query()->findOrFail(10), 'Old', 'Olds'));
        $this->assertCount(12, $this->jobs());

        $manager = $this->app()->getContainer()->make(ExtensionManager::class);
        (fn () => $this->enabledIds = array_values(array_diff($this->enabledIds, ['flarum-tags'])))->call($manager);
        $this->assertFalse($manager->isEnabled('flarum-tags'));
        $this->work();

        foreach (['guest', 'admin'] as $name) {
            $this->assertCount(3, $this->payloads($name));
            $this->assertSame(['Renamed a group to `Open`'], $this->titles("$name-tagged"));
        }
    }
}
