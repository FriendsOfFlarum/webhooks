<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Builder;

return [
    'up' => static function (Builder $schema) {
        // Not the Webhook model: models have no connection yet when the extension is enabled during installation.
        $db = $schema->getConnection();

        $webhooks = $db->table('webhooks')->where('service', 'discord')->where('url', 'LIKE', 'http://%')->pluck('url', 'id');

        foreach ($webhooks as $id => $url) {
            // Other services that accept Discord's format may not have https. The column has room for 511 characters.
            if (preg_match('~^http://(?:\w+\.)?discord(?:app)?\.com/~i', $url) && mb_strlen($url) < 511) {
                $db->table('webhooks')->where('id', $id)->update(['url' => 'https'.substr($url, 4)]);
            }
        }
    },
    'down' => static function (Builder $schema) {
        // Discord has the same addresses on https.
    },
];
