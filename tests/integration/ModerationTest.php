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

use ArrayObject;
use Carbon\Carbon;
use Flarum\Discussion\Discussion;
use Flarum\Extend;
use Flarum\Group\Group;
use Flarum\Lock\Event\DiscussionWasLocked;
use Flarum\Lock\Event\DiscussionWasUnlocked;
use Flarum\Post\Event\Posted;
use Flarum\Post\Post;
use Flarum\Sticky\Event\DiscussionWasStickied;
use Flarum\Sticky\Event\DiscussionWasUnstickied;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\Tags\Tag;
use Flarum\User\User;
use FoF\Webhooks\Listener\TriggerListener;
use Illuminate\Database\Eloquent\Builder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

class ModerationTest extends DeliveryTestCase
{
    protected const EVENT_POSTS = ['discussionLocked', 'discussionStickied', 'discussionTagged'];

    protected bool $worker = false;

    protected function both(array $attributes = []): void
    {
        $this->webhook('guest', Group::GUEST_ID, $attributes);
        $this->webhook('admin', Group::ADMINISTRATOR_ID, $attributes);
    }

    protected function bothTagged(array $attributes = []): void
    {
        $this->both(['events' => json_encode([DiscussionWasTagged::class])] + $attributes);
    }

    protected function useQueue(bool $worker): void
    {
        $this->worker = $worker;

        if ($worker) {
            $this->useDatabaseQueue();
        }
    }

    protected function patch(int $id, array $attributes = [], ?array $tags = null): void
    {
        $relationships = $tags === null ? [] : ['tags' => ['data' => array_map(fn (int $tag) => ['type' => 'tags', 'id' => (string) $tag], $tags)]];
        $response = $this->apiResponse('PATCH', "/discussions/$id", 'discussions', $attributes, $relationships);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    }

    /** Changes discussion 1, a minute after what was done before: the forum merges its post into the latest one. */
    protected function turn(array $change): void
    {
        Carbon::setTestNow(Carbon::now()->addMinute());
        array_is_list($change) ? $this->patch(1, [], $change) : $this->patch(1, $change);
    }

