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

return [
    'up' => static function (Builder $schema) {
        $connection = $schema->getConnection();

        // PostgreSQL reads a binary column as a stream, and unescapes the backslashes written to it.
        if ($connection->getDriverName() === 'pgsql') {
            $webhooks = $connection->getSchemaGrammar()->wrapTable('webhooks');
            $connection->statement("ALTER TABLE $webhooks ALTER COLUMN events TYPE TEXT USING convert_from(events, 'UTF8')");

            return;
        }

        $schema->table('webhooks', function (Blueprint $table) {
            $table->text('events')->change();
        });
    },
    'down' => static function (Builder $schema) {
        $connection = $schema->getConnection();

        if ($connection->getDriverName() === 'pgsql') {
            $webhooks = $connection->getSchemaGrammar()->wrapTable('webhooks');
            $connection->statement("ALTER TABLE $webhooks ALTER COLUMN events TYPE BYTEA USING convert_to(events, 'UTF8')");

            return;
        }

        $schema->table('webhooks', function (Blueprint $table) {
            $table->binary('events')->change();
        });
    },
];
