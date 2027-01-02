<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters\Json;

use Carbon\Carbon;
use Flarum\Approval\Event\PostWasApproved;
use Flarum\Discussion\Discussion;
use Flarum\Discussion\Event as DiscussionEvent;
use Flarum\Extension\ExtensionManager;
use Flarum\Gdpr\DataProcessor;
use Flarum\Group\Event as GroupEvent;
use Flarum\Group\Group;
use Flarum\Http\SlugManager;
use Flarum\Http\UrlGenerator;
use Flarum\Lock\Event as LockEvent;
use Flarum\Post\Event as PostEvent;
use Flarum\Post\Post;
use Flarum\Settings\SettingsRepositoryInterface;
use Flarum\Sticky\Event as StickyEvent;
use Flarum\Tags\Event\DiscussionWasTagged;
use Flarum\User\Event as UserEvent;
use Flarum\User\User;
use FoF\Webhooks\Audience;
use FoF\Webhooks\Helpers\Post as PostHelper;
use FoF\Webhooks\Helpers\Text;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;
use FoF\Webhooks\Snapshots\Capture;
use FoF\Webhooks\Snapshots\DeletedUser;
use Illuminate\Contracts\Container\Container;
use Psr\Log\LoggerInterface;
use stdClass;
use Throwable;

/**
 * What the JSON adapter sends. Receivers rely on it, as the README describes it: anything can be added, but renaming,
 * removing or changing the meaning of a field takes a new version.
 */
class Payload
{
    public const VERSION = 1;

    /** Container binding: a list of [extension ID, callback], which `FoFWebhooksExtender::payload()` adds to. */
    public const ADDITIONS = 'fof-webhooks.payload.additions';

    public const EVENTS = [
        DiscussionEvent\Started::class             => 'discussion.started',
        DiscussionEvent\Renamed::class             => 'discussion.renamed',
        DiscussionEvent\Hidden::class              => 'discussion.hidden',
        DiscussionEvent\Restored::class            => 'discussion.restored',
        DiscussionEvent\Deleted::class             => 'discussion.deleted',
        LockEvent\DiscussionWasLocked::class       => 'discussion.locked',
        LockEvent\DiscussionWasUnlocked::class     => 'discussion.unlocked',
        StickyEvent\DiscussionWasStickied::class   => 'discussion.stickied',
        StickyEvent\DiscussionWasUnstickied::class => 'discussion.unstickied',
        DiscussionWasTagged::class                 => 'discussion.tagged',
        PostEvent\Posted::class                    => 'post.posted',
        PostEvent\Revised::class                   => 'post.revised',
        PostEvent\Hidden::class                    => 'post.hidden',
        PostEvent\Restored::class                  => 'post.restored',
        PostEvent\Deleted::class                   => 'post.deleted',
        PostWasApproved::class                     => 'post.approved',
        UserEvent\Registered::class                => 'user.registered',
        UserEvent\Renamed::class                   => 'user.renamed',
        UserEvent\Deleted::class                   => 'user.deleted',
        GroupEvent\Created::class                  => 'group.created',
        GroupEvent\Renamed::class                  => 'group.renamed',
        GroupEvent\Deleted::class                  => 'group.deleted',
    ];

    public function __construct(
        protected Audience $audience,
        protected ExtensionManager $extensions,
        protected UrlGenerator $url,
        protected SlugManager $slugs,
        protected SettingsRepositoryInterface $settings,
        protected Container $container,
        protected LoggerInterface $log
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Response $response): array
    {
        $extensions = $this->additions($response);

        return [
            'version'     => static::VERSION,
            'event'       => $response->eventName ?? static::EVENTS[$response->event::class] ?? $response->event::class,
            'delivery'    => $response->deliveryId,
            'occurred_at' => Carbon::parse($response->timestamp)->utc()->format('Y-m-d\TH:i:s\Z'),
            'forum'       => [
                'url'   => $this->url->to('forum')->base(),
                'title' => $this->settings->get('forum_title'),
            ],
        ]
            + $this->objects($response)
            // Actions, and the job, leave out one the webhook's audience can't see.
            + ['actor' => $response->author && !$response->author->isGuest() ? $this->user($response, $response->author) : null]
            + ($extensions ? ['extensions' => $extensions] : []);
    }

    /**
     * @return array<string, mixed>
     */
    protected function objects(Response $response): array
    {
        $event = $response->event;
        $webhook = $response->getWebhook();
        $subject = $this->audience->subject($event);

        // An action that replaces ours may be for subjects that ours aren't sent for.
        if (!$subject || !isset(static::EVENTS[$event::class]) || !$this->audience->includes($webhook, $subject)) {
            return ['message' => ['title' => $response->title, 'url' => $response->url, 'text' => $response->description]];
        }

        return match (true) {
            $subject instanceof Post => [
                'discussion' => $this->discussion($webhook, $event, $subject->discussion),
                'post'       => $this->post($webhook, $subject, $subject->discussion, $event instanceof PostEvent\Deleted),
            ],
            $event instanceof DiscussionEvent\Started => [
                'discussion' => $this->discussion($webhook, $event, $subject),
                'post'       => ($post = $this->audience->openingPost($webhook, $subject)) ? $this->post($webhook, $post, $subject) : null,
            ],
            $subject instanceof Discussion => ['discussion' => $this->discussion($webhook, $event, $subject)],
            $subject instanceof User       => ['user' => $this->user($response, $subject)],
            default                        => ['group' => $this->group($subject)],
        } + $this->previous($webhook, $event);
    }

