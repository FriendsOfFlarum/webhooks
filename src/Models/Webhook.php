<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Models;

use Flarum\Database\AbstractModel;
use Flarum\Extension\ExtensionManager;
use Flarum\Group\Group;
use Flarum\Tags\Tag;
use Flarum\User\Guest;
use FoF\Webhooks\Adapters\Adapters;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stringable;

/**
 * @property string      $id
 * @property string      $service
 * @property string      $url
 * @property string|null $error
 * @property string      $events
 * @property number      $group_id
 * @property array|null  $tag_id
 * @property string      $extra_text
 * @property string|null $name
 * @property Group|null  $group
 * @property Tag|null    $tag
 * @property bool        $use_plain_text
 * @property bool        $include_tags
 * @property ?int        $max_post_content_length
 */
class Webhook extends AbstractModel
{
    /**
     * {@inheritdoc}
     */
    protected $table = 'webhooks';

    protected $casts = ['tag_id' => 'array'];

    /**
     * @param string $service
     * @param string $url
     *
     * @return static
     */
    public static function build(string $service, string $url): self
    {
        $webhook = new static();
        $webhook->service = $service;
        $webhook->url = $url;
        $webhook->events = '[]';

        return $webhook;
    }

    public function getEvents(): array
    {
        return isset($this->events) ? json_decode($this->events, false, 512, JSON_THROW_ON_ERROR) : [];
    }

    public function isValid(): bool
    {
        $adapter = Adapters::get($this->service);

        return isset($adapter) && $adapter::isValidURL($this->url);
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    public function appliedTags(): array
    {
        if (!resolve(ExtensionManager::class)->isEnabled('flarum-tags')) {
            return [];
        }

        return Tag::query()
            ->whereIn('id', $this->tag_id)
            ->when($this->asGuest(), fn ($query) => $query->whereVisibleTo(new Guest()))
            ->pluck('name')
            ->toArray();
    }

    public function getIncludeTags(): bool
    {
        return $this->include_tags;
    }

    public function asGuest(): bool
    {
        $group = $this->group;

        return !$group || $group->id === Group::GUEST_ID;
    }

    /**
     * Receivers' answers can have any length and encoding, and PostgreSQL refuses what doesn't fit the column.
     */
    public function setErrorAttribute(Stringable|string|null $value): void
    {
        $this->attributes['error'] = $value === null
            ? null
            : mb_substr(str_replace("\0", '', mb_scrub((string) $value, 'UTF-8')), 0, 255);
    }

    public function getTagIdAttribute(mixed $value): array
    {
        if (is_numeric($value)) {
            return [$value];
        }

        if (!$value) {
            return [];
        }

        return json_decode($value, false, 512, JSON_THROW_ON_ERROR) ?? [];
    }
}