    protected function reply(): void
    {
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->assertSame(201, $this->api('POST', '/posts', 'posts', ['content' => 'Reply'], ['discussion' => ['data' => ['type' => 'discussions', 'id' => '1']]]));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    protected function setTags(int $id, array $tags): void
    {
        $this->app();
        $this->database()->table('discussion_tag')->where('discussion_id', $id)->delete();
        $this->database()->table('discussion_tag')->insert(array_map(fn (int $tag) => ['discussion_id' => $id, 'tag_id' => $tag], $tags));
    }

    protected function addTag(string $name): void
    {
        $this->prepareDatabase([Tag::class => [['id' => 4, 'name' => $name, 'slug' => strtolower($name), 'is_primary' => true, 'position' => 3]]]);
    }

    /** @return array<array{?string, ?string}> The text and the author of each message. */
    protected function messages(string $name): array
    {
        if ($this->worker) {
            $this->work();
        }

        $this->assertSame([], $this->failed);

        return array_map(
            fn (array $payload) => [$payload['attachments'][0]['text'], $payload['attachments'][0]['author_name'] ?? null],
            $this->payloads($name)
        );
    }

    public static function tagChanges(): array
    {
        $cases = [
            // The old tags, the new ones, and the text for guests, or null if they get nothing, and admins.
            'public to public'               => [[1], [3], "Added: Other tag\nRemoved: Public tag", "Added: Other tag\nRemoved: Public tag"],
            'one of several'                 => [[1, 3], [1], 'Removed: Other tag', 'Removed: Other tag'],
            'from none'                      => [[], [1, 3], 'Added: Public tag, Other tag', 'Added: Public tag, Other tag'],
            'to none'                        => [[1], [], 'Removed: Public tag', 'Removed: Public tag'],
            'public to restricted'           => [[1], [2], null, "Added: Restricted tag\nRemoved: Public tag"],
            'restricted to public'           => [[2], [1], null, "Added: Public tag\nRemoved: Restricted tag"],
            'public and restricted to other' => [[1, 2], [3], null, "Added: Other tag\nRemoved: Public tag, Restricted tag"],
            'only a restricted one removed'  => [[1, 2], [1], null, 'Removed: Restricted tag'],
            'only a restricted one added'    => [[1], [1, 2], null, 'Added: Restricted tag'],
        ];

        $all = [];

        foreach ($cases as $name => $case) {
            foreach (self::queues() as $queue => $worker) {
                $all["$name, $queue"] = [...$case, ...$worker];
            }
        }

        return $all;
    }

    #[Test]
    #[DataProvider('tagChanges')]
    public function changed_tags(array $old, array $new, ?string $guest, string $admin, bool $worker): void
    {
        $this->useQueue($worker);
        $this->both();
        $this->setTags(1, $old);

        $this->patch(1, [], $new);

        $this->assertSame([[$admin, 'admin']], $this->messages('admin'));
        $this->assertSame($guest === null ? [] : [[$guest, 'admin']], $this->messages('guest'));
    }

    #[Test]
    #[DataProvider('queues')]
    public function tags_an_extension_hides_are_not_hinted_at(bool $worker): void
    {
        $this->useQueue($worker);
        $hidden = new ArrayObject([self::OTHER_TAG]);
        $this->extend((new Extend\ModelVisibility(Tag::class))->scope(
            fn (User $actor, Builder $query) => $actor->isGuest() && $query->whereNotIn('tags.id', (array) $hidden)
        ));
        $this->addTag('Fourth');
        $this->bothTagged();

        // Guests can open the discussion in all of these.
        foreach ([[1, 3], [1], [3], [1, 3], [4]] as $tags) {
            $this->patch(1, [], $tags);
        }

        // That guests can see it since doesn't matter.
        if ($worker) {
            $hidden->exchangeArray([]);
        }

        $this->assertCount(5, $this->messages('admin'));
        $this->assertSame([], $this->messages('guest'));

        $this->patch(1, [], [1]);
        $this->assertSame("Added: Public tag\nRemoved: Fourth", $this->messages('guest')[0][0]);
    }

    #[Test]
    public function nothing_is_sent_when_nothing_changes(): void
    {
        $this->both();
        $this->setTags(1, [1, 3]);
        $this->app();
        $this->database()->table('discussions')->where('id', 1)->update(['is_locked' => 1, 'is_sticky' => 1]);

        $this->patch(1, ['isLocked' => true, 'isSticky' => true], [3, 1]);

        $this->assertSame([], $this->requests);
    }

    #[Test]
    public function several_changes_in_one_request_are_sent_once_each(): void
    {
        $this->both();

        $this->patch(1, ['isLocked' => true, 'isSticky' => true, 'title' => 'Better topic'], [3]);

        $titles = ['Changed the tags of `Better topic`', 'Locked discussion `Better topic`', 'Renamed discussion `Public topic`', 'Stickied discussion `Better topic`'];

        foreach (['guest', 'admin'] as $name) {
            $sent = $this->titles($name);
            sort($sent);
            $this->assertSame($titles, $sent);
            $this->assertSame(array_fill(0, 4, 'admin'), array_column($this->messages($name), 1));
        }
    }

    public static function restrictions(): array
    {
        return [
            'the old tag'  => [[1], false],
            'the new tag'  => [[3], true],
            'both'         => [[1, 3], true],
            'another tag'  => [[2], false],
            'a kept tag'   => [[4], true],
        ];
    }

    #[Test]
    #[DataProvider('restrictions')]
    public function a_restriction_is_about_the_new_tags(array $tags, bool $sent): void
    {
        $this->addTag('Kept');
        $this->both(['tag_id' => json_encode($tags)]);
        $this->setTags(1, [1, 4]);

        $this->patch(1, [], [3, 4]);

        $this->assertCount((int) $sent, $this->messages('guest'));
        $this->assertCount((int) $sent, $this->messages('admin'));
    }

    public static function changesBeforeDelivery(): array
    {
        $both = "Added: Other tag\nRemoved: Public tag";

        // The tag to change and how, or the new tags of the discussion, and the texts for guests and admins.
        return [
            'old tag renamed'       => [1, ['name' => 'Renamed'], "Added: Other tag\nRemoved: Renamed", "Added: Other tag\nRemoved: Renamed"],
            'old tag deleted'       => [1, null, 'Added: Other tag', 'Added: Other tag'],
            'new tag deleted'       => [3, null, 'Removed: Public tag', 'Removed: Public tag'],
            'old tag restricted'    => [1, ['is_restricted' => true], null, $both],
            'new tag restricted'    => [3, ['is_restricted' => true], null, $both],
            'moved to a hidden one' => [[2], null, null, $both],
            'moved to another'      => [[4], null, $both, $both],
            'moved back'            => [[1], null, $both, $both],
            'discussion deleted'    => [[], null, null, $both],
        ];
    }

    #[Test]
    #[DataProvider('changesBeforeDelivery')]
    public function changes_between_a_tag_change_and_its_job(int|array $tags, ?array $attributes, ?string $guest, string $admin): void
    {
        $this->useQueue(true);
        $this->addTag('Fourth');
        $this->bothTagged();
        $this->patch(1, [], [3]);
        $this->assertCount(2, $this->jobs());

        match (true) {
            $tags === []       => $this->database()->table('discussions')->where('id', 1)->delete(),
            is_array($tags)    => $this->setTags(1, $tags),
            (bool) $attributes => $this->database()->table('tags')->where('id', $tags)->update($attributes),
            default            => Tag::query()->findOrFail($tags)->delete(),
        };

        $this->assertSame([$admin], array_column($this->messages('admin'), 0));
        $this->assertSame($guest === null ? [] : [$guest], array_column($this->messages('guest'), 0));
    }

    #[Test]
    public function a_kept_tag_deleted_before_the_job_runs_was_not_removed(): void
    {
        $this->useQueue(true);
        $this->bothTagged();
        $this->setTags(1, [1, 2]);
        $this->patch(1, [], [1, 3]);

        Tag::query()->findOrFail(1)->delete();

        $this->assertSame(["Added: Other tag\nRemoved: Restricted tag"], array_column($this->messages('admin'), 0));
    }

    #[Test]
    public function a_new_tag_restricted_after_the_discussion_left_it(): void
    {
        $this->useQueue(true);
        $this->addTag('Fourth');
        $this->bothTagged();
        $this->patch(1, [], [3]);
        $this->setTags(1, [4]);
        $this->database()->table('tags')->where('id', self::OTHER_TAG)->update(['is_restricted' => true]);

        $this->assertCount(1, $this->messages('admin'));
        $this->assertSame([], $this->messages('guest'));
    }

    public static function untagged(): array
    {
        return [
            'from no tags' => [[], [1]],
            'to no tags'   => [[1], []],
        ];
    }

    #[Test]
    #[DataProvider('untagged')]
    public function guests_who_can_only_see_a_tag_get_nothing_about_having_none(array $old, array $new): void
    {
        $this->useQueue(true);
        $this->bothTagged();
        $this->setTags(1, $old);
        $this->patch(1, [], $new);
        $this->assertCount(2, $this->jobs());

        $this->setTags(1, [1]);
        $this->database()->table('tags')->where('id', 1)->update(['is_restricted' => true]);
        $this->database()->table('group_permission')->where('permission', 'viewForum')->delete();
        $this->database()->table('group_permission')->insert(['group_id' => Group::GUEST_ID, 'permission' => 'tag1.viewForum']);

        $this->assertCount(1, $this->messages('admin'));
        $this->assertSame([], $this->messages('guest'));
    }

    #[Test]
    #[DataProvider('switches')]
    public function guests_are_not_told_who_did_it_if_they_see_the_post_only_later(array $on, array $off): void
    {
        $this->useQueue(true);
        $hidden = new ArrayObject(self::EVENT_POSTS);
        $this->extend((new Extend\ModelVisibility(Post::class))->scope(
            fn (User $actor, Builder $query) => $actor->isGuest() && $query->whereNotIn('posts.type', (array) $hidden)
        ));
        $this->both();

        $this->turn($on);
        $hidden->exchangeArray([]);

        $this->assertSame(['admin'], array_column($this->messages('admin'), 1));
        $this->assertSame([null], array_column($this->messages('guest'), 1));
    }

    #[Test]
    public function an_old_tag_opened_to_guests_later_is_still_not_named(): void
    {
        $this->useQueue(true);
        $this->bothTagged();
        $this->patch(2, [], [1]);
        $this->app();
        $this->database()->table('tags')->where('id', self::RESTRICTED_TAG)->update(['is_restricted' => false]);

        $this->assertCount(1, $this->messages('admin'));
        $this->assertSame([], $this->messages('guest'));
    }

    #[Test]
    public function tags_that_change_twice_before_the_jobs_run(): void
    {
        $this->useQueue(true);
        $this->bothTagged(['service' => 'json']);
        $this->patch(1, [], [3]);
        $this->patch(1, [], [1, 3]);
        $this->work();

        foreach (['guest', 'admin'] as $name) {
            $this->assertSame(
                [[['public'], ['other']], [['other'], ['public', 'other']]],
                array_map(fn (array $payload) => [$payload['previous']['tags'], $payload['discussion']['tags']], $this->payloads($name))
            );
        }
    }

    public static function switches(): array
    {
        return [
            'lock'   => [['isLocked' => true], ['isLocked' => false]],
            'sticky' => [['isSticky' => true], ['isSticky' => false]],
            'tags'   => [[3], [1]],
        ];
    }

    #[Test]
    #[DataProvider('switches')]
    public function guests_are_told_who_did_it_if_the_forum_shows_it(array $on, array $off): void
    {
        $this->both();

        $this->turn($on);
        // The forum deletes the post about it.
        $this->turn($off);

        $this->assertSame(['admin', null], array_column($this->messages('guest'), 1));
        $this->assertSame(['admin', 'admin'], array_column($this->messages('admin'), 1));
        $this->assertSame(0, $this->database()->table('posts')->whereIn('type', self::EVENT_POSTS)->count());
    }

    #[Test]
    #[DataProvider('switches')]
    public function guests_are_not_told_who_did_it_once_the_post_is_gone(array $on, array $off): void
    {
        $this->useQueue(true);
        $this->app();
        // An earlier one by the same person doesn't count.
        $this->turn($on);
        $this->reply();
        $this->turn($off);
        $this->reply();
        $this->database()->table('queue_jobs')->delete();
        $this->webhook('guest', Group::GUEST_ID);
        $this->webhook('admin', Group::ADMINISTRATOR_ID);
        $this->populateDatabase();

        $this->turn($on);
        $last = $this->database()->table('posts')->whereIn('type', self::EVENT_POSTS)->max('id');
        $this->database()->table('posts')->where('id', $last)->update(['hidden_at' => '2026-01-01 00:00:00']);

        $this->assertSame([null], array_column($this->messages('guest'), 1));
        $this->assertSame(['admin'], array_column($this->messages('admin'), 1));
    }

    #[Test]
    #[DataProvider('switches')]
    public function guests_get_nothing_about_discussions_they_cannot_see(array $on, array $off): void
    {
        $this->both();
        $this->setTags(1, [2]);

        $this->turn(array_is_list($on) ? [2, 3] : $on);

        $this->assertCount(1, $this->messages('admin'));
        $this->assertSame([], $this->messages('guest'));
    }

    #[Test]
    #[DataProvider('switches')]
    public function every_service_gets_them(array $on, array $off): void
    {
        foreach (self::SERVICES as $service => $url) {
            $this->webhook($service, Group::GUEST_ID, compact('service', 'url'));
        }

        $this->turn($on);

        $this->assertCount(4, $this->requests);
        $this->assertSame(0, $this->database()->table('webhooks')->whereNotNull('error')->count());

        foreach ($this->requests as ['request' => $request]) {
            $body = (string) $request->getBody();
            $this->assertStringContainsString('Public topic', $body);
            $this->assertStringContainsString('admin', $body);

            if (array_is_list($on)) {
                $this->assertStringContainsStringIgnoringCase('other', $body);
                $this->assertStringContainsStringIgnoringCase('public', $body);
            }
        }
    }

    #[Test]
    public function a_new_discussion_is_not_announced_as_changed(): void
    {
        $this->both();

        $this->assertSame(201, $this->api('POST', '/discussions', 'discussions', ['title' => 'New topic', 'content' => 'Hello'], ['tags' => ['data' => [['type' => 'tags', 'id' => '1']]]]));

        $this->assertSame(['Started discussion `New topic`'], $this->titles('admin'));
        $this->assertSame(['Started discussion `New topic`'], $this->titles('guest'));
    }

    #[Test]
    public function webhooks_are_not_subscribed_to_them(): void
    {
        $this->both(['events' => json_encode([Posted::class])]);

        $this->patch(1, ['isLocked' => true, 'isSticky' => true], [3]);

        $this->assertSame([], $this->requests);
    }

    #[Test]
    public function they_do_not_make_deletions_look_up_audiences(): void
    {
        $this->both(['events' => json_encode([
            DiscussionWasLocked::class, DiscussionWasUnlocked::class, DiscussionWasStickied::class, DiscussionWasUnstickied::class, DiscussionWasTagged::class,
        ])]);
        $this->app();
        $this->database()->enableQueryLog();

        $this->assertSame(204, $this->api('DELETE', '/posts/12'));

        $adminGroupLookups = array_filter($this->database()->getQueryLog(), fn (array $query) => str_contains($query['query'], 'groups') && in_array(Group::ADMINISTRATOR_ID, $query['bindings'], true) && str_contains($query['query'], 'limit 1'));
        $this->assertSame([], array_values($adminGroupLookups));
    }

    public static function extensions(): array
    {
        return [
            'lock'   => ['flarum-lock', [DiscussionWasLocked::class, DiscussionWasUnlocked::class]],
            'sticky' => ['flarum-sticky', [DiscussionWasStickied::class, DiscussionWasUnstickied::class]],
            'tags'   => ['flarum-tags', [DiscussionWasTagged::class]],
        ];
    }

    #[Test]
    #[DataProvider('extensions')]
    public function events_of_a_disabled_extension_are_not_offered(string $extension, array $events): void
    {
        $this->extensions = array_values(array_diff($this->extensions, [$extension]));
        // Nor are its tables and columns there.
        $this->databaseContent = array_diff_key($this->databaseContent, $extension === 'flarum-tags' ? [Tag::class => true, 'discussion_tag' => true] : []);
        $column = ['flarum-lock' => 'is_locked', 'flarum-sticky' => 'is_sticky'][$extension] ?? '';
        $this->databaseContent[Discussion::class] = array_map(fn (array $row) => array_diff_key($row, [$column => true]), $this->databaseContent[Discussion::class]);
        $this->both();

        $this->app();
        $this->api('PATCH', '/discussions/1', 'discussions', ['title' => 'Better topic']);

        $this->assertSame(array_values(array_diff(self::EVENTS, $events)), array_values(array_intersect(self::EVENTS, array_keys(TriggerListener::$listeners))));
        $this->assertSame(['Renamed discussion `Public topic`'], $this->titles('guest'));
    }
}
