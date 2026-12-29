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

use FoF\Webhooks\Models\Webhook;
use FoF\Webhooks\Response;

class NamedThingAction extends ThingAction
{
    public function handle(Webhook $webhook, $event): ?Response
    {
        return parent::handle($webhook, $event)?->setEventName('things.happened');
    }
}
