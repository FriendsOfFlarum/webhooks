<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks;

use Carbon\Carbon;
use DateTimeInterface;
use Flarum\Http\SlugManager;
use Flarum\Http\UrlGenerator;
use Flarum\User\User;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Snapshots\DeletedUser;

class Response
{
    public ?string $title = null;

    public ?string $url = null;

    public ?string $description = null;

    public ?string $color = null;

    public ?string $tags = null;

    /** ISO 8601. When it isn't set, that of the event. */
    public ?string $timestamp = null;

    public ?User $author = null;

    /** Identifies the delivery to the webhook. Retries have the same one. */
    public ?string $deliveryId = null;

    /** What services that send events as data call it. When it isn't set, the default for the event. */
    public ?string $eventName = null;

    public object $event;

    protected ?Webhook $webhook = null;

    public function __construct(protected UrlGenerator $urlGenerator)
    {
    }

    public function withEvent(object $event): self
    {
        $this->event = $event;

        return $this;
    }

    public function setTitle(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function setURL(string $name, ?array $data = null, ?string $extra = null): self
    {
        $url = $this->urlGenerator->to('forum')->route($name, $data);

        if (isset($extra)) {
            $url .= $extra;
        }

        $this->url = $url;

        return $this;
    }

    public function setUserURL(User $user): self
    {
        $this->url = $this->userUrl($user);

        return $this;
    }

    public function setDescription(?string $description): self
    {
        $this->description = $description;

        return $this;
    }

    public function setAuthor(?User $author): self
    {
        $this->author = $author;

        return $this;
    }

    public function setColor(?string $color): self
    {
        $this->color = $color;

        return $this;
    }

    public function setTimestamp(DateTimeInterface|string|null $timestamp): self
    {
        $this->timestamp = $timestamp ? Carbon::parse($timestamp)->toIso8601String() : null;

        return $this;
    }

    public function setEventName(?string $name): self
    {
        $this->eventName = $name;

        return $this;
    }

    public function getColor(): float|int|null
    {
        return $this->color ? hexdec(ltrim($this->color, '#')) : null;
    }

    public static function build(object $event): self
    {
        return resolve(self::class)->withEvent($event);
    }

    public function getAuthorUrl(): ?string
    {
        return $this->author ? $this->userUrl($this->author) : null;
    }

    public function userUrl(User $user): ?string
    {
        // One deleted since the event still says it exists.
        if (!$user->exists || $user instanceof DeletedUser) {
            return null;
        }

        $slug = resolve(SlugManager::class)->forResource(User::class)->toSlug($user);

        // Core inserts it as it is.
        return $this->urlGenerator->to('forum')->route('user', ['username' => rawurlencode($slug)]);
    }

    public function getExtraText(): ?string
    {
        return $this->webhook->extra_text;
    }

    public function getIncludeTags(): bool
    {
        return $this->webhook->include_tags && $this->getTags();
    }

    /**
     * @return string[] The names of the webhook's tags that the discussion has
     */
    public function getTags(): ?array
    {
        return resolve(Audience::class)->tagNames($this->webhook, $this->event);
    }

    public function getWebhookName(): ?string
    {
        return $this->webhook->name;
    }

    public function getWebhook(): ?Webhook
    {
        return $this->webhook;
    }

    public function withWebhook(Webhook $webhook): self
    {
        $this->setWebhook($webhook);

        return $this;
    }

    protected function setWebhook(Webhook $webhook): void
    {
        $this->webhook = $webhook;
    }

    public function __toString()
    {
        return "Response{title=$this->title,url=$this->url,author={$this->author?->display_name}}";
    }
}
