<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\Builder;

// Installations that added the column before its migration had a default.
return [
    'up' => static function (Builder $schema) {
        $schema->table('webhooks', function (Blueprint $table) {
            $table->boolean('use_plain_text')->default(false)->change();
        });
    },
    'down' => static function (Builder $schema) {
        // The default does no harm without this migration.
    },
];
