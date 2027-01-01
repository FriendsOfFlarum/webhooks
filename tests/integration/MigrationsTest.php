<?php

/*
 * This file is part of fof/webhooks.
 *
 * Copyright (c) FriendsOfFlarum.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace FoF\Webhooks\Tests\integration;

use Flarum\Database\DatabaseMigrationRepository;
use Flarum\Database\Migrator;
use Flarum\Discussion\Event\Started;
use Flarum\Extension\Extension;
use Flarum\Group\Group;
use Flarum\Install\DatabaseConfig;
use Flarum\Install\Steps\ConnectToDatabase;
use Flarum\Post\Event\Posted;
use Flarum\Testing\integration\UsesTmpDir;
use FoF\Webhooks\Models\Webhook;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs the migrations on tables of their own, behind another prefix, so that their DDL doesn't affect the other tests.
 * It connects the way the installer does: without a booted application, and so without a connection for models.
 */
class MigrationsTest extends TestCase
{
    use UsesTmpDir;

    private const PREFIX = 'mig_';

    private const EVENTS = [Started::class, Posted::class];

    private const TAG_ID_TO_JSON = '2023_06_07_change_tag_id_to_json';

    private const LAST_IN_2_0_1 = '2026_05_24_fix_tag_id_nullable';

    private Connection $db;

    private Extension $extension;

    private DatabaseMigrationRepository $repository;

    private Migrator $migrator;

    protected function setUp(): void
    {
        parent::setUp();

        $config = (require $this->tmpDir().'/config.php')['database'];

        (new ConnectToDatabase(
            new DatabaseConfig(
                $config['driver'],
                $config['host'] ?? null,
                (int) ($config['port'] ?? 0),
                $config['database'],
                $config['search_path'] ?? null,
                $config['username'] ?? null,
                $config['password'] ?? null,
                self::PREFIX
            ),
            function (Connection $db) {
                $this->db = $db;
            },
            $this->tmpDir()
        ))->run();

        $this->dropTables();

        $path = dirname(__DIR__, 2);
        $this->extension = new Extension($path, json_decode(file_get_contents("$path/composer.json"), true));
        $this->repository = new DatabaseMigrationRepository($this->db, 'migrations');
        $this->repository->createRepository();
        $this->migrator = new Migrator($this->repository, $this->db, new Filesystem());
    }

    protected function tearDown(): void
    {
        $this->dropTables();

        parent::tearDown();
    }

    private function dropTables(): void
    {
        foreach (['webhooks', 'tags', 'migrations'] as $table) {
            $this->db->getSchemaBuilder()->dropIfExists($table);
        }
    }

    private function up(): void
    {
        $this->extension->migrate($this->migrator);
    }

    private function down(): void
    {
        $this->extension->migrate($this->migrator, 'down');
    }

    /**
     * @return string[]
     */
    private function files(): array
    {
        return $this->migrator->getMigrationFiles($this->extension->getPath().'/migrations');
    }

    private function markAsRun(string $last): void
    {
        foreach ($this->files() as $file) {
            $this->repository->log($file, $this->extension->getId());

            if ($file === $last) {
                return;
            }
        }
    }

    /**
     * The table before the `tag_id` column, or with the given later columns.
     */
    private function createOldTable(?callable $columns = null): void
    {
        $this->db->getSchemaBuilder()->create('webhooks', function (Blueprint $table) use ($columns) {
            $table->increments('id');
            $table->string('service');
            $table->string('url');
            $table->string('error')->nullable();
            $table->binary('events');
            $table->integer('group_id')->unsigned()->default(Group::GUEST_ID);
            $table->string('extra_text', 256)->nullable();

            if ($columns) {
                $columns($table);
            }
        });
    }

    private function createTagIdWithForeignKey(Blueprint $table): void
    {
        $table->unsignedInteger('tag_id')->nullable();
        $table->foreign('tag_id')->references('id')->on('tags')->onDelete('set null');
    }

    private function createTags(): void
    {
        $this->db->getSchemaBuilder()->create('tags', function (Blueprint $table) {
            $table->increments('id');
        });
        $this->db->table('tags')->insert([['id' => 3], ['id' => 5]]);
    }

