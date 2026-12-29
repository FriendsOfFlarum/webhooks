<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Adapters\MicrosoftTeams;

use Exception;
use FoF\Webhooks\Adapters\ReadsAnswer;
use Psr\Http\Message\ResponseInterface;

class TeamsException extends Exception
{
    use ReadsAnswer;

    private int $http;

    public function __construct(ResponseInterface $res)
    {
        $this->http = $res->getStatusCode();

        $error = $this->read($res);

        parent::__construct($error ?: $res->getReasonPhrase());
    }

    public function __toString(): string
    {
        return "HTTP $this->http – $this->message";
    }
}
