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
use Flarum\Discussion\Event\Deleted as DiscussionDeleted;
use Flarum\Discussion\Event\Renamed;
use Flarum\Extend;
use Flarum\Group\Event\Created;
use Flarum\Group\Event\Deleted as GroupDeleted;
use Flarum\Group\Group;
use Flarum\Group\Permission;
use Flarum\Post\CommentPost;
use Flarum\Post\Event\Deleted as PostDeleted;
use Flarum\Post\Post;
use Flarum\User\Event\Deleted as UserDeleted;
use Flarum\User\Guest;
use Flarum\User\User;
use FoF\Webhooks\Audience;
use FoF\Webhooks\Jobs\HandleEvent;
use FoF\Webhooks\Models\Webhook;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ServerRequestInterface;

class AudienceTest extends WebhooksTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->webhook('guest', Group::GUEST_ID);
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
    }

    protected function assertSent(array $guest, array $admin): void
    {
        $this->assertSame($guest, $this->titles('guest'), 'guest webhook');
        $this->assertSame($admin, $this->titles('admin'), 'admin webhook');
    }

    public static function discussions(): array
    {
        return [
            'public'                         => [1, 'Public topic', true],
            'restricted'                     => [2, 'Restricted topic', false],
            'hidden'                         => [3, 'Hidden topic', false],
            'pending approval'               => [4, 'Pending topic', false],
            'restricted without first post'  => [5, 'Headless restricted topic', false],
            'public without first post'      => [6, 'Headless public topic', true],
        ];
    }

    #[Test]
    #[DataProvider('discussions')]
    public function renamed_discussions(int $id, string $title, bool $guest): void
    {
        $this->api('PATCH', "/discussions/$id", 'discussions', ['title' => 'New title']);

        $sent = ["Renamed discussion `$title`"];
        $this->assertSent($guest ? $sent : [], $sent);
    }

    #[Test]
    public function a_renamed_discussion_has_its_old_title_if_the_forum_shows_it(): void
    {
        $this->app();
        $audience = $this->app()->getContainer()->make(Audience::class);
        $event = new Renamed(Discussion::query()->findOrFail(1), 'Old');
        $job = new HandleEvent(Renamed::class, $event, $audience->export($event, Webhook::query()->get()));

        unserialize(serialize($job))->handle();
        $this->database()->table('posts')->where('type', 'discussionRenamed')->update(['is_private' => 1]);
        unserialize(serialize($job))->handle();

        $this->assertSent(
            ['Renamed discussion `Old`', 'Renamed a discussion to `Public topic`'],
            ['Renamed discussion `Old`', 'Renamed discussion `Old`']
        );
        $this->assertSame(['New title: Public topic', null], array_map(fn (array $payload) => $payload['attachments'][0]['text'], $this->payloads('guest')));
    }

    #[Test]
    #[DataProvider('discussions')]
    public function deleted_discussions(int $id, string $title, bool $guest): void
    {
        $this->assertSame(204, $this->api('DELETE', "/discussions/$id"));

        $sent = ["Deleted discussion `$title`"];
        $this->assertSent($guest ? $sent : [], $sent);
    }

    #[Test]
    #[DataProvider('newContent')]
    public function new_discussions_and_replies(int $tag, int $discussion, bool $guest): void
    {
        $this->api('POST', '/discussions', 'discussions', ['title' => 'New topic', 'content' => 'Hello'], ['tags' => ['data' => [['type' => 'tags', 'id' => (string) $tag]]]]);
        $this->api('POST', '/posts', 'posts', ['content' => 'Reply'], ['discussion' => ['data' => ['type' => 'discussions', 'id' => (string) $discussion]]]);

        $sent = ['Started discussion `New topic`', 'New post in `'.($guest ? 'Public' : 'Restricted').' topic`'];
        $this->assertSent($guest ? $sent : [], $sent);
    }

    public static function newContent(): array
    {
        return [
            'public'     => [self::PUBLIC_TAG, 1, true],
            'restricted' => [self::RESTRICTED_TAG, 2, false],
        ];
    }

    #[Test]
    public function changes_between_the_event_and_its_job(): void
    {
        $this->app();
        $audience = $this->app()->getContainer()->make(Audience::class);

        $shown = new Created(Group::query()->findOrFail(11));
        $hidden = new Created(Group::query()->findOrFail(10));
        $jobs = array_map(fn (Created $event) => new HandleEvent(Created::class, $event, $audience->export($event, Webhook::query()->get())), [$shown, $hidden]);

        $this->database()->table('groups')->where('id', 11)->update(['is_hidden' => 0, 'name_plural' => 'Renamed']);
        $this->database()->table('groups')->where('id', 10)->update(['is_hidden' => 1]);

        foreach ($jobs as $job) {
            unserialize(serialize($job))->handle();
        }

        $this->assertSent([], ['Created `Secludeds` group', 'Created `Opens` group']);
    }

    #[Test]
    public function a_discussion_hidden_after_one_of_its_posts_was_deleted(): void
    {
        $this->app();
        $audience = $this->app()->getContainer()->make(Audience::class);

        $post = Post::query()->findOrFail(12);
        $post->delete();
        $event = new PostDeleted($post);
        $job = new HandleEvent(PostDeleted::class, $event, $audience->export($event, Webhook::query()->get()));

        $this->database()->table('discussions')->where('id', 1)->update(['hidden_at' => '2026-01-01 00:00:00']);
        unserialize(serialize($job))->handle();

        $this->assertSent([], ['Deleted post in `Public topic`']);
    }

    #[Test]
    public function deletions_when_another_listener_ends_the_model_event(): void
    {
        $this->app();
        CommentPost::deleting(fn () => 1);
        Discussion::deleting(fn () => 1);

        $this->api('DELETE', '/posts/12');
        $this->api('DELETE', '/discussions/1');

        $sent = ['Deleted post in `Public topic`', 'Deleted discussion `Public topic`'];
        $this->assertSent($sent, $sent);
    }

    #[Test]
    public function approved_discussions(): void
    {
        $this->api('PATCH', '/posts/41', 'posts', ['isApproved' => true]);

        $this->assertSent(['Started discussion `Pending topic`'], ['Approved post in `Pending topic`']);
        $this->assertSame('normal', $this->attachment('guest')['author_name']);
    }

    #[Test]
    public function jobs_queued_by_the_previous_version_for_a_subject_that_still_exists(): void
    {
        $this->app();

        (new HandleEvent(Created::class, new Created(Group::query()->findOrFail(10))))->handle();

        $this->assertSent([], ['Created `Opens` group']);
    }

    #[Test]
    #[DataProvider('forums')]
    public function authors(bool $guestsCanView): void
    {
        $this->app();

        if (!$guestsCanView) {
            $this->closeForumToGuests();
        }

        $this->api('POST', '/discussions', 'discussions', ['title' => 'New topic', 'content' => 'Hello'], ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]]);
        $this->api('DELETE', '/posts/12');
        $this->api('DELETE', '/groups/10');

        $authors = fn (string $name) => array_map(fn (array $payload) => $payload['attachments'][0]['author_name'] ?? null, $this->payloads($name));

        $this->assertSame($guestsCanView ? ['admin', null, null] : [null], $authors('guest'));
        $this->assertSame(['admin', 'admin', 'admin'], $authors('admin'));
    }

    protected function closeForumToGuests(): void
    {
        Permission::query()->where('permission', 'viewForum')->where('group_id', Group::GUEST_ID)->get()->each->delete();
    }

    public static function posts(): array
    {
        return [
            'public'                    => [12, 'Public topic', true],
            'event post'                => [13, 'Public topic', true],
            'hidden'                    => [14, 'Public topic', false],
            'in restricted discussion'  => [22, 'Restricted topic', false],
            'only post of a discussion' => [62, 'Headless public topic', true],
        ];
    }

    #[Test]
    #[DataProvider('posts')]
    public function deleted_posts(int $id, string $title, bool $guest): void
    {
        $this->assertSame(204, $this->api('DELETE', "/posts/$id"));

        // Newer versions of core also announce the discussion that goes with its last post.
        $titles = fn (string $name) => array_values(preg_grep('/^Deleted post/', $this->titles($name)));

        $sent = ["Deleted post in `$title`"];
        $this->assertSame($guest ? $sent : [], $titles('guest'));
        $this->assertSame($sent, $titles('admin'));
    }

    #[Test]
    public function deleted_post_content_is_only_sent_to_admin_webhooks(): void
    {
        $this->api('DELETE', '/posts/12');

        $this->assertNull($this->attachment('guest')['text']);
        $this->assertSame('Content of post 2 in 1', $this->attachment('admin')['text']);
    }

    #[Test]
    public function a_discussion_whose_first_post_now_belongs_to_a_public_one(): void
    {
        $this->app();
        $this->database()->table('posts')->where('id', 21)->update(['discussion_id' => 1, 'number' => 9]);

        $this->api('DELETE', '/discussions/2');

        $this->assertSent([], ['Deleted discussion `Restricted topic`']);
    }

    #[Test]
    public function deletions_outside_the_api(): void
    {
        $this->app();

        foreach ([1, 2] as $id) {
            $discussion = Discussion::query()->findOrFail($id);
            $discussion->delete();
            array_map($this->dispatch(...), $discussion->releaseEvents());
        }

        $this->assertSent(
            ['Deleted discussion `Public topic`'],
            ['Deleted discussion `Public topic`', 'Deleted discussion `Restricted topic`']
        );
    }

    #[Test]
    public function deletions_without_model_events(): void
    {
        $this->app();

        $discussion = Discussion::query()->findOrFail(1);
        $post = Post::query()->findOrFail(62);
        Discussion::query()->whereKey(1)->delete();
        Post::query()->whereKey(62)->delete();
        $discussion->exists = $post->exists = false;

        (new HandleEvent(DiscussionDeleted::class, new DiscussionDeleted($discussion)))->handle();
        (new HandleEvent(PostDeleted::class, new PostDeleted($post)))->handle();

        $this->assertSent([], ['Deleted discussion `Public topic`', 'Deleted post in `Headless public topic`']);
    }

    #[Test]
    public function jobs_queued_by_the_previous_version(): void
    {
        $this->app();

        $discussion = Discussion::query()->findOrFail(1);
        $discussion->delete();

        $job = (new \ReflectionClass(HandleEvent::class))->newInstanceWithoutConstructor();
        $job->__unserialize([
            'name'  => DiscussionDeleted::class,
            'event' => \Opis\Closure\serialize(new DiscussionDeleted($discussion)),
        ]);
        $job->handle();

        $this->assertSent([], ['Deleted discussion `Public topic`']);
    }

    public static function tagRestrictions(): array
    {
        return [
            'matching'      => [[self::PUBLIC_TAG], true],
            'one matching'  => [[self::OTHER_TAG, self::PUBLIC_TAG], true],
            'other'         => [[self::OTHER_TAG], false],
        ];
    }

    #[Test]
    #[DataProvider('tagRestrictions')]
    public function tag_restrictions(array $tags, bool $matches): void
    {
        $this->webhook('guest-tagged', Group::GUEST_ID, ['tag_id' => json_encode($tags)]);
        $this->webhook('admin-tagged', Group::ADMINISTRATOR_ID, ['tag_id' => json_encode($tags)]);

        $this->api('PATCH', '/discussions/1', 'discussions', ['title' => 'Better topic']);
        $this->api('DELETE', '/posts/12');
        $this->api('DELETE', '/posts/62');
        $this->api('DELETE', '/discussions/1');

        $sent = $matches ? [
            'Renamed discussion `Public topic`',
            'Deleted post in `Better topic`',
            'Deleted post in `Headless public topic`',
            'Deleted discussion `Better topic`',
        ] : [];

        // Newer versions of core also announce the discussion that goes with its last post.
        $titles = fn (string $name) => array_values(array_diff($this->titles($name), ['Deleted discussion `Headless public topic`']));

        $this->assertSame($sent, $titles('guest-tagged'));
        $this->assertSame($sent, $titles('admin-tagged'));
    }

    #[Test]
    public function tag_restrictions_on_a_restricted_tag(): void
    {
        $this->webhook('guest-tagged', Group::GUEST_ID, ['tag_id' => json_encode([self::RESTRICTED_TAG])]);
        $this->webhook('admin-tagged', Group::ADMINISTRATOR_ID, ['tag_id' => json_encode([self::RESTRICTED_TAG])]);

        $this->api('DELETE', '/discussions/2');

        $this->assertSame([], $this->titles('guest-tagged'));
        $this->assertSame(['Deleted discussion `Restricted topic`'], $this->titles('admin-tagged'));
    }

    #[Test]
    public function included_tags(): void
    {
        $attributes = ['include_tags' => 1, 'tag_id' => json_encode([self::PUBLIC_TAG, self::RESTRICTED_TAG])];
        $this->webhook('guest-tagged', Group::GUEST_ID, $attributes);
        $this->webhook('guest-restricted', Group::GUEST_ID, ['include_tags' => 1, 'tag_id' => json_encode([self::RESTRICTED_TAG])]);

        $this->api('PATCH', '/discussions/1', 'discussions', ['title' => 'Better topic']);

        $this->assertSame('Public tag', $this->attachment('guest-tagged')['fields'][0]['value']);
        $this->assertSame([], $this->payloads('guest-restricted'));
    }

    #[Test]
    public function included_tags_without_the_tags_extension(): void
    {
        // Only what this extension and core have tables for.
        $this->extensions = ['fof-webhooks'];
        $this->databaseContent = array_intersect_key($this->databaseContent, ['webhooks' => true, Group::class => true]);
        $this->webhook('guest-tagged', Group::GUEST_ID, ['include_tags' => 1, 'tag_id' => json_encode([self::PUBLIC_TAG, self::RESTRICTED_TAG])]);

        $this->api('PATCH', '/groups/10', 'groups', ['nameSingular' => 'A', 'namePlural' => 'As']);

        $this->assertNull($this->attachment('guest-tagged')['fields']);
    }

    #[Test]
    public function group_events(): void
    {
        foreach ([10 => 'Open', 11 => 'Secluded'] as $id => $name) {
            $this->api('PATCH', "/groups/$id", 'groups', ['nameSingular' => "New$name", 'namePlural' => "New{$name}s"]);
            $this->api('DELETE', "/groups/$id");
        }
        $this->api('POST', '/groups', 'groups', ['nameSingular' => 'A', 'namePlural' => 'As', 'isHidden' => true]);
        $this->api('POST', '/groups', 'groups', ['nameSingular' => 'B', 'namePlural' => 'Bs', 'isHidden' => false]);

        $this->assertSent(
            ['Renamed a group to `NewOpen`', 'Deleted `NewOpens` group', 'Created `Bs` group'],
            [
                'Renamed a group to `NewOpen`', 'Deleted `NewOpens` group',
                'Renamed a group to `NewSecluded`', 'Deleted `NewSecludeds` group',
                'Created `As` group', 'Created `Bs` group',
            ]
        );
    }

    public static function forums(): array
    {
        return ['public forum' => [true], 'private forum' => [false]];
    }

    #[Test]
    #[DataProvider('forums')]
    public function user_events(bool $guestsCanView): void
    {
        $this->app();

        if (!$guestsCanView) {
            $this->closeForumToGuests();
        }

        $this->api('POST', '/users', 'users', ['username' => 'newcomer', 'email' => 'newcomer@machine.local', 'password' => 'too-obscure', 'isEmailConfirmed' => true]);
        $this->api('PATCH', '/users/2', 'users', ['username' => 'renamed']);
        $this->api('DELETE', '/users/2');

        $this->assertSent(
            $guestsCanView ? ['New user registered', 'Renamed a user to `renamed`', 'Deleted user `renamed`'] : [],
            ['New user registered', 'Changed username of `normal`', 'Deleted user `renamed`']
        );
    }

    #[Test]
    public function post_content_is_rendered_for_the_audience(): void
    {
        $this->webhook('guest-plain', Group::GUEST_ID, ['use_plain_text' => 1]);
        $this->webhook('admin-plain', Group::ADMINISTRATOR_ID, ['use_plain_text' => 1]);

        $for = fn (string $xml, ?User $viewer) => str_replace('Content', match (true) {
            $viewer instanceof Guest => 'Guest',
            $viewer?->isAdmin()      => 'Admin',
            default                  => 'Nobody',
        }, $xml);
        $this->extend(
            (new Extend\Formatter())
                ->unparse(fn ($context, string $xml, ?User $viewer = null) => $for($xml, $viewer))
                ->render(fn ($renderer, $context, string $xml, ?ServerRequestInterface $request = null) => $for($xml, $request?->getAttribute('actorReference')?->getActor()))
        );

        $this->app();
        $this->dispatch(new \Flarum\Post\Event\Restored(CommentPost::query()->findOrFail(12)));

        $text = fn (string $name) => trim($this->attachment($name)['text']);

        $this->assertSame('Guest of post 2 in 1', $text('guest'));
        $this->assertSame('Guest of post 2 in 1', $text('guest-plain'));
        $this->assertSame('Admin of post 2 in 1', $text('admin'));
        $this->assertSame('Admin of post 2 in 1', $text('admin-plain'));
    }

    /**
     * @return array<string, array{?string, string[]}> The method that changes something before the jobs run, and what guests' webhooks are still told
     */
    public static function changedAccess(): array
    {
        $user = 'Deleted user `normal`';
        $group = 'Deleted `Opens` group';
        $untagged = 'Deleted discussion `Restricted topic`';
        $tagged = ['Deleted post in `Public topic`', 'Deleted post in `Headless public topic`', 'Deleted discussion `Headless public topic`'];

        return [
            'nothing'                       => [null, [$user, $group, ...$tagged, $untagged]],
            'the tag is deleted'            => ['deletePublicTag', [$user, $group, ...$tagged, $untagged]],
            'the tag is restricted'         => ['restrictPublicTag', [$user, $group, $untagged]],
            // Being able to see one tag lets guests in, but not see what has none.
            'only a restricted tag is open' => ['openOnlyRestrictedTag', [$user, $group]],
            // As in core, seeing groups doesn't take access to the forum.
            'the forum is closed'           => ['closeForumToGuests', [$group]],
        ];
    }

    #[Test]
    #[DataProvider('changedAccess')]
    public function access_is_checked_again_before_a_deletion_is_announced(?string $change, array $guest): void
    {
        $this->app();
        $audience = $this->app()->getContainer()->make(Audience::class);
        $this->database()->table('discussion_tag')->where('discussion_id', 2)->delete();
        $jobs = [];

        foreach ([
            [UserDeleted::class, User::query()->findOrFail(2)],
            [GroupDeleted::class, Group::query()->findOrFail(10)],
            [PostDeleted::class, Post::query()->findOrFail(12)],
            [PostDeleted::class, Post::query()->findOrFail(62)],
            [DiscussionDeleted::class, Discussion::query()->findOrFail(6)],
            [DiscussionDeleted::class, Discussion::query()->findOrFail(2)],
        ] as [$class, $subject]) {
            $subject->delete();
            $event = new $class($subject);
            $webhooks = Webhook::query()->get();
            $answers = $audience->export($event, $webhooks);

            foreach ($webhooks as $webhook) {
                $jobs[] = serialize(new HandleEvent($class, $event, $answers, $webhook->id));
            }
        }

        if ($change) {
            $this->$change();
        }

        foreach ($jobs as $job) {
            unserialize($job)->handle();
        }

        $this->assertSent($guest, self::changedAccess()['nothing'][1]);
    }

    protected function deletePublicTag(): void
    {
        $this->database()->table('tags')->where('id', self::PUBLIC_TAG)->delete();
    }

    protected function restrictPublicTag(): void
    {
        $this->database()->table('tags')->where('id', self::PUBLIC_TAG)->update(['is_restricted' => true]);
    }

    protected function openOnlyRestrictedTag(): void
    {
        $this->closeForumToGuests();
        $this->database()->table('group_permission')->insert(['group_id' => Group::GUEST_ID, 'permission' => 'tag'.self::RESTRICTED_TAG.'.viewForum']);
    }
}
