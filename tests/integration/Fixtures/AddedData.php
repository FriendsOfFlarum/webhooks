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
use stdClass;

class AddedData
{
    public function __invoke(Response $response, Webhook $webhook): array
    {
        return ['event' => 'post.revised', 'none' => new stdClass(), 'list' => []];
    }
}
