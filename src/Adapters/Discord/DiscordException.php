<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters\Discord;

use Exception;
use FoF\Webhooks\Adapters\ReadsAnswer;
use Psr\Http\Message\ResponseInterface;

class DiscordException extends Exception
{
    use ReadsAnswer;

    private int $http;

    public function __construct(ResponseInterface $res)
    {
        $this->http = $res->getStatusCode();

        [$contents, $message, $code] = $this->parse($res);

        parent::__construct($message ?? $res->getReasonPhrase().": $contents", $code);
    }

    public function __toString(): string
    {
        return "HTTP $this->http – $this->code $this->message";
    }
}
