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
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event as DiscussionEvent;
use Flarum\Group\Event as GroupEvent;
use Flarum\Group\Group;
use Flarum\Lock\Event\DiscussionWasLocked;
use Flarum\Lock\Event\DiscussionWasUnlocked;
use Flarum\Post\CommentPost;
use Flarum\Post\Event as PostEvent;
use Flarum\Post\Post;
use Flarum\Sticky\Event\DiscussionWasStickied;
use Flarum\Sticky\Event\DiscussionWasUnstickied;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\User\Event as UserEvent;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Webhooks\Jobs\HandleEvent;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class EventDeliveryTest extends WebhooksTestCase
{
    public static function actions(): array
    {
        $discussion = ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]];
        $tags = ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]];

        return [
            'discussion started'    => [DiscussionEvent\Started::class, 201, 'Started discussion `New topic`', ['POST', '/discussions', 'discussions', ['title' => 'New topic', 'content' => 'Hello'], $tags]],
            'discussion renamed'    => [DiscussionEvent\Renamed::class, 200, 'Renamed discussion `Public topic`', ['PATCH', '/discussions/1', 'discussions', ['title' => 'Better topic']]],
            'discussion hidden'     => [DiscussionEvent\Hidden::class, 200, 'Hid discussion `Public topic`', ['PATCH', '/discussions/1', 'discussions', ['isHidden' => true]]],
            'discussion restored'   => [DiscussionEvent\Restored::class, 200, 'Restored discussion `Hidden topic`', ['PATCH', '/discussions/3', 'discussions', ['isHidden' => false]]],
            'discussion deleted'    => [DiscussionEvent\Deleted::class, 204, 'Deleted discussion `Public topic`', ['DELETE', '/discussions/1']],
            'discussion locked'     => [DiscussionWasLocked::class, 200, 'Locked discussion `Public topic`', ['PATCH', '/discussions/1', 'discussions', ['isLocked' => true]]],
            'discussion unlocked'   => [DiscussionWasUnlocked::class, 200, 'Unlocked discussion `Hidden topic`', ['PATCH', '/discussions/3', 'discussions', ['isLocked' => false]]],
            'discussion stickied'   => [DiscussionWasStickied::class, 200, 'Stickied discussion `Public topic`', ['PATCH', '/discussions/1', 'discussions', ['isSticky' => true]]],
            'discussion unstickied' => [DiscussionWasUnstickied::class, 200, 'Unstickied discussion `Hidden topic`', ['PATCH', '/discussions/3', 'discussions', ['isSticky' => false]]],
            'discussion tagged'     => [DiscussionWasTagged::class, 200, 'Changed the tags of `Restricted topic`', ['PATCH', '/discussions/2', 'discussions', [], $tags]],
            'post posted'           => [PostEvent\Posted::class, 201, 'New post in `Public topic`', ['POST', '/posts', 'posts', ['content' => 'Reply'], $discussion]],
            'post revised'          => [PostEvent\Revised::class, 200, 'Edited post in `Public topic`', ['PATCH', '/posts/12', 'posts', ['content' => 'Edited']]],
            'post hidden'           => [PostEvent\Hidden::class, 200, 'Hid post in `Public topic`', ['PATCH', '/posts/12', 'posts', ['isHidden' => true]]],
            'post restored'         => [PostEvent\Restored::class, 200, 'Restored post in `Public topic`', ['PATCH', '/posts/14', 'posts', ['isHidden' => false]]],
            'post deleted'          => [PostEvent\Deleted::class, 204, 'Deleted post in `Public topic`', ['DELETE', '/posts/12']],
            'event post deleted'    => [PostEvent\Deleted::class, 204, 'Deleted post in `Public topic`', ['DELETE', '/posts/13']],
            'post approved'         => [PostWasApproved::class, 200, 'Approved post in `Pending topic`', ['PATCH', '/posts/41', 'posts', ['isApproved' => true]]],
            'group created'         => [GroupEvent\Created::class, 201, 'Created `Testers` group', ['POST', '/groups', 'groups', ['nameSingular' => 'Tester', 'namePlural' => 'Testers']]],
            'group renamed'         => [GroupEvent\Renamed::class, 200, 'Renamed a group to `Closed`', ['PATCH', '/groups/10', 'groups', ['nameSingular' => 'Closed', 'namePlural' => 'Closeds']]],
            'group deleted'         => [GroupEvent\Deleted::class, 204, 'Deleted `Opens` group', ['DELETE', '/groups/10']],
            'user registered'       => [UserEvent\Registered::class, 201, 'New user registered', ['POST', '/users', 'users', ['username' => 'newcomer', 'email' => 'newcomer@machine.local', 'password' => 'too-obscure', 'isEmailConfirmed' => true]]],
            'user renamed'          => [UserEvent\Renamed::class, 200, 'Changed username of `normal`', ['PATCH', '/users/2', 'users', ['username' => 'renamed']]],
            'user deleted'          => [UserEvent\Deleted::class, 204, 'Deleted user `normal`', ['DELETE', '/users/2']],
        ];
    }

    #[Test]
    #[DataProvider('actions')]
    public function each_event_is_sent_to_an_admin_webhook(string $event, int $status, string $title, array $request): void
    {
        $this->webhook('admin', Group::ADMINISTRATOR_ID, ['events' => json_encode([$event])]);

        $this->assertSame($status, $this->api(...$request));
        $this->assertSame([$title], $this->titles('admin'));
        $this->assertNull($this->database()->table('webhooks')->value('error'));
    }

    #[Test]
    public function an_event_post_is_sent_without_content(): void
    {
        $this->webhook('admin', Group::ADMINISTRATOR_ID);

        $this->api('DELETE', '/posts/13');

        $this->assertNull($this->attachment('admin')['text']);
    }

    public static function services(): array
    {
        return array_map(fn (string $service) => [$service, self::SERVICES[$service]], array_combine(array_keys(self::SERVICES), array_keys(self::SERVICES)));
    }

    #[Test]
    #[DataProvider('services')]
    public function events_without_an_actor_are_sent(string $service, string $url): void
    {
        $this->webhook('any', Group::ADMINISTRATOR_ID, compact('service', 'url'));
        $this->app();

        $discussion = Discussion::query()->findOrFail(1);
        $post = CommentPost::query()->findOrFail(12);
        $group = Group::query()->findOrFail(10);
        $user = User::query()->findOrFail(2);

        $events = [
            new DiscussionEvent\Started($discussion),
            new DiscussionEvent\Renamed($discussion, 'Old'),
            new DiscussionEvent\Hidden($discussion),
            new DiscussionEvent\Restored($discussion),
            new DiscussionEvent\Deleted($discussion),
            new PostEvent\Posted($post),
            new PostEvent\Hidden($post),
            new PostEvent\Restored($post),
            new PostEvent\Deleted($post),
            new GroupEvent\Created($group),
            new GroupEvent\Renamed($group),
            new GroupEvent\Deleted($group),
            new UserEvent\Registered($user),
            new UserEvent\Renamed($user, 'old'),
            new UserEvent\Deleted($user),
        ];

        foreach ($events as $i => $event) {
            // Core's own listeners for some of these need an actor.
            (new HandleEvent($event::class, $event))->handle();

            $this->assertCount($i + 1, $this->requests, $event::class);
            $this->assertNull($this->database()->table('webhooks')->value('error'), $event::class);
        }
    }

    #[Test]
    #[DataProvider('services')]
    public function a_guest_is_not_named_as_the_author(string $service, string $url): void
    {
        $this->webhook('any', Group::ADMINISTRATOR_ID, compact('service', 'url'));
        $this->app();

        foreach ([null, new Guest()] as $actor) {
            $event = new DiscussionEvent\Started(Discussion::query()->findOrFail(1), $actor);
            (new HandleEvent($event::class, $event))->handle();
        }

        $this->assertNull($this->database()->table('webhooks')->value('error'));
        $this->assertCount(2, $this->requests);
        [$withoutActor, $byGuest] = array_map(
            fn (array $transaction) => array_diff_key(json_decode((string) $transaction['request']->getBody(), true), ['delivery' => 1]),
            $this->requests
        );
        $this->assertSame($withoutActor, $byGuest);
    }

    /**
     * @return array<string, array{int, array<string, mixed>, bool, string[]}> The discussion, a change to all its posts, whether to delete the opening post, and the messages
     */
    public static function replies(): array
    {
        return [
            'the opening post is still there'  => [1, [], false, ['New post in `Public topic`']],
            'the opening post was deleted'     => [6, [], false, ['New post in `Headless public topic`']],
            'imported, without numbers'        => [1, ['number' => null], false, ['New post in `Public topic`']],
            'imported, opening post deleted'   => [1, ['number' => null], true, ['Deleted post in `Public topic`', 'New post in `Public topic`']],
        ];
    }

    #[Test]
    #[DataProvider('replies')]
    public function every_reply_is_announced(int $discussion, array $attributes, bool $deleteFirst, array $titles): void
    {
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
        $this->webhook('guest', Group::GUEST_ID);
        $this->app();

        if ($attributes) {
            $this->database()->table('posts')->where('discussion_id', $discussion)->update($attributes);
        }
        if ($deleteFirst) {
            $this->assertSame(204, $this->api('DELETE', "/posts/{$discussion}1"));
        }

        $this->assertSame(201, $this->api('POST', '/posts', 'posts', ['content' => 'Reply'], ['discussion' => ['data' => ['type' => 'discussions', 'id' => (string) $discussion]]]));

        $this->assertSame($titles, $this->titles('admin'));
        $this->assertSame($titles, $this->titles('guest'));
    }

    public static function approvals(): array
    {
        return [
            'an opening post'                    => [11, 1, 11, 'Started discussion `Public topic`'],
            'a reply'                            => [12, 2, 11, 'New post in `Public topic`'],
            'a reply that became the first post' => [12, 2, 12, 'New post in `Public topic`'],
            'an imported opening post'           => [11, null, 11, 'Started discussion `Public topic`'],
            'the first numbered post, a reply'   => [12, 1, 11, 'New post in `Public topic`'],
            'the same, without the opening post' => [12, 1, null, 'New post in `Public topic`'],
        ];
    }

    #[Test]
    #[DataProvider('approvals')]
    public function guests_webhooks_get_approved_posts_as_what_they_are(int $id, ?int $number, ?int $firstPostId, string $title): void
    {
        $this->webhook('guest', Group::GUEST_ID);
        $this->app();
        $this->importPosts($id, $number, $firstPostId);

        $this->dispatch(new PostWasApproved(Post::query()->findOrFail($id), User::query()->findOrFail(1)));

        $this->assertSame([$title], $this->titles('guest'));
    }

    #[Test]
    public function approving_a_post_whose_author_was_deleted_is_sent(): void
    {
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
        $this->webhook('guest', Group::GUEST_ID);
        $this->app();

        $this->database()->table('posts')->where('id', 12)->update(['user_id' => null]);
        $this->database()->table('discussions')->where('id', 1)->update(['user_id' => null]);

        $this->dispatch(new PostWasApproved(Post::query()->findOrFail(12), User::query()->findOrFail(1)));
        $this->dispatch(new PostWasApproved(Post::query()->findOrFail(11), User::query()->findOrFail(1)));

        $this->assertSame(['Approved post in `Public topic`', 'Approved post in `Public topic`'], $this->titles('admin'));
        $this->assertSame(['New post in `Public topic`', 'Started discussion `Public topic`'], $this->titles('guest'));
        $this->assertArrayNotHasKey('author_name', $this->payloads('guest')[0]['attachments'][0]);
    }
}
