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

class Text
{
    /**
     * Cuts text to a number of characters, without splitting accents or joined emoji from what they belong to, unless
     * the first is longer than that by itself.
     */
    public static function cut(string $text, int $length): string
    {
        $cut = (string) grapheme_extract($text, $length, GRAPHEME_EXTR_MAXCHARS);

        return $cut === '' ? mb_substr($text, 0, $length) : $cut;
    }

    /**
     * Cuts text that is too long, with an ellipsis that counts towards the limit.
     */
    public static function limit(string $text, int $limit): string
    {
        if ($limit < 1) {
            return '';
        }

        return mb_strlen($text) > $limit ? rtrim(static::cut($text, $limit - 1)).'…' : $text;
    }

    /**
     * Unlike `Str::snake()`, it keeps capitals together: `userIP` is `user_ip`.
     */
    public static function snake(string $name): string
    {
        return strtolower(preg_replace(['/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '/[^A-Za-z0-9]+/'], '_', $name));
    }
}
