<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Tests\integration\Fixtures;

use Flarum\Discussion\Event\Renamed;
use FoF\Webhooks\Action;
use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;

class BrokenAction extends Action
{
    public const EVENT = Renamed::class;

    public function handle(Webhook $webhook, $event): ?Response
    {
        throw new \RuntimeException("Broken action for $webhook->url");
    }
}
