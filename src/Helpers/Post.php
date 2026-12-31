<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Helpers;

use Flarum\Post\CommentPost;
use Flarum\User\Guest;
use FoF\Webhooks\Models\Webhook;
use Html2Text\Html2Text;

class Post
{
    /**
     * Whether it's the post its discussion was started with, which is announced with the discussion.
     */
    public static function isOpening(\Flarum\Post\Post $post): bool
    {
        $firstPostId = $post->discussion?->first_post_id;

        if ($firstPostId !== null) {
            // A reply can become the first post when the opening post is erased. Imported posts can be without a number.
            return $post->id === $firstPostId && ($post->number ?? 1) === 1;
        }

        // The discussion is still being created, or has lost its opening post. Where imported posts have no numbers, the
        // first reply made here gets number 1.
        return $post->number === 1
            && !\Flarum\Post\Post::query()->where('discussion_id', $post->discussion_id)->where('id', '<', $post->id)->exists();
    }

    /**
     * @param \Flarum\Post\Post|null $post
     * @param Webhook|null           $webhook
     *
     * @return string|null
     */
    public static function getContent(?\Flarum\Post\Post $post, ?Webhook $webhook = null): ?string
    {
        if (!$post instanceof CommentPost || ($post->getAttributes()['content'] ?? null) === null) {
            return null;
        }

        if (!$webhook) {
            return $post->content;
        }

        $viewer = $webhook->asGuest() ? new Guest() : null;

        if ($webhook->use_plain_text) {
            $content = (new Html2Text($viewer ? $post->formatContentFor($viewer) : $post->formatContent(), ['width' => 0]))->getText();
        } else {
            $content = $viewer ? $post->getContentFor($viewer) : $post->content;
        }

        $maxLength = $webhook->max_post_content_length;

        if ($maxLength && mb_strlen($content) > $maxLength) {
            $content = trim(Text::cut($content, $maxLength)).'...';
        }

        return $content;
    }
}