    /**
     * What was changed. Guests can see old titles and tags, of which the forum adds a post to the discussion, but not other
     * old names.
     *
     * @return array{previous?: ?array<string, string|string[]|null>}
     */
    protected function previous(Webhook $webhook, object $event): array
    {
        return match (true) {
            $event instanceof DiscussionEvent\Renamed => ['previous' => $this->audience->canSeeOldTitle($webhook, $event->discussion, $event->oldTitle) ? ['title' => $event->oldTitle] : null],
            $event instanceof DiscussionWasTagged     => ['previous' => ['tags' => $this->audience->oldTagSlugs($webhook, $event)]],
            $event instanceof UserEvent\Renamed       => ['previous' => $webhook->asGuest() ? null : ['username' => $event->oldUsername]],
            $event instanceof GroupEvent\Renamed      => ['previous' => $webhook->asGuest() ? null : ['name_singular' => $event->oldNameSingular, 'name_plural' => $event->oldNamePlural]],
            default                                   => [],
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function discussion(Webhook $webhook, object $event, Discussion $discussion): array
    {
        $slug = $this->discussionSlug($discussion);
        // The old tags alone wouldn't say what changed.
        $includeTags = $webhook->include_tags || $event instanceof DiscussionWasTagged;

        return [
            'id'            => $discussion->id,
            'title'         => $discussion->title,
            'slug'          => $slug,
            'url'           => $slug === null ? null : $this->discussionUrl($slug),
            'tags'          => $includeTags && $this->extensions->isEnabled('flarum-tags') ? $this->audience->tagSlugs($webhook, $event) : null,
            'first_post_id' => $this->audience->firstPostId($webhook, $discussion),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function post(Webhook $webhook, Post $post, Discussion $discussion, bool $deleted = false): array
    {
        $slug = $this->isGone($post) ? null : $this->discussionSlug($discussion);

        return [
            'id'             => $post->id,
            'number'         => $post->number,
            'type'           => $post->type,
            'url'            => $slug === null ? null : $this->discussionUrl($slug, $post->number),
            'is_first'       => $discussion->first_post_id === null ? PostHelper::isOpening($post) : $post->id === $discussion->first_post_id,
            // Guests can no longer read a deleted post.
            'content'        => $deleted && $webhook->asGuest() ? null : PostHelper::getContent($post, $webhook),
            'content_format' => $webhook->use_plain_text ? 'plain' : 'raw',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function user(Response $response, User $user): array
    {
        $isNameless = DeletedUser::isNameless($user);

        return [
            'id'           => $user->id,
            'username'     => $isNameless ? null : $user->username,
            'display_name' => $isNameless ? null : $user->display_name,
            'url'          => $response->userUrl($user),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function group(Group $group): array
    {
        return [
            'id'            => $group->id,
            'name_singular' => $group->name_singular,
            'name_plural'   => $group->name_plural,
        ];
    }

    protected function discussionSlug(Discussion $discussion): ?string
    {
        return $this->isGone($discussion) ? null : $this->slugs->forResource(Discussion::class)->toSlug($discussion);
    }

    protected function discussionUrl(string $slug, ?int $number = null): string
    {
        return $this->url->to('forum')->route('discussion', array_filter(['id' => rawurlencode($slug), 'near' => $number]));
    }

    /**
     * Whether it has been deleted. When that happens after the event, the model still says it exists, but it only has
     * the attributes that were queued.
     */
    protected function isGone(Discussion|Post $model): bool
    {
        return !$model->exists || match (true) {
            $model instanceof Discussion => !array_key_exists('slug', $model->getAttributes()),
            $model instanceof Post       => !array_key_exists('content', $model->getAttributes()),
        };
    }

    /**
     * @return array<string, array<int|string, mixed>> By extension ID
     */
    protected function additions(Response $response): array
    {
        $additions = [];
        $webhook = $response->getWebhook();

        foreach ($this->container->make(static::ADDITIONS) as [$extension, $callback]) {
            try {
                $added = $callback($response, $webhook);
                // As it will be sent, so that nothing is hidden in objects.
                $added = json_decode(json_encode($added, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), flags: JSON_THROW_ON_ERROR);
            } catch (Throwable $e) {
                // Another extension mustn't stop the webhooks.
                $this->log->error("[fof/webhooks] The data $extension adds to ".$response->event::class.' was left out: '.$webhook?->hideUrl((string) $e));

                continue;
            }

            $additions[$extension] = array_replace($additions[$extension] ?? [], (array) $this->withoutPrivateData($added));
        }

        return array_filter($additions);
    }

    /**
     * Without credentials, email and IP addresses, and what extensions have declared to flarum/gdpr as personal data.
     */
    protected function withoutPrivateData(mixed $data): mixed
    {
        if ($data instanceof stdClass) {
            $personal = $this->extensions->isEnabled('flarum-gdpr') ? $this->container->make(DataProcessor::class)->getPiiKeysForSerialization() : [];
            $isPrivate = fn (string $key) => Capture::isPrivate($key) || array_intersect([$key, Text::snake($key)], $personal);
            $data = array_filter((array) $data, fn (int|string $key) => !$isPrivate((string) $key), ARRAY_FILTER_USE_KEY);

            return (object) array_map($this->withoutPrivateData(...), $data);
        }

        return is_array($data) ? array_map($this->withoutPrivateData(...), $data) : $data;
    }
}
