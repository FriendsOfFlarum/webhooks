<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters;

use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;

trait ReadsAnswer
{
    /**
     * Only the beginning: an answer can have any length.
     */
    protected function read(ResponseInterface $answer): string
    {
        $body = $answer->getBody();

        if ($body->isSeekable()) {
            $body->rewind();
        }

        return Utils::copyToString($body, 8192);
    }

    /**
     * @return array{string, ?string, int} The text, and the message and code in it if it's JSON
     */
    protected function parse(ResponseInterface $answer): array
    {
        $text = $this->read($answer);
        $body = json_decode($text, true);
        $message = is_array($body) ? $body['message'] ?? null : null;
        $code = is_array($body) ? $body['code'] ?? null : null;

        return [$text, is_string($message) ? $message : null, is_int($code) ? $code : 0];
    }
}
