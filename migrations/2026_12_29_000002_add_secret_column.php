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

// Only PostgreSQL undoes a migration that was interrupted, so both can be repeated.
return [
    'up' => static function (Builder $schema) {
        if (!$schema->hasColumn('webhooks', 'secret')) {
            $schema->table('webhooks', function (Blueprint $table) {
                $table->string('secret')->nullable();
            });
        }
    },
    'down' => static function (Builder $schema) {
        if ($schema->hasColumn('webhooks', 'secret')) {
            $schema->table('webhooks', function (Blueprint $table) {
                $table->dropColumn('secret');
            });
        }
    },
];
