<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters\Slack;

use Exception;
use FoF\Webhooks\Adapters\ReadsAnswer;
use Psr\Http\Message\ResponseInterface;

class SlackException extends Exception
{
    use ReadsAnswer;

    private int $http;

    public function __construct(ResponseInterface $res)
    {
        $this->http = $res->getStatusCode();

        if ($this->http === 302) {
            $this->http = 404;
        }

        [$contents, $message, $code] = $this->parse($res);

        if ($this->http === 404) {
            parent::__construct(resolve('translator')->trans('fof-webhooks.adapters.errors.404'));
        } else {
            parent::__construct($message ?? $contents, $code);
        }
    }

    public function __toString(): string
    {
        $code = $this->code;
        $message = $code ? "$code $this->message" : $this->message;

        return "HTTP $this->http – $message";
    }
}
