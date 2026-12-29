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