    private function row(string $name, array $attributes = []): array
    {
        return array_merge([
            'service' => 'slack',
            'url'     => "https://webhooks.test/$name",
            'events'  => json_encode(self::EVENTS),
        ], $attributes);
    }

    /**
     * A row for a table whose `events` column is still binary: PostgreSQL would unescape the JSON's backslashes.
     */
    private function oldRow(string $name, array $attributes = []): array
    {
        $row = $this->row($name, $attributes);

        if ($this->db->getDriverName() === 'pgsql') {
            $row['events'] = new Expression("convert_to({$this->db->escape($row['events'])}, 'UTF8')");
        }

        return $row;
    }

    private function webhook(string $name): Webhook
    {
        $row = $this->db->table('webhooks')->where('url', "https://webhooks.test/$name")->first();

        $this->assertNotNull($row, $name);

        return (new Webhook())->newFromBuilder($row);
    }

    private function assertColumn(string $name, string $type, bool $nullable): void
    {
        $column = collect($this->db->getSchemaBuilder()->getColumns('webhooks'))->firstWhere('name', $name);

        $this->assertSame($nullable, $column['nullable'], $name);
        $this->assertContains($column['type_name'], match ($type) {
            'json' => match ($this->db->getDriverName()) {
                'mariadb' => ['json', 'longtext'],
                'sqlite'  => ['text'],
                default   => ['json'],
            },
            'integer' => ['int', 'int4', 'integer'],
            default   => [$type],
        }, $name);
    }

    private function assertMigrated(): void
    {
        $this->assertSame($this->files(), $this->repository->getRan($this->extension->getId()));
        $this->assertColumn('events', 'text', false);
        $this->assertColumn('tag_id', 'json', true);
        $this->assertColumn('secret', 'varchar', true);
        $this->assertSame([], $this->db->getSchemaBuilder()->getForeignKeys('webhooks'));
    }

    private function assertRolledBack(): void
    {
        $this->assertSame([], $this->repository->getRan($this->extension->getId()));
        $this->assertFalse($this->db->getSchemaBuilder()->hasTable('webhooks'));
    }

    #[Test]
    public function fresh_install_runs_without_a_connection_for_models(): void
    {
        $this->assertNull(Model::getConnectionResolver());

        $this->up();

        $this->assertMigrated();

        $this->db->table('webhooks')->insert($this->row('defaults'));
        $this->db->table('webhooks')->insert($this->row('tags', ['tag_id' => '["3","5"]']));

        $defaults = $this->webhook('defaults');
        $this->assertSame(self::EVENTS, $defaults->getEvents());
        $this->assertSame([], $defaults->tag_id);
        $this->assertFalse((bool) $defaults->use_plain_text);
        $this->assertSame(['3', '5'], $this->webhook('tags')->tag_id);
    }

    #[Test]
    public function upgrades_a_table_from_before_there_were_migrations_to_run(): void
    {
        $this->createOldTable();
        $this->db->table('webhooks')->insert($this->oldRow('old', ['extra_text' => 'Extra']));

        $this->up();

        $this->assertMigrated();

        $webhook = $this->webhook('old');
        $this->assertSame(self::EVENTS, $webhook->getEvents());
        $this->assertSame([], $webhook->tag_id);
        $this->assertSame('Extra', $webhook->extra_text);
        $this->assertFalse((bool) $webhook->use_plain_text);
    }

    #[Test]
    public function upgrades_a_table_whose_tag_still_has_a_foreign_key(): void
    {
        $this->createTags();
        $this->createOldTable($this->createTagIdWithForeignKey(...));
        $this->markAsRun('2020_12_27_add_tag_column');
        $this->db->table('webhooks')->insert([
            $this->oldRow('tag', ['tag_id' => 3]),
            $this->oldRow('no-tag', ['tag_id' => null]),
        ]);

        $this->up();

        $this->assertMigrated();
        $this->assertFalse(collect($this->db->getSchemaBuilder()->getIndexes('webhooks'))->contains(
            fn (array $index) => in_array('tag_id', $index['columns'], true)
        ));
        $this->assertEquals([3], $this->webhook('tag')->tag_id);
        $this->assertSame([], $this->webhook('no-tag')->tag_id);
        $this->assertSame(self::EVENTS, $this->webhook('tag')->getEvents());
    }

