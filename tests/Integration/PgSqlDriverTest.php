<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\ForeignKeyValues;
use Ldb\Db\PgSqlDriver;
use Ldb\Http\ApiException;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real PostgreSQL server. Skipped unless these env vars are set:
 *   LDB_TEST_PGSQL_DSN   e.g. "pgsql:host=127.0.0.1;port=5432;dbname=postgres"
 *   LDB_TEST_PGSQL_USER  (needs CREATEDB / CREATEROLE, e.g. postgres)
 *   LDB_TEST_PGSQL_PASS
 * A throwaway database "ldb_it_<random>" is created and dropped.
 */
final class PgSqlDriverTest extends TestCase
{
    private static ?PgSqlDriver $d = null;
    private static string $db = '';
    private static array $params = [];

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('LDB_TEST_PGSQL_DSN');
        if (!$dsn || !extension_loaded('pdo_pgsql')) {
            return;
        }
        $parts = [];
        foreach (explode(';', (string) preg_replace('/^pgsql:/', '', $dsn)) as $kv) {
            if (strpos($kv, '=') !== false) {
                [$k, $v] = explode('=', $kv, 2);
                $parts[strtolower(trim($k))] = trim($v);
            }
        }
        self::$params = [
            'driver' => 'pgsql',
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => (int) ($parts['port'] ?? 5432),
            'user' => (string) getenv('LDB_TEST_PGSQL_USER'),
            'password' => (string) getenv('LDB_TEST_PGSQL_PASS'),
            'database' => $parts['dbname'] ?? 'postgres',
            'options' => [],
        ];
        $d = new PgSqlDriver();
        $d->connect(self::$params);
        self::$db = 'ldb_it_' . bin2hex(random_bytes(4));
        $d->createDatabase(self::$db);
        $d->select(self::$db, 'public');
        foreach ($d->buildCreateTable(self::authorsDefinition()) as $sql) {
            $d->pdo()->exec($sql);
        }
        foreach ($d->buildCreateTable(self::booksDefinition()) as $sql) {
            $d->pdo()->exec($sql);
        }
        self::$d = $d;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$d !== null) {
            $d = new PgSqlDriver();
            $d->connect(self::$params);
            self::$d = null; // close the connection to the test database first
            gc_collect_cycles();
            $d->pdo()->exec('SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '
                . $d->pdo()->quote(self::$db) . ' AND pid <> pg_backend_pid()');
            $d->dropDatabase(self::$db);
        }
    }

    protected function setUp(): void
    {
        if (self::$d === null) {
            $this->markTestSkipped('Set LDB_TEST_PGSQL_DSN/USER/PASS to run PostgreSQL integration tests');
        }
    }

    private static function authorsDefinition(): array
    {
        return [
            'name' => 'authors',
            'columns' => [
                ['name' => 'id', 'type' => 'integer', 'auto_increment' => true, 'nullable' => false, 'default_kind' => 'none'],
                ['name' => 'name', 'type' => 'character varying', 'length' => '100', 'nullable' => false,
                    'default_kind' => 'value', 'default' => "O'Brien", 'comment' => 'Author name'],
                ['name' => 'tags', 'type' => 'text[]', 'nullable' => true, 'default_kind' => 'none'],
                ['name' => 'meta', 'type' => 'jsonb', 'nullable' => true, 'default_kind' => 'none'],
            ],
            'primary_key' => ['id'],
            'indexes' => [['name' => 'authors_name_uq', 'columns' => ['name'], 'unique' => true]],
            'foreign_keys' => [],
            'options' => ['comment' => 'All authors'],
        ];
    }

    private static function booksDefinition(): array
    {
        return [
            'name' => 'books',
            'columns' => [
                ['name' => 'id', 'type' => 'bigserial', 'nullable' => false, 'default_kind' => 'none'],
                ['name' => 'author_id', 'type' => 'integer', 'nullable' => true, 'default_kind' => 'none'],
                ['name' => 'title', 'type' => 'text', 'nullable' => false, 'default_kind' => 'none'],
                ['name' => 'price', 'type' => 'numeric', 'length' => '10,2', 'nullable' => true, 'default_kind' => 'value', 'default' => '9.99'],
                ['name' => 'ip', 'type' => 'inet', 'nullable' => true, 'default_kind' => 'none'],
                ['name' => 'active', 'type' => 'boolean', 'nullable' => false, 'default_kind' => 'value', 'default' => 'true'],
            ],
            'primary_key' => ['id'],
            'indexes' => [],
            'foreign_keys' => [['name' => 'books_author_fk', 'columns' => ['author_id'], 'ref_table' => 'authors',
                'ref_columns' => ['id'], 'on_delete' => 'SET NULL', 'on_update' => null]],
            'options' => [],
        ];
    }

    /** serverInfo() carries the support policy (Ldb\Db\ServerVersion) consistent with serverVersion(). */
    public function testServerVersionSupport(): void
    {
        $d = self::$d;
        $info = $d->serverInfo();
        $flavor = 'pgsql';
        $this->assertSame($flavor, $info['version_flavor']);
        $this->assertSame(\Ldb\Db\ServerVersion::minimum($flavor), $info['min_version']);
        $this->assertMatchesRegularExpression('/^\d+(\.\d+)*$/', $d->serverVersion());
        $this->assertSame(\Ldb\Db\ServerVersion::isSupported($flavor, $d->serverVersion()), $info['version_supported']);
    }

    public function testSelectSetsDatabaseAndSchema(): void
    {
        $d = self::$d;
        $this->assertSame(self::$db, $d->currentDatabase());
        $this->assertSame('public', $d->currentSchema());
        $this->assertContains('public', $d->listSchemas());
        $this->assertContains(self::$db, array_column($d->listDatabases(), 'name'));
    }

    public function testTableInfo(): void
    {
        $info = self::$d->tableInfo('authors');
        $cols = array_column($info['columns'], null, 'name');
        $this->assertTrue($cols['id']['auto_increment']);
        $this->assertTrue($cols['id']['primary']);
        $this->assertSame('character varying', $cols['name']['type']);
        $this->assertSame('100', $cols['name']['length']);
        $this->assertSame('value', $cols['name']['default_kind']);
        $this->assertSame("O'Brien", $cols['name']['default']);
        $this->assertSame('Author name', $cols['name']['comment']);
        $this->assertSame('text[]', $cols['tags']['type']);
        $this->assertSame('All authors', $info['options']['comment']);
        $this->assertSame('books', $info['referenced_by'][0]['table']);

        $books = self::$d->tableInfo('books');
        $this->assertSame('SET NULL', $books['foreign_keys'][0]['on_delete']);
        $this->assertSame(['id'], $books['indexes'][0]['columns']);
        $this->assertTrue(array_column($books['columns'], null, 'name')['id']['auto_increment']);
    }

    public function testRowEditingAndBrowse(): void
    {
        $d = self::$d;
        $r = $d->insertRow('authors', ['name' => 'Alice', 'tags' => '{a,b}']);
        $this->assertSame(1, $r['affected']);
        $this->assertNotNull($r['insert_id']);
        $aid = (int) $r['insert_id'];
        $d->insertRow('books', ['author_id' => $aid, 'title' => 'Zed', 'ip' => '10.1.2.3']);
        $d->insertRow('books', ['author_id' => $aid, 'title' => 'Alpha', 'active' => 'false']);

        $b = $d->browse('books', ['page' => 1, 'per_page' => 1, 'order' => [['column' => 'title', 'dir' => 'asc']]]);
        $this->assertSame(2, $b['total']);
        $this->assertCount(1, $b['rows']);
        $this->assertSame('Alpha', $b['rows'][0][2]);
        $this->assertSame('false', $b['rows'][0][5]);
        $this->assertTrue($b['editable']);

        $this->assertSame(1, $d->browse('books', ['search' => 'alp'])['total']);
        $this->assertSame(1, $d->browse('books', ['search' => '10.1.2'])['total']);
        $this->assertSame(1, $d->browse('books', ['filters' => [['column' => 'active', 'op' => '=', 'value' => 'true']]])['total']);

        $id = $b['rows'][0][0];
        $this->assertSame(1, $d->updateRow('books', ['id' => $id], ['title' => 'Alpha 2']));
        $this->assertSame(1, $d->deleteRows('books', [['id' => $id]]));

        $fk = (new ForeignKeyValues($d))->find('books', 'author_id', 'ali');
        $this->assertSame('Alice', $fk[0]['label']);
    }

    /** A search or LIKE filter finds rows instead of failing on columns of other types. */
    public function testSearchAndLikeOnEveryType(): void
    {
        $d = self::$d;
        $d->pdo()->exec("CREATE TABLE kinds (id int PRIMARY KEY, small smallint, list int[], amount numeric(6,2), ratio float8, single real, cost money, code uuid, made timestamp);
            INSERT INTO kinds VALUES (1, 5, '{51,6}', 1.5, 1.5, 1.5, 1.5, '11111111-1111-1111-1111-111111111111', '2024-01-02 03:04:05'), (2, 7, NULL, 7, 7, 7, 7, NULL, NULL)");
        $found = static fn(array $opts): array => array_column($d->browse('kinds', $opts)['rows'], 0);
        foreach (['5' => [1], '51' => [1], '1.5' => [1], '7' => [2], '99999999999' => [], '1e999' => [], '1e-400' => [], '-5' => []] as $term => $ids) {
            $this->assertSame($ids, $found(['search' => (string) $term]), (string) $term);
        }
        foreach (['id' => '1%', 'code' => '1111%', 'made' => '2024%'] as $column => $pattern) {
            $this->assertSame([1], $found(['filters' => [['column' => $column, 'op' => 'LIKE', 'value' => $pattern]]]), $column);
        }
        $d->dropTable('kinds');
    }

    public function testTextArraysAndForeignTables(): void
    {
        $d = self::$d;
        $d->pdo()->exec("CREATE TABLE tagged (id int PRIMARY KEY, tags text[], codes varchar(5)[]);
            INSERT INTO tagged VALUES (1, '{red,blue}', '{a1}'), (2, '{green}', NULL);
            CREATE FOREIGN DATA WRAPPER nothing; CREATE SERVER nowhere FOREIGN DATA WRAPPER nothing; CREATE FOREIGN TABLE away (id int) SERVER nowhere");
        $this->assertSame(1, $d->browse('tagged', ['search' => 'blue'])['total']);
        $this->assertSame(1, $d->browse('tagged', ['filters' => [['column' => 'codes', 'op' => 'contains', 'value' => 'a1']]])['total']);
        $d->dropTable('tagged');
        $d->dropTable('away');
        $this->assertNotContains('away', array_column($d->listTables(), 'name'));
    }

    /** The server also stores a foreign key per partition of the referenced table; those belong to the first one. */
    public function testForeignKeyToPartitionedTableIsListedOnce(): void
    {
        $d = self::$d;
        if (version_compare($d->serverVersion(), '12', '<')) {
            $this->markTestSkipped('needs PostgreSQL 12');
        }
        $d->pdo()->exec('CREATE TABLE parts (id int PRIMARY KEY) PARTITION BY RANGE (id);
            CREATE TABLE parts_1 PARTITION OF parts FOR VALUES FROM (0) TO (10);
            CREATE TABLE part_user (part_id int CONSTRAINT part_fk REFERENCES parts)');
        $this->assertSame(['part_fk'], array_column($d->tableInfo('part_user')['foreign_keys'], 'name'));
        $this->assertSame(['part_fk'], array_column(array_column($d->indexCatalog(), 'foreign_keys', 'name')['part_user'], 'name'));
        $this->assertSame(['part_user'], array_column($d->tableInfo('parts_1')['referenced_by'], 'table'));
        $d->pdo()->exec('DROP TABLE part_user, parts');
    }

    /** @dataProvider databaseCollations */
    public function testCreateDatabaseWithListedCollation(string $collation, string $provider, int $fromVersion): void
    {
        $d = self::$d;
        if ((int) $d->serverVersion() < $fromVersion || !in_array($collation, array_column($d->collations(), 'name'), true)) {
            $this->markTestSkipped('the server does not offer ' . $collation);
        }
        $name = self::$db . '_locale';
        $d->createDatabase($name, $collation);
        try {
            $query = $d->pdo()->prepare('SELECT datlocprovider FROM pg_database WHERE datname = ?');
            $query->execute([$name]);
            $this->assertSame($provider, $query->fetchColumn());
        } finally {
            $d->dropDatabase($name);
        }
    }

    public static function databaseCollations(): array
    {
        return ['libc' => ['C', 'c', 15], 'ICU' => ['de-DE-x-icu', 'i', 15], 'builtin' => ['pg_c_utf8', 'b', 17], 'server default' => ['default', 'c', 15]];
    }

    public function testQueryAndExplain(): void
    {
        $d = self::$d;
        $q = $d->query('SELECT generate_series(1, 5) AS n', 3);
        $this->assertTrue($q['is_result_set']);
        $this->assertCount(3, $q['rows']);
        $this->assertTrue($q['truncated']);
        $this->assertArrayNotHasKey('more_results', $q);
        $e = $d->explain('SELECT * FROM books');
        $this->assertTrue($e['is_result_set']);
    }

    public function testCreateStatementReplays(): void
    {
        $d = self::$d;
        $ddl = $d->createStatement('authors');
        $this->assertStringContainsString('GENERATED BY DEFAULT AS IDENTITY', $ddl);
        $this->assertStringContainsString('COMMENT ON COLUMN', $ddl);
        $d->pdo()->exec('CREATE SCHEMA replay');
        $sql = str_replace(['"public".', ' public.', 'authors_name_uq'], ['"replay".', ' replay.', 'authors_name_uq2'], $ddl);
        foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
            $d->pdo()->exec($stmt);
        }
        $d->select(self::$db, 'replay');
        $this->assertSame('All authors', $d->tableInfo('authors')['options']['comment']);
        $d->select(self::$db, 'public');
    }

    public function testAlterTable(): void
    {
        $d = self::$d;
        $sqls = $d->buildAlterTable('books', [
            'add' => [['name' => 'pages', 'type' => 'integer', 'nullable' => false, 'default_kind' => 'value', 'default' => '0']],
            'modify' => [['column' => 'title', 'definition' => ['name' => 'book_title', 'type' => 'character varying',
                'length' => '200', 'nullable' => true, 'default_kind' => 'none', 'comment' => 'Title']]],
            'add_index' => [['name' => 'books_pages_idx', 'columns' => ['pages'], 'unique' => false]],
            'options' => ['comment' => 'Books'],
        ]);
        foreach ($sqls as $s) {
            $d->pdo()->exec($s);
        }
        $info = $d->tableInfo('books');
        $cols = array_column($info['columns'], null, 'name');
        $this->assertArrayHasKey('book_title', $cols);
        $this->assertTrue($cols['book_title']['nullable']);
        $this->assertSame('200', $cols['book_title']['length']);
        $this->assertSame('Title', $cols['book_title']['comment']);
        $this->assertContains('books_pages_idx', array_column($info['indexes'], 'name'));
        $this->assertSame('Books', $info['options']['comment']);
    }

    public function testChangedTypeWithDefaultAndUnchangedAttributes(): void
    {
        $d = self::$d;
        $d->pdo()->exec("CREATE SEQUENCE shared_seq; CREATE TABLE keep_pg (flag integer DEFAULT 1, i interval(2), n integer DEFAULT nextval('shared_seq'), s serial)");
        $columns = static fn(): array => array_column($d->tableInfo('keep_pg')['columns'], null, 'name');
        $before = $columns();
        $this->assertSame([false, true, true], [$before['n']['auto_increment'], $before['n']['nullable'], $before['s']['auto_increment']]);
        $formFields = array_flip(['name', 'type', 'length', 'unsigned', 'nullable', 'default_kind', 'default', 'auto_increment', 'comment', 'collation', 'generated', 'extra']);
        $modify = static fn(string $name, array $changes): array => ['column' => $name, 'definition' => $changes + array_intersect_key($before[$name], $formFields)];
        $sqls = $d->buildAlterTable('keep_pg', ['modify' => [
            $modify('flag', ['type' => 'boolean', 'default' => 'true']), $modify('i', ['comment' => 'x']), $modify('n', ['comment' => 'x']), $modify('s', ['comment' => 'x']),
        ]]);
        foreach ($sqls as $sql) {
            $d->pdo()->exec($sql);
        }
        $after = $columns();
        $this->assertSame(['boolean', 'true'], [$after['flag']['full_type'], (string) $after['flag']['default']]);
        foreach (['i', 'n', 's'] as $name) {
            $this->assertSame(['comment' => 'x'] + $before[$name], ['comment' => 'x'] + $after[$name]);
        }
        $d->dropTable('keep_pg');
        $d->pdo()->exec('DROP SEQUENCE shared_seq');
    }

    /** The sequence follows the type of its serial column and goes with it. */
    public function testSerialColumnChanges(): void
    {
        $d = self::$d;
        $d->pdo()->exec('CREATE TABLE ser_t (id serial, n integer)');
        $modify = static function (string $column, array $definition) use ($d): array {
            foreach ($d->buildAlterTable('ser_t', ['modify' => [['column' => $column, 'definition' => ['nullable' => false, 'default_kind' => 'none'] + $definition]]]) as $sql) {
                $d->pdo()->exec($sql);
            }
            return array_column($d->tableInfo('ser_t')['columns'], null, 'name')[$column];
        };
        $sequenceType = "SELECT format_type(seqtypid, NULL) FROM pg_sequence WHERE seqrelid = 'ser_t_id_seq'::regclass";
        $this->assertTrue($modify('id', ['type' => 'int8', 'auto_increment' => true])['auto_increment']);
        $this->assertSame('bigint', $d->fetchValue($sequenceType));
        $this->assertFalse($modify('id', ['type' => 'bigint', 'auto_increment' => false])['auto_increment']);
        $this->assertNull($d->fetchValue("SELECT to_regclass('ser_t_id_seq')"));
        $this->assertTrue($modify('n', ['type' => 'serial', 'auto_increment' => false])['auto_increment']);
        $d->dropTable('ser_t');
    }

    public function testDefinitionsKeepOptionsAndSkipAggregates(): void
    {
        $d = self::$d;
        $pdo = $d->pdo();
        $pdo->exec("CREATE VIEW opt_v WITH (security_barrier = true) AS SELECT 1 AS n WHERE true");
        $this->assertStringContainsString('WITH (security_barrier=true) AS', $d->createStatement('opt_v', 'view'));
        $pdo->exec($d->createStatement('opt_v', 'view'));

        $pdo->exec("CREATE FUNCTION mixed(text) RETURNS text LANGUAGE sql AS 'SELECT \$1'");
        $pdo->exec('CREATE AGGREGATE mixed(integer) (SFUNC = int4pl, STYPE = integer)');
        $pdo->exec("CREATE PROCEDURE mixed(boolean) LANGUAGE sql AS ''");
        $this->assertSame(1, substr_count($d->createStatement('mixed', 'function'), 'CREATE OR REPLACE'));
        $this->assertStringContainsString('CREATE OR REPLACE PROCEDURE', $d->createStatement('mixed', 'procedure'));

        $pdo->exec("CREATE FOREIGN DATA WRAPPER fdw_x; CREATE SERVER srv_x FOREIGN DATA WRAPPER fdw_x; CREATE FOREIGN TABLE far (i integer) SERVER srv_x OPTIONS (path 'it''s')");
        $ddl = $d->createStatement('far', 'table');
        $pdo->exec('DROP FOREIGN TABLE far');
        $pdo->exec($ddl);
        $this->assertSame($ddl, $d->createStatement('far', 'table'));
        $pdo->exec('DROP FOREIGN DATA WRAPPER fdw_x CASCADE; DROP ROUTINE mixed(text), mixed(boolean); DROP AGGREGATE mixed(integer); DROP VIEW opt_v');
    }

    public function testInvalidTypeIsRejected(): void
    {
        $this->expectException(ApiException::class);
        self::$d->buildAlterTable('books', ['add' => [['name' => 'x', 'type' => 'int; DROP TABLE books', 'default_kind' => 'none']]]);
    }

    public function testCopyRenameTruncateDrop(): void
    {
        $d = self::$d;
        $d->insertRow('authors', ['name' => 'Copy me']);
        $d->copyTable('authors', 'authors_copy', true);
        $this->assertGreaterThanOrEqual(1, (int) $d->pdo()->query('SELECT count(*) FROM authors_copy')->fetchColumn());
        $d->renameTable('authors_copy', 'authors_copy2');
        $d->truncateTable('authors_copy2');
        $this->assertSame('1', $d->insertRow('authors_copy2', ['name' => 'x'])['insert_id']);
        $m = $d->maintenance(['authors_copy2'], 'vacuum');
        $this->assertSame('OK', $m['rows'][0][3]);
        $d->dropTable('authors_copy2');
        $this->assertNotContains('authors_copy2', array_column($d->listTables(), 'name'));
    }

    public function testServerInformation(): void
    {
        $d = self::$d;
        $this->assertSame('PostgreSQL', $d->serverInfo()['name']);
        $this->assertNotEmpty($d->variables('work_mem'));
        $this->assertNotEmpty($d->status());
        $this->assertSame('id', $d->processes()['columns'][0]);
        $this->assertNotEmpty($d->collations());
        $this->assertArrayHasKey('JSON', $d->dataTypes());
        $this->assertArrayHasKey('keywords', $d->completionWords());
    }

    public function testUsers(): void
    {
        $d = self::$d;
        $role = 'ldb_it_' . bin2hex(random_bytes(3));
        $d->saveUser($role, null, 'secret', ['GRANT SELECT ON public.authors TO ' . $d->quoteIdentifier($role)], true);
        try {
            $this->assertContains($role, array_column($d->users(), 'user'));
            $grants = implode("\n", $d->userGrants($role, null));
            $this->assertStringContainsString('LOGIN', $grants);
            $this->assertStringContainsString('GRANT SELECT ON TABLE public.authors', $grants);
        } finally {
            $d->pdo()->exec('REVOKE ALL ON public.authors FROM ' . $d->quoteIdentifier($role));
            $d->dropUser($role, null);
        }
        $this->assertNotContains($role, array_column($d->users(), 'user'));
    }

    public function testOperatorsWithQuestionMarks(): void
    {
        $sql = <<<'SQL'
            SELECT '{"a":1}'::jsonb ? 'a', '{"a":1}'::jsonb ?| array['b'], '?', "?", $a$ '? $a$, E'\'?' -- it's ?
            /* /* */ ? */ FROM (SELECT 1 AS "?") x
            SQL;
        $this->assertSame(['true', 'false', '?', 1, " '? ", "'?"], self::$d->query($sql, 1)['rows'][0]);
        $this->assertTrue(self::$d->explain("SELECT '{}'::jsonb ? 'a'")['is_result_set']);
    }

    public function testArraysAndGeometricValues(): void
    {
        self::$d->query("CREATE TEMP TABLE shapes AS SELECT 1 AS id, point '(1,2)' AS place, ARRAY['red', 'blue'] AS tags, '\\x41'::bytea AS raw", 0);
        $row = self::$d->query('SELECT * FROM shapes', 1)['rows'][0];
        $this->assertSame([1, '(1,2)', '{red,blue}', ['$binary' => 'QQ==', 'length' => 1]], $row);
        $this->assertFalse(self::$d->isTextType('text[]'));
    }

    public function testCopyWithTheClientIsRefused(): void
    {
        foreach (['COPY t FROM STDIN', "COPY (SELECT 'x') TO STDOUT WITH (FORMAT csv)"] as $sql) {
            try {
                self::$d->query($sql, 1);
                $this->fail($sql);
            } catch (ApiException $e) {
                $this->assertSame('unsupported', $e->getErrorCode());
            }
        }
        $this->assertSame([[1]], self::$d->query('SELECT 1', 1)['rows']);
    }

    public function testExplainNeverChangesData(): void
    {
        $d = self::$d;
        $d->pdo()->exec('CREATE TABLE explained AS SELECT 1 AS id');
        $d->pdo()->exec('CREATE SEQUENCE explained_seq');
        $d->pdo()->exec("CREATE FUNCTION explained_next() RETURNS bigint LANGUAGE sql IMMUTABLE AS $$ SELECT nextval('explained_seq') $$");
        foreach ([
            'ANALYZE DELETE FROM explained', '(ANALYZE) DELETE FROM explained', '/**/ ANALYZE DELETE FROM explained',
            'EXPLAIN ANALYZE DELETE FROM explained', 'EXPLAIN /**/ ANALYZE DELETE FROM explained', "-- c\nEXPLAIN (ANALYZE) DELETE FROM explained",
            '/* /* */ EXPLAIN */ DELETE FROM explained', 'SELECT 1; DELETE FROM explained',
            "EXPLAIN ANALYZE SELECT nextval('explained_seq')", 'SELECT * FROM explained WHERE id = explained_next()',
        ] as $sql) {
            try {
                $d->explain($sql);
                $this->fail($sql);
            } catch (\PDOException $e) {
                $this->assertFalse($d->pdo()->inTransaction());
            }
        }
        $this->assertSame([[1, 'false']], $d->query('SELECT count(*), (SELECT is_called FROM explained_seq) FROM explained', 1)['rows']);
        foreach (['DELETE FROM explained', '(SELECT 1)', 'EXPLAIN ANALYZE SELECT 1', 'EXPLAIN (FORMAT json) SELECT 1'] as $sql) {
            $this->assertNotEmpty($d->explain($sql)['rows'], $sql);
        }
    }

    public function testTableBehindABareName(): void
    {
        $d = self::$d;
        $this->assertTrue($d->readsCurrentTable('books'));
        $d->pdo()->exec('BEGIN; CREATE LOCAL TEMPORARY TABLE books (id int)');
        $this->assertFalse($d->readsCurrentTable('books'));
        $d->pdo()->exec('ROLLBACK; BEGIN; CREATE SCHEMA other; CREATE TABLE other.books (id int); SET LOCAL search_path TO other, public');
        $this->assertFalse($d->readsCurrentTable('books'));
        $d->pdo()->exec('ROLLBACK');
    }
}
