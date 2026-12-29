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

        // PostgreSQL has no cast from integer to JSON.
        if ($connection->getDriverName() === 'pgsql') {
            $webhooks = $connection->getSchemaGrammar()->wrapTable('webhooks');
            $connection->statement("ALTER TABLE $webhooks ALTER COLUMN tag_id TYPE JSON USING to_json(tag_id)");

            return;
        }

        $schema->table('webhooks', function (Blueprint $table) {
            $table->json('tag_id')->nullable()->change();
        });
    },
    'down' => static function (Builder $schema) {
        $connection = $schema->getConnection();

        // The integer column has room for one tag: keep the first.
        foreach ($connection->table('webhooks')->whereNotNull('tag_id')->pluck('tag_id', 'id') as $id => $json) {
            $tagId = ((array) json_decode($json))[0] ?? null;

            $connection->table('webhooks')->where('id', $id)->update(['tag_id' => $tagId === null ? null : json_encode((int) $tagId)]);
        }

        if ($connection->getDriverName() === 'pgsql') {
            $webhooks = $connection->getSchemaGrammar()->wrapTable('webhooks');
            $connection->statement("ALTER TABLE $webhooks ALTER COLUMN tag_id TYPE INTEGER USING tag_id::TEXT::INTEGER");

            return;
        }

        $schema->table('webhooks', function (Blueprint $table) {
            $table->unsignedInteger('tag_id')->nullable()->change();
        });
    },
];