    #[Test]
    public function upgrades_a_table_whose_tag_has_neither_a_foreign_key_nor_an_index(): void
    {
        $this->createOldTable(function (Blueprint $table) {
            $table->unsignedInteger('tag_id')->nullable();
            $table->unsignedInteger('max_post_content_length')->nullable();
            $table->boolean('use_plain_text');
        });
        $this->markAsRun('2021_02_07_add_use_plain_text_column');
        $this->db->table('webhooks')->insert([
            $this->oldRow('tag', ['tag_id' => 3, 'use_plain_text' => true]),
            $this->oldRow('no-tag', ['tag_id' => null, 'use_plain_text' => false]),
        ]);

        $this->up();

        $this->assertMigrated();
        $this->assertEquals([3], $this->webhook('tag')->tag_id);
        $this->assertTrue((bool) $this->webhook('tag')->use_plain_text);
        $this->assertSame([], $this->webhook('no-tag')->tag_id);
        $this->assertSame(self::EVENTS, $this->webhook('no-tag')->getEvents());
    }

    #[Test]
    public function upgrades_the_table_of_the_last_release(): void
    {
        $this->createTableOfLastRelease();
        $this->db->table('webhooks')->insert([
            $this->oldRow('one', ['tag_id' => '3', 'use_plain_text' => true]),
            $this->oldRow('several', ['tag_id' => '["3","5"]', 'use_plain_text' => false]),
            $this->oldRow('none', ['tag_id' => null, 'use_plain_text' => false]),
            $this->oldRow('empty', ['tag_id' => '[]', 'use_plain_text' => false, 'events' => '[]']),
        ]);

        $this->up();

        $this->assertMigrated();
        $this->assertEquals([3], $this->webhook('one')->tag_id);
        $this->assertTrue((bool) $this->webhook('one')->use_plain_text);
        $this->assertSame(['3', '5'], $this->webhook('several')->tag_id);
        $this->assertSame(self::EVENTS, $this->webhook('several')->getEvents());
        $this->assertSame([], $this->webhook('none')->tag_id);
        $this->assertSame([], $this->webhook('empty')->tag_id);
        $this->assertSame([], $this->webhook('empty')->getEvents());

        $this->db->table('webhooks')->insert($this->row('new'));
        $this->assertFalse((bool) $this->webhook('new')->use_plain_text);
    }

    private function createTableOfLastRelease(): void
    {
        $this->createOldTable(function (Blueprint $table) {
            $table->json('tag_id')->nullable();
            $table->unsignedInteger('max_post_content_length')->nullable();
            $table->boolean('use_plain_text');
            $table->boolean('include_tags')->default(false);
            $table->string('name', 128)->nullable();
        });
        $this->db->getSchemaBuilder()->table('webhooks', function (Blueprint $table) {
            $table->string('url', 511)->change();
        });
        $this->markAsRun(self::LAST_IN_2_0_1);
    }

    #[Test]
    public function every_old_discord_url_is_rewritten(): void
    {
        $this->createOldTable();

        foreach (array_chunk(range(1, 1500), 100) as $ids) {
            $this->db->table('webhooks')->insert(array_map(fn (int $id) => $this->oldRow('', [
                'service' => 'discord',
                'url'     => "https://discordapp.com/api/webhooks/$id/token",
            ]), $ids));
        }

        $this->db->table('webhooks')->insert($this->oldRow('discordapp.com/'));

        $this->up();

        $urls = $this->db->table('webhooks')->where('service', 'discord')->orderBy('id')->pluck('url');

        $this->assertCount(1500, $urls);
        $this->assertSame('https://discord.com/api/webhooks/1/token', $urls->first());
        $this->assertCount(0, $urls->filter(fn (string $url) => str_contains($url, 'discordapp.com')));
        $this->webhook('discordapp.com/');
    }

