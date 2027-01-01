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

use Closure;
use Flarum\Database\AbstractModel;
use Flarum\Group\Group;
use FoF\Webhooks\Adapters\Adapter;
use FoF\Webhooks\Adapters\Adapters;
use FoF\Webhooks\Audience;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stringable;
use Throwable;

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
 * @property bool        $use_plain_text
 * @property bool        $include_tags
 * @property ?int        $max_post_content_length
 * @property string|null $secret
 */
class Webhook extends AbstractModel
{
    /**
     * {@inheritdoc}
     */
    protected $table = 'webhooks';

    protected $casts = ['tag_id' => 'array', 'use_plain_text' => 'boolean', 'include_tags' => 'boolean'];

    protected $hidden = ['url', 'secret'];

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

    /**
     * @return string[]
     */
    public function getEvents(): array
    {
        $events = json_decode($this->events ?? '', true);

        return is_array($events) && array_is_list($events) ? array_values(array_filter($events, is_string(...))) : [];
    }

    /**
     * Whoever knows the URL can post to the webhook. Receivers and HTTP errors repeat it, whole or in part.
     */
    public function hideUrl(string $text): string
    {
        if ($this->secret) {
            $text = str_replace($this->secret, '[webhook secret]', $text);
        }

        $needles = [];

        // Guzzle encodes other characters than ASCII.
        foreach ([$this->url, preg_replace_callback('/[^\x21-\x7E]/', fn (array $match) => rawurlencode($match[0]), $this->url)] as $url) {
            $parts = parse_url($url) ?: [];
            $path = $parts['path'] ?? '';
            parse_str($parts['query'] ?? '', $query);
            $secrets = array_filter(
                [...explode('/', $path), rawurldecode(basename($path)), ...array_filter($query, is_string(...)), ...explode('&', $parts['query'] ?? '')],
                fn (string $part) => strlen($part) >= 16
            );
            $needles = [...$needles, $url, $path.(isset($parts['query']) ? "?{$parts['query']}" : ''), $path, ...array_values($secrets)];
        }

        $needles = array_filter($needles, fn (string $needle) => strlen(trim($needle, '/')) > 3);
        $needles = array_merge($needles, array_map(htmlspecialchars(...), $needles), array_map(fn (string $needle) => str_replace('/', '\\/', $needle), $needles));
        usort($needles, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return str_replace($needles, '[webhook URL]', $text);
    }

    public function isValid(): bool
    {
        return $this->checkAdapter(fn (Adapter $adapter) => $adapter::isValidURL($this->url) && $this->hasValidTags());
    }

    public function hasExpectedUrl(): bool
    {
        return $this->checkAdapter(fn (Adapter $adapter) => $adapter::isExpectedURL($this->url));
    }

    /**
     * @param Closure(Adapter): bool $check
     */
    protected function checkAdapter(Closure $check): bool
    {
        try {
            $adapter = Adapters::get($this->service);

            return isset($adapter) && $check($adapter);
        } catch (Throwable $e) {
            // Another extension's adapter mustn't stop the other webhooks, or what the user is doing.
            resolve('log')->error("[fof/webhooks] webhook $this->id: ".$this->hideUrl($e->getMessage()));

            return false;
        }
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * @deprecated All of the webhook's tags, whichever the discussion has. Use `Response::getTags()`.
     */
    public function appliedTags(): array
    {
        return array_values(resolve(Audience::class)->findTagNames($this->tag_id ?? [], $this->asGuest()));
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
        $tags = is_string($value) ? json_decode($value, true) : $value;

        return is_array($tags) && array_is_list($tags) ? array_values(array_filter($tags, is_scalar(...))) : array_filter([$tags], is_numeric(...));
    }

    /**
     * Not being able to read which tags the webhook is for doesn't make it for all of them.
     */
    protected function hasValidTags(): bool
    {
        return $this->tag_id || in_array($this->getAttributes()['tag_id'] ?? null, [null, '', '[]', 'null'], true);
    }
}
