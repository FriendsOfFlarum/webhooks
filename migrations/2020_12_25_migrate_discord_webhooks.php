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

        $db->table('webhooks')
            ->where('service', 'discord')
            ->where('url', 'LIKE', '%discordapp.com/%')
            ->update(['url' => $db->raw("REPLACE(url, 'discordapp.com/', 'discord.com/')")]);
    },
    'down' => function (Builder $schema) {
        //
    },
];