    #[Test]
    public function discord_urls_are_changed_to_https(): void
    {
        $this->createTableOfLastRelease();
        $path = 'discord.com/api/webhooks/1/token?thread_id=2';
        $long = str_pad("http://$path&x=", 511, 'x');
        $urls = [
            $long                           => ['discord', $long],
            "http://$path&x=http://"        => ['discord', "https://$path&x=http://"],
            "http://$path"                  => ['discord', "https://$path"],
            "http://canary.$path"           => ['discord', "https://canary.$path"],
            "https://$path&x=http://"       => ['discord', "https://$path&x=http://"],
            "http://chat.local:8065/$path"  => ['discord', "http://chat.local:8065/$path"],
            'http://chat.test/discord.com/' => ['slack', 'http://chat.test/discord.com/'],
            "http://$path&slack"            => ['slack', "http://$path&slack"],
        ];

        foreach ($urls as $url => [$service]) {
            $this->db->table('webhooks')->insert($this->oldRow('', ['service' => $service, 'url' => $url, 'use_plain_text' => false]));
        }

        $this->up();

        $this->assertMigrated();
        $this->assertSame(array_column($urls, 1), $this->db->table('webhooks')->orderBy('id')->pluck('url')->all());
    }

    #[Test]
    public function rolls_back_and_can_be_installed_again(): void
    {
        $this->up();

        foreach (self::tagIds() as [$json]) {
            $this->db->table('webhooks')->insert($this->row('hook', ['tag_id' => $json]));
        }

        $this->down();
        $this->assertRolledBack();

        $this->up();
        $this->assertMigrated();
    }

    #[Test]
    public function the_update_from_the_last_release_can_be_undone_and_repeated(): void
    {
        $this->createTableOfLastRelease();
        $this->db->table('webhooks')->insert($this->oldRow('hook', ['use_plain_text' => true]));
        $this->up();

        $files = $this->files();
        $new = array_slice($files, array_search(self::LAST_IN_2_0_1, $files, true) + 1);

        foreach (array_reverse($new) as $file) {
            $migration = require $this->extension->getPath()."/migrations/$file.php";
            $migration['down']($this->db->getSchemaBuilder());
            $this->repository->delete($file, $this->extension->getId());
        }

        $this->up();

        $this->assertMigrated();
        $this->assertSame(self::EVENTS, $this->webhook('hook')->getEvents());
    }

    #[Test]
    public function the_secret_column_can_be_added_and_removed_again(): void
    {
        $this->up();
        $this->db->table('webhooks')->insert($this->row('hook', ['secret' => 'the-secret']));
        $migration = require $this->extension->getPath().'/migrations/2026_12_29_000002_add_secret_column.php';
        $schema = $this->db->getSchemaBuilder();

        // Without a transaction, one can have been interrupted halfway.
        $migration['up']($schema);
        $this->assertSame('the-secret', $this->webhook('hook')->secret);

        $migration['down']($schema);
        $migration['down']($schema);
        $this->assertFalse($schema->hasColumn('webhooks', 'secret'));

        $migration['up']($schema);
        $this->assertNull($this->webhook('hook')->secret);
    }

    #[Test]
    public function rolls_back_the_table_of_the_last_release(): void
    {
        $this->createTableOfLastRelease();
        $this->db->table('webhooks')->insert([
            $this->oldRow('several', ['tag_id' => '["3","5"]', 'use_plain_text' => false]),
            $this->oldRow('none', ['tag_id' => null, 'use_plain_text' => false]),
        ]);

        $this->down();

        $this->assertRolledBack();
    }

    public static function tagIds(): array
    {
        return [
            'a single tag'     => ['3', 3],
            'an array of one'  => ['["3"]', 3],
            'an array of many' => ['["5","3"]', 5],
            'an array of ints' => ['[5,3]', 5],
            'an empty array'   => ['[]', null],
            'a json null'      => ['null', null],
            'no tag'           => [null, null],
        ];
    }

    #[Test]
    #[DataProvider('tagIds')]
    public function rolling_back_the_json_column_keeps_the_first_tag(?string $json, ?int $expected): void
    {
        $this->up();
        $this->db->table('webhooks')->insert($this->row('hook', ['tag_id' => $json]));

        $migration = require $this->extension->getPath().'/migrations/'.self::TAG_ID_TO_JSON.'.php';
        $migration['down']($this->db->getSchemaBuilder());

        $this->assertColumn('tag_id', 'integer', true);
        $this->assertSame($expected, $this->db->table('webhooks')->value('tag_id'));

        $migration['up']($this->db->getSchemaBuilder());

        $this->assertColumn('tag_id', 'json', true);
        $this->assertEquals($expected === null ? [] : [$expected], $this->webhook('hook')->tag_id);
    }
}
