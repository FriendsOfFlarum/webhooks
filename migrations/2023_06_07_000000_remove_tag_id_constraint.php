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

// Removes foreign key constraint for tag_id column that existed in previous versions of the extension.
// Deleting the index is also necessary to prevent errors when changing the column type to JSON in the next migration.
return [
    'up' => static function (Builder $schema) {
        $isOnTagId = fn (array $key) => $key['columns'] === ['tag_id'];

        $foreignKey = collect($schema->getForeignKeys('webhooks'))->first($isOnTagId);

        if ($foreignKey) {
            $schema->table('webhooks', function (Blueprint $table) use ($foreignKey) {
                // SQLite's foreign keys have no name.
                $table->dropForeign($foreignKey['name'] ?? $foreignKey['columns']);
            });
        }

        // MySQL and MariaDB keep the index they created for the foreign key.
        $index = collect($schema->getIndexes('webhooks'))->first($isOnTagId);

        if ($index) {
            $schema->table('webhooks', function (Blueprint $table) use ($index) {
                $table->dropIndex($index['name']);
            });
        }
    },
    'down' => static function (Builder $schema) {
        //
    },
];
