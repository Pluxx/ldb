<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\ForeignKeyValues;
use Ldb\Db\SqlSrvDriver;
use Ldb\Export\SqlExporter;
use Ldb\Http\ApiException;
use Ldb\Sql\ScriptRunner;
use Ldb\Sql\SqlSplitter;
use Ldb\Insights\IndexHealth;
use PHPUnit\Framework\TestCase;

/**
 * Runs against a real SQL Server (2017+). Skipped unless these env vars are set (and pdo_sqlsrv is loaded):
 *   LDB_TEST_SQLSRV_DSN   e.g. "sqlsrv:Server=127.0.0.1,1433;TrustServerCertificate=yes"
 *   LDB_TEST_SQLSRV_USER  (needs CREATE DATABASE, e.g. sa)
 *   LDB_TEST_SQLSRV_PASS
 * A throwaway database "ldb_it_<random>" is created and dropped.
 */
final class SqlSrvDriverTest extends TestCase
{
    private static ?SqlSrvDriver $d = null;
    private static string $db = '';
    private static array $params = [];

    public static function setUpBeforeClass(): void
    {
        $dsn = getenv('LDB_TEST_SQLSRV_DSN');
        if (!$dsn || !(extension_loaded('pdo_sqlsrv') || extension_loaded('pdo_dblib'))) {
            return;
        }
        $parts = [];
        foreach (explode(';', (string) preg_replace('/^(sqlsrv|dblib):/', '', $dsn)) as $kv) {
            if (strpos($kv, '=') !== false) {
                [$k, $v] = explode('=', $kv, 2);
                $parts[strtolower(trim($k))] = trim($v);
            }
        }
        $server = $parts['server'] ?? ($parts['host'] ?? '127.0.0.1,1433');
        $server = str_replace(':', ',', $server);
        $host = $server;
        $port = 1433;
        if (preg_match('/^(.*?)[,:](\d+)$/', $server, $m)) {
            [$host, $port] = [$m[1], (int) $m[2]];
        }
        self::$params = [
            'driver' => 'sqlsrv',
            'host' => $host,
            'port' => $port,
            'user' => (string) getenv('LDB_TEST_SQLSRV_USER'),
            'password' => (string) getenv('LDB_TEST_SQLSRV_PASS'),
            'database' => null,
            // a "dblib:" DSN exercises the FreeTDS fallback instead of pdo_sqlsrv
            'options' => ['trust_server_certificate' => true] + (strpos($dsn, 'dblib:') === 0 ? ['pdo_driver' => 'dblib'] : []),
        ];
        $d = new SqlSrvDriver();
        $d->connect(self::$params);
        self::$db = 'ldb_it_' . bin2hex(random_bytes(4));
        $d->createDatabase(self::$db, 'Latin1_General_100_CI_AS_SC_UTF8');
        $d->select(self::$db, 'dbo');
        foreach ([self::authorsDefinition(), self::booksDefinition()] as $def) {
            foreach ($d->buildCreateTable($def) as $sql) {
                $d->pdo()->exec($sql);
            }
        }
        self::$d = $d;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$d !== null) {
            $d = new SqlSrvDriver();
            $d->connect(self::$params);
            self::$d = null; // close the connection to the test database
            gc_collect_cycles();
            $d->pdo()->exec('ALTER DATABASE [' . self::$db . '] SET SINGLE_USER WITH ROLLBACK IMMEDIATE');
            $d->dropDatabase(self::$db);
        }
    }

    protected function setUp(): void
    {
        if (self::$d === null) {
            $this->markTestSkipped('Set LDB_TEST_SQLSRV_DSN/USER/PASS (and load pdo_sqlsrv) to run SQL Server integration tests');
        }
    }

    /** serverInfo() carries the support policy (Ldb\Db\ServerVersion) consistent with serverVersion(). */
    public function testServerVersionSupport(): void
    {
        $d = self::$d;
        $info = $d->serverInfo();
        $flavor = 'sqlsrv';
        $this->assertSame($flavor, $info['version_flavor']);
        $this->assertSame(\Ldb\Db\ServerVersion::minimum($flavor), $info['min_version']);
        $this->assertMatchesRegularExpression('/^\d+(\.\d+)*$/', $d->serverVersion());
        $this->assertSame(\Ldb\Db\ServerVersion::isSupported($flavor, $d->serverVersion()), $info['version_supported']);
    }

    private static function authorsDefinition(): array
    {
        return [
            'name' => 'authors',
            'columns' => [
                ['name' => 'id', 'type' => 'int', 'auto_increment' => true, 'nullable' => false, 'default_kind' => 'none'],
                ['name' => 'name', 'type' => 'nvarchar', 'length' => '100', 'nullable' => false,
                    'default_kind' => 'value', 'default' => "O'Brien", 'comment' => 'Author name'],
                ['name' => 'bio', 'type' => 'nvarchar', 'length' => 'max', 'nullable' => true, 'default_kind' => 'none'],
                ['name' => 'born', 'type' => 'date', 'nullable' => true, 'default_kind' => 'none'],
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
                ['name' => 'id', 'type' => 'bigint', 'auto_increment' => true, 'nullable' => false, 'default_kind' => 'none'],
                ['name' => 'author_id', 'type' => 'int', 'nullable' => true, 'default_kind' => 'none'],
                ['name' => 'title', 'type' => 'nvarchar', 'length' => '200', 'nullable' => false, 'default_kind' => 'none'],
                ['name' => 'price', 'type' => 'decimal', 'length' => '10,2', 'nullable' => true, 'default_kind' => 'value', 'default' => '9.99'],
                ['name' => 'active', 'type' => 'bit', 'nullable' => false, 'default_kind' => 'value', 'default' => '1'],
                ['name' => 'created', 'type' => 'datetime2', 'length' => '0', 'nullable' => false, 'default_kind' => 'expression', 'default' => 'SYSDATETIME()'],
            ],
            'primary_key' => ['id'],
            'indexes' => [],
            'foreign_keys' => [['name' => 'books_author_fk', 'columns' => ['author_id'], 'ref_table' => 'authors',
                'ref_columns' => ['id'], 'on_delete' => 'SET NULL', 'on_update' => null]],
            'options' => [],
        ];
    }

    public function testSelectSetsDatabaseAndSchema(): void
    {
        $d = self::$d;
        $this->assertSame(self::$db, $d->currentDatabase());
        $this->assertSame('dbo', $d->currentSchema());
        $this->assertContains('dbo', $d->listSchemas());
        $this->assertContains(self::$db, array_column($d->listDatabases(), 'name'));
        $this->assertContains('authors', array_column($d->listTables(), 'name'));
    }

    public function testTableInfo(): void
    {
        $info = self::$d->tableInfo('authors');
        $cols = array_column($info['columns'], null, 'name');
        $this->assertTrue($cols['id']['auto_increment']);
        $this->assertTrue($cols['id']['primary']);
        $this->assertSame('nvarchar', $cols['name']['type']);
        $this->assertSame('100', $cols['name']['length']);
        $this->assertSame('value', $cols['name']['default_kind']);
        $this->assertSame("O'Brien", $cols['name']['default']);
        $this->assertSame('Author name', $cols['name']['comment']);
        $this->assertSame('max', $cols['bio']['length']);
        $this->assertSame('All authors', $info['options']['comment']);
        $this->assertSame('books', $info['referenced_by'][0]['table']);

        $books = self::$d->tableInfo('books');
        $this->assertSame('SET NULL', $books['foreign_keys'][0]['on_delete']);
        $this->assertSame(['id'], $books['indexes'][0]['columns']);
        $bc = array_column($books['columns'], null, 'name');
        $this->assertSame('bigint', $bc['id']['type']);
        $this->assertTrue($bc['id']['auto_increment']);
        $this->assertSame('10,2', $bc['price']['length']);
    }

    public function testRowEditingAndBrowse(): void
    {
        $d = self::$d;
        $r = $d->insertRow('authors', ['name' => '山田 太郎', 'bio' => 'こんにちは、世界 🎉']);
        $this->assertSame(1, $r['affected']);
        $this->assertNotNull($r['insert_id']);
        $aid = (int) $r['insert_id'];
        $d->insertRow('authors', ['name' => 'محمد الأحمد', 'bio' => 'مرحبا بالعالم']);
        $d->insertRow('books', ['author_id' => $aid, 'title' => 'Zed', 'price' => '5.50']);
        $d->insertRow('books', ['author_id' => $aid, 'title' => '日本語の本', 'active' => '0']);
        $d->insertRow('books', ['author_id' => $aid, 'title' => 'Alpha']);

        $b = $d->browse('books', ['page' => 1, 'per_page' => 2, 'order' => [['column' => 'title', 'dir' => 'asc']]]);
        $this->assertSame(3, $b['total']);
        $this->assertCount(2, $b['rows']);
        $this->assertSame('Alpha', $b['rows'][0][2]);
        $this->assertTrue($b['editable']);
        $p2 = $d->browse('books', ['page' => 2, 'per_page' => 2, 'order' => [['column' => 'title', 'dir' => 'asc']]]);
        $this->assertCount(1, $p2['rows']);
        $this->assertSame('日本語の本', $p2['rows'][0][2]);

        // default order (no ORDER BY given): must not fail for OFFSET/FETCH
        $this->assertCount(3, $d->browse('books', ['page' => 1, 'per_page' => 10])['rows']);

        $this->assertSame(1, $d->browse('books', ['search' => 'alp'])['total']);
        $this->assertSame(1, $d->browse('books', ['search' => '日本'])['total']);
        $this->assertSame(1, $d->browse('authors', ['search' => 'الأحمد'])['total']);
        $this->assertSame(1, $d->browse('books', ['filters' => [['column' => 'active', 'op' => '=', 'value' => '0']]])['total']);
        $this->assertSame(2, $d->browse('books', ['filters' => [['column' => 'price', 'op' => '>', 'value' => '6']]])['total']);
        $this->assertSame(1, $d->browse('books', ['filters' => [['column' => 'title', 'op' => 'LIKE', 'value' => '%ed']]])['total']);

        $id = $b['rows'][0][0];
        $this->assertSame(1, $d->updateRow('books', ['id' => $id], ['title' => 'Alpha 2 ✓']));
        $row = $d->browse('books', ['filters' => [['column' => 'id', 'op' => '=', 'value' => (string) $id]]]);
        $this->assertSame('Alpha 2 ✓', $row['rows'][0][2]);
        $this->assertSame(1, $d->deleteRows('books', [['id' => $id]]));

        $fk = (new ForeignKeyValues($d))->find('books', 'author_id', '山田');
        $this->assertSame('山田 太郎', $fk[0]['label']);
    }

    /** A number a column cannot hold is no match there, not an error. */
    public function testSearchNumbersOfAnySize(): void
    {
        $d = self::$d;
        $d->pdo()->exec('CREATE TABLE dbo.kinds (id int PRIMARY KEY, tiny tinyint, flag bit, amount decimal(6,2), cost money, small smallmoney, ratio float, single real, rv rowversion, twice AS (id * 2));
            INSERT INTO dbo.kinds (id, tiny, flag, amount, cost, small, ratio, single) VALUES (1, 5, 1, 1.5, 1.5, 1.5, 1.5, 1.5), (2, 7, 0, 7, 7, 7, 7, 7)');
        foreach (['5' => [1], '1.5' => [1], '99999999999' => [], '123456789012345678.5' => [], '1e999' => [], '1e2' => [], '-5' => [], '7' => [2]] as $term => $ids) {
            $this->assertSame($ids, array_column($d->browse('kinds', ['search' => (string) $term])['rows'], 0), (string) $term);
        }
        $readOnly = array_column($d->browse('kinds', [])['columns'], 'read_only', 'name');
        $this->assertSame(['rv', 'twice'], array_keys(array_filter($readOnly)));
        $d->dropTable('kinds');
    }

    public function testNextIdentityValueInTheTableList(): void
    {
        $d = self::$d;
        $d->pdo()->exec('CREATE TABLE counted (id int IDENTITY(1, 5) PRIMARY KEY, x int)');
        $next = static fn(): int => array_column($d->listTables(), 'auto_increment', 'name')['counted'];
        $this->assertSame(1, $next(), 'no row yet: the first value is the seed itself');
        $d->insertRow('counted', ['x' => 1]);
        $this->assertSame(6, $next());
        $this->assertSame('6', $d->insertRow('counted', ['x' => 1])['insert_id']);
        $d->dropTable('counted');
    }

    /** Also with pdo_dblib, which hides the message of a write that shares its batch. */
    public function testFailedInsertSaysWhy(): void
    {
        $d = self::$d;
        $d->pdo()->exec('CREATE TABLE strict_rows (id int IDENTITY PRIMARY KEY, x int NOT NULL)');
        $this->assertSame(['affected' => 1, 'insert_id' => '7'], $d->insertRow('strict_rows', ['id' => '7', 'x' => 1]));
        foreach (['PRIMARY KEY' => ['id' => '7', 'x' => 1], 'NULL' => ['x' => null]] as $reason => $values) {
            try {
                $d->insertRow('strict_rows', $values);
                $this->fail('accepted: ' . $reason);
            } catch (\PDOException $e) {
                $this->assertStringContainsString($reason, $e->getMessage());
            }
        }
        $this->assertSame('9', $d->insertRow('strict_rows', ['x' => 1])['insert_id'], 'IDENTITY_INSERT is off again');
        $d->dropTable('strict_rows');
    }

    public function testDefaultsWithParenthesesInText(): void
    {
        $d = self::$d;
        $d->pdo()->exec("CREATE TABLE brackets (a varchar(9) DEFAULT ')', b varchar(9) DEFAULT '(', [c)] int, d AS ([c)] + 1), e int DEFAULT ((1) + (2)))");
        $columns = array_column($d->tableInfo('brackets')['columns'], null, 'name');
        $this->assertSame(['value', ')'], [$columns['a']['default_kind'], $columns['a']['default']]);
        $this->assertSame(['value', '('], [$columns['b']['default_kind'], $columns['b']['default']]);
        $this->assertSame('[c)]+(1)', $columns['d']['generated']);
        $this->assertSame('(1)+(2)', $columns['e']['default']);
        $d->dropTable('brackets');
    }

    public function testQueryAndExplain(): void
    {
        $d = self::$d;
        $q = $d->query('SELECT n FROM (VALUES (1),(2),(3),(4),(5)) AS t(n)', 3);
        $this->assertTrue($q['is_result_set']);
        $this->assertCount(3, $q['rows']);
        $this->assertTrue($q['truncated']);

        $u = $d->query("UPDATE authors SET bio = N'x' WHERE 1 = 1", 100);
        $this->assertFalse($u['is_result_set']);
        $this->assertGreaterThanOrEqual(2, $u['affected']);

        $u = $d->query("SELECT N'日本語' AS j, CAST(1 AS bit) AS b, CAST(1.50 AS decimal(5,2)) AS d", 10);
        $this->assertSame('日本語', $u['rows'][0][0]);

        $e = $d->explain('SELECT * FROM books');
        $this->assertTrue($e['is_result_set']);
        $this->assertNotEmpty($e['rows']);
        // the session must be usable (SHOWPLAN off) afterwards
        $this->assertTrue($d->query('SELECT 1 AS one', 10)['is_result_set']);
    }

    public function testCreateStatementReplays(): void
    {
        $d = self::$d;
        $ddl = $d->createStatement('authors');
        $this->assertStringContainsString('IDENTITY(1,1)', $ddl);
        $this->assertStringContainsString('MS_Description', $ddl);
        $d->pdo()->exec('CREATE SCHEMA replay');
        $d->select(self::$db, 'replay');
        $sql = str_replace('[dbo]', '[replay]', $ddl);
        $sql = str_replace(['authors_name_uq', "N'dbo'"], ['authors_name_uq2', "N'replay'"], $sql);
        foreach (array_filter(array_map('trim', explode(";\n", $sql))) as $stmt) {
            $d->pdo()->exec(rtrim($stmt, ';'));
        }
        $this->assertSame('All authors', $d->tableInfo('authors')['options']['comment']);
        $d->select(self::$db, 'dbo');
    }

    public function testCreateStatementKeepsCommentsOfComputedColumns(): void
    {
        $d = self::$d;
        $d->pdo()->exec('CREATE TABLE dbo.computed_note (a int NOT NULL, twice AS (a * 2))');
        $d->pdo()->exec("EXEC sys.sp_addextendedproperty @name = N'MS_Description', @value = N'Double of a', @level0type = N'SCHEMA', @level0name = N'dbo', "
            . "@level1type = N'TABLE', @level1name = N'computed_note', @level2type = N'COLUMN', @level2name = N'twice'");
        $ddl = $d->createStatement('computed_note');
        $d->pdo()->exec('DROP TABLE dbo.computed_note');
        foreach (array_filter(array_map('trim', explode(";\n", $ddl))) as $stmt) {
            $d->pdo()->exec(rtrim($stmt, ';'));
        }
        $columns = array_column($d->tableInfo('computed_note')['columns'], 'comment', 'name');
        $this->assertSame('Double of a', $columns['twice']);
        $d->dropTable('computed_note');
    }

    public function testAlterTable(): void
    {
        $d = self::$d;
        $sqls = $d->buildAlterTable('books', [
            'add' => [['name' => 'pages', 'type' => 'int', 'nullable' => false, 'default_kind' => 'value', 'default' => '0']],
            'modify' => [['column' => 'title', 'definition' => ['name' => 'book_title', 'type' => 'nvarchar',
                'length' => '300', 'nullable' => true, 'default_kind' => 'none', 'comment' => 'Title']]],
            'add_index' => [['name' => 'books_pages_idx', 'columns' => ['pages'], 'unique' => false]],
            'options' => ['comment' => 'Books'],
        ]);
        foreach ($sqls as $s) {
            $d->pdo()->exec($s);
        }
        $info = $d->tableInfo('books');
        $cols = array_column($info['columns'], null, 'name');
        $this->assertArrayHasKey('book_title', $cols);
        $this->assertArrayNotHasKey('title', $cols);
        $this->assertTrue($cols['book_title']['nullable']);
        $this->assertSame('300', $cols['book_title']['length']);
        $this->assertSame('Title', $cols['book_title']['comment']);
        $this->assertSame('0', $cols['pages']['default']);
        $this->assertContains('books_pages_idx', array_column($info['indexes'], 'name'));
        $this->assertSame('Books', $info['options']['comment']);

        // drop column with default + index, drop and re-add FK
        foreach ($d->buildAlterTable('books', [
            'drop_index' => ['books_pages_idx'],
            'drop' => ['pages'],
            'drop_fk' => ['books_author_fk'],
        ]) as $s) {
            $d->pdo()->exec($s);
        }
        $info = $d->tableInfo('books');
        $this->assertArrayNotHasKey('pages', array_column($info['columns'], null, 'name'));
        $this->assertSame([], $info['foreign_keys']);
        foreach ($d->buildAlterTable('books', [
            'add_fk' => [['name' => 'books_author_fk2', 'columns' => ['author_id'], 'ref_table' => 'authors',
                'ref_columns' => ['id'], 'on_delete' => 'CASCADE', 'on_update' => null]],
        ]) as $s) {
            $d->pdo()->exec($s);
        }
        $this->assertSame('CASCADE', $d->tableInfo('books')['foreign_keys'][0]['on_delete']);
    }

    /** Two-factor authentication relies on it. */
    public function testLoginNameIsTheOneOfTheServer(): void
    {
        $params = (array) SqlSrvServer::params(null);
        foreach ([strtoupper($params['user']), $params['user'] . ' '] as $typed) {
            $d = new SqlSrvDriver();
            $d->connect(['user' => $typed] + $params);
            $this->assertSame(self::$d->loginAccount(), $d->loginAccount());
        }
    }

    public function testAlterIdentityDefaultAndComputedColumns(): void
    {
        $d = self::$d;
        $d->pdo()->exec("CREATE TABLE alter_me (id int IDENTITY(1,5) PRIMARY KEY, n varchar(10) NOT NULL CONSTRAINT DF_n DEFAULT 'x', "
            . 'b int, c AS (b * 2) PERSISTED, rv rowversion)');
        $modify = static function (string $column, array $changes) use ($d): array {
            $columns = array_column($d->tableInfo('alter_me')['columns'], null, 'name');
            $sqls = $d->buildAlterTable('alter_me', ['modify' => [['column' => $column, 'definition' => $changes + $columns[$column]]]]);
            foreach ($sqls as $sql) {
                $d->query($sql, 0);
            }
            return $sqls;
        };
        foreach (['id', 'n', 'c', 'rv'] as $column) {
            $this->assertSame([], $modify($column, []), $column . ' unchanged');
            $this->assertCount(1, $modify($column, ['comment' => 'About ' . $column]), 'only the comment');
        }
        $modify('id', ['name' => 'key']);
        $modify('n', ['type' => 'nvarchar', 'length' => '20', 'nullable' => true]);
        $modify('c', ['name' => 'twice']);

        $columns = array_column($d->tableInfo('alter_me')['columns'], null, 'name');
        $this->assertTrue($columns['key']['auto_increment']);
        $this->assertSame(['nvarchar(20)', true, 'x'], [$columns['n']['full_type'], $columns['n']['nullable'], $columns['n']['default']]);
        $this->assertSame(['AS ([b]*(2)) PERSISTED', 'About c'], [$columns['twice']['extra'], $columns['twice']['comment']]);
        $this->assertStringContainsString('CONSTRAINT [DF_n] DEFAULT', $d->createStatement('alter_me'));
        $modify('twice', ['nullable' => false]);
        $this->assertStringContainsString('PERSISTED NOT NULL', $d->createStatement('alter_me'));
        $modify('twice', ['extra' => 'AS ([b]*(2))']);
        $this->assertSame('AS ([b]*(2))', array_column($d->tableInfo('alter_me')['columns'], 'extra', 'name')['twice'], 'no longer PERSISTED');

        // the next identity value, for a table without and with rows
        foreach ([100, 200] as $next) {
            $d->pdo()->exec($d->buildAlterTable('alter_me', ['options' => ['auto_increment' => $next]])[0]);
            $this->assertSame($next, $d->tableInfo('alter_me')['options']['auto_increment']);
            $this->assertSame((string) $next, $d->insertRow('alter_me', ['n' => 'a'])['insert_id']);
        }
        $d->dropTable('alter_me');
    }

    public function testSpecialCharactersInNames(): void
    {
        $d = self::$d;
        $table = "a.b]c'd\"e";
        $d->pdo()->exec('CREATE TABLE ' . $d->quoteTable($table) . ' (' . $d->quoteIdentifier("x.y]z'") . ' int IDENTITY)');
        $this->assertSame('OK', $d->maintenance([$table], 'check')['rows'][0][3]);
        $d->renameTable($table, $table . '2');
        foreach ($d->buildAlterTable($table . '2', [
            'modify' => [['column' => "x.y]z'", 'definition' => ['name' => 'n.[e]w', 'type' => 'int', 'auto_increment' => true]]],
            'options' => ['auto_increment' => 7],
        ]) as $sql) {
            $d->query($sql, 0);
        }
        $info = $d->tableInfo($table . '2');
        $this->assertSame(['n.[e]w', 7], [$info['columns'][0]['name'], $info['options']['auto_increment']]);
        $d->dropTable($table . '2');
    }

    public function testChangesAreAllOrNothing(): void
    {
        $d = self::$d;
        $d->pdo()->exec("CREATE TABLE whole (a int NOT NULL CONSTRAINT df_whole_a DEFAULT 5, b int NOT NULL, c AS (b * 2) PERSISTED NOT NULL, CONSTRAINT ck_whole CHECK (a > 0))");
        $this->assertStringContainsString('PERSISTED NOT NULL', $d->createStatement('whole'));
        $apply = static function (array $spec) use ($d): void {
            foreach ($d->buildAlterTable('whole', $spec) as $sql) {
                $d->exec($sql);
            }
        };
        foreach ([
            ['drop' => ['a']],
            ['modify' => [['column' => 'a', 'definition' => ['name' => 'b', 'type' => 'int', 'nullable' => false, 'default_kind' => 'value', 'default' => '6']]]],
        ] as $spec) {
            try {
                $apply($spec);
                $this->fail('The check constraint or the taken name must stop this');
            } catch (\PDOException $e) {
                if ($d->pdo()->inTransaction() || (int) $d->fetchValue('SELECT @@TRANCOUNT') > 0) {
                    $d->exec('ROLLBACK');
                }
            }
            $d->forgetTableInfo();
            $this->assertSame('5', (string) array_column($d->tableInfo('whole')['columns'], 'default', 'name')['a']);
        }
        $d->pdo()->exec('CREATE TABLE whole_p (id int PRIMARY KEY)');
        $apply(['add_fk' => [['name' => 'fk_whole', 'columns' => ['b'], 'ref_table' => 'whole_p', 'ref_columns' => ['id'], 'on_delete' => 'RESTRICT', 'on_update' => 'RESTRICT']]]);
        $this->assertSame('NO ACTION', $d->tableInfo('whole')['foreign_keys'][0]['on_delete']);
        $d->dropTable('whole');
        $d->dropTable('whole_p');
    }

    /** Statements are sent one by one, except those that share a variable. */
    public function testScriptWithTransactionAndVariables(): void
    {
        $d = self::$d;
        $run = static function (string $sql) use ($d): array {
            return (new ScriptRunner($d))->run((new SqlSplitter('sqlsrv'))->split($sql))['results'];
        };
        $results = $run('CREATE TABLE #tx (n int); BEGIN TRAN; INSERT INTO #tx VALUES (1); INSERT INTO #tx VALUES (2); COMMIT;'
            . ' BEGIN TRAN; DELETE FROM #tx; ROLLBACK;'
            . ' DECLARE @n int = 1; SET @n += 1; IF @n = 1 SELECT 0; ELSE SELECT n FROM #tx WHERE n = @n; SELECT @@TRANCOUNT, COUNT(*) FROM #tx');
        $this->assertSame([], array_filter(array_column($results, 'error')));
        $this->assertSame([1, 2], [$results[2]['affected'], $results[6]['affected']]);
        $this->assertCount(10, $results);
        $this->assertEquals([[2]], $results[8]['rows']);
        $this->assertEquals([[0, 2]], $results[9]['rows']);

        $results = $run('BEGIN TRAN; INSERT INTO #tx VALUES (3); SELECT * FROM missing_table; COMMIT');
        $this->assertCount(3, $results, 'stops at the error');
        $this->assertStringContainsString('missing_table', $results[2]['error']);
        $this->assertSame(2, (int) $d->fetchValue('SELECT COUNT(*) FROM #tx'), 'the error rolled the transaction back');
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
        $this->assertGreaterThanOrEqual(1, (int) $d->pdo()->query('SELECT COUNT(*) FROM authors_copy')->fetchColumn());
        $this->assertTrue(array_column($d->tableInfo('authors_copy')['columns'], null, 'name')['id']['primary']);
        $d->renameTable('authors_copy', 'authors_copy2');
        $this->assertContains('authors_copy2', array_column($d->listTables(), 'name'));
        $d->truncateTable('authors_copy2');
        $this->assertSame(0, (int) $d->pdo()->query('SELECT COUNT(*) FROM authors_copy2')->fetchColumn());
        $m = $d->maintenance(['authors_copy2'], 'analyze');
        $this->assertSame('OK', $m['rows'][0][3]);
        $d->dropTable('authors_copy2');
        $this->assertNotContains('authors_copy2', array_column($d->listTables(), 'name'));
    }

    public function testViewsRoutinesTriggers(): void
    {
        $d = self::$d;
        $d->pdo()->exec('CREATE VIEW v_books AS SELECT id, author_id FROM dbo.books');
        $d->pdo()->exec('CREATE FUNCTION dbo.fn_one() RETURNS int AS BEGIN RETURN 1; END');
        $d->pdo()->exec('CREATE TRIGGER dbo.trg_authors ON dbo.authors AFTER INSERT AS BEGIN SET NOCOUNT ON; END');
        $tables = array_column($d->listTables(), 'type', 'name');
        $this->assertSame('view', $tables['v_books']);
        $this->assertContains('fn_one', array_column($d->listRoutines(), 'name'));
        $this->assertContains('trg_authors', array_column($d->listTriggers(), 'name'));
        $this->assertStringContainsString('CREATE VIEW', $d->createStatement('v_books', 'view'));
        $d->pdo()->exec('DROP TRIGGER dbo.trg_authors');
    }

    public function testServerInformation(): void
    {
        $d = self::$d;
        $this->assertSame('SQL Server', $d->serverInfo()['name']);
        $this->assertSame('sqlsrv', $d->serverInfo()['driver']); // frontend profile key
        $this->assertNotEmpty($d->variables('version'));
        $this->assertNotEmpty($d->status());
        $this->assertSame('id', $d->processes()['columns'][0]);
        $this->assertNotEmpty($d->processes()['rows']);
        $this->assertNotEmpty($d->collations());
        $this->assertNotEmpty($d->dataTypes());
        $this->assertArrayHasKey('keywords', $d->completionWords());
    }

    public function testUsers(): void
    {
        $d = self::$d;
        $login = 'ldb_it_' . bin2hex(random_bytes(3));
        $d->saveUser($login, null, 'Secr3t!Passw0rd', [], true);
        try {
            $this->assertContains($login, array_column($d->users(), 'user'));
            $this->assertIsArray($d->userGrants($login, null));
        } finally {
            $d->dropUser($login, null);
        }
        $this->assertNotContains($login, array_column($d->users(), 'user'));
    }

    /** A statement without its target would mean the whole database, a column REVOKE is no GRANT. */
    public function testGrantsKeepTheirTarget(): void
    {
        $d = self::$d;
        $login = 'ldb_it_' . bin2hex(random_bytes(3));
        $d->saveUser($login, null, 'Secr3t!Passw0rd', [
            'CREATE ROLE it_role', 'CREATE TYPE it_type FROM int', "CREATE SYMMETRIC KEY it_key WITH ALGORITHM = AES_256 ENCRYPTION BY PASSWORD = 'Secr3t!Passw0rd'",
            "GRANT CONTROL ON ROLE::it_role TO $login", "GRANT REFERENCES ON TYPE::dbo.it_type TO $login", "GRANT CONTROL ON SYMMETRIC KEY::it_key TO $login",
            "GRANT SELECT ON authors TO $login", "REVOKE SELECT ON authors (bio) FROM $login",
        ], true);
        try {
            $grants = $d->userGrants($login, null);
            $this->assertContains("GRANT CONTROL ON ROLE::[it_role] TO [$login];", $grants);
            $this->assertContains("GRANT REFERENCES ON TYPE::[dbo].[it_type] TO [$login];", $grants);
            $this->assertContains("REVOKE SELECT ([bio]) ON [dbo].[authors] FROM [$login];", $grants);
            $this->assertNotContains("GRANT CONTROL TO [$login];", $grants);
            $this->assertCount(1, preg_grep('/^-- GRANT CONTROL on symmetric_keys #\d+;$/', $grants));
        } finally {
            $d->dropUser($login, null);
            $d->pdo()->exec('DROP SYMMETRIC KEY it_key; DROP TYPE it_type; DROP ROLE it_role');
        }
    }

    public function testSqlExportOrdersByForeignKeysAndUsesNationalLiterals(): void
    {
        $d = self::$d;
        $d->insertRow('authors', ['name' => 'Export 山田']);
        $out = fopen('php://temp', 'w+');
        (new SqlExporter($d, ['structure' => true, 'data' => true]))->export(['books', 'authors'], $out);
        rewind($out);
        $sql = (string) stream_get_contents($out);
        $this->assertLessThan(strpos($sql, 'CREATE TABLE [dbo].[books]'), strpos($sql, 'CREATE TABLE [dbo].[authors]'));
        $this->assertStringContainsString("N'Export 山田'", $sql);
        $this->assertStringNotContainsString('GO;', $sql);
    }

    public function testBatchWithSeveralResultSetsAndLaterErrors(): void
    {
        $d = self::$d;
        $r = $d->query('SELECT 1 AS a; SELECT 2 AS b, 3 AS c', 10);
        $this->assertTrue($r['is_result_set']);
        $this->assertCount(1, $r['more_results']);
        $this->assertSame('b', $r['more_results'][0]['columns'][0]['name']);

        // row-count sets between SELECTs are not reported
        $r = $d->query('SET NOCOUNT OFF; CREATE TABLE #t (x int); INSERT INTO #t VALUES (1),(2); SELECT x FROM #t; SELECT 9 AS z', 10);
        $this->assertSame('x', $r['columns'][0]['name']);
        $this->assertCount(1, $r['more_results']);
        $this->assertTrue($r['more_results'][0]['is_result_set']);

        // row counts only: summed
        $r = $d->query('CREATE TABLE #u (x int); INSERT INTO #u VALUES (1),(2); INSERT INTO #u VALUES (3)', 10);
        $this->assertFalse($r['is_result_set']);
        $this->assertSame(3, $r['affected']);

        // error in a later statement must surface (pdo_sqlsrv; pdo_dblib drops errors raised while
        // rows are streamed, e.g. a division by zero in the SELECT list: a FreeTDS fallback limitation)
        if (strpos((string) getenv('LDB_TEST_SQLSRV_DSN'), 'dblib:') === 0) {
            return;
        }
        $this->expectException(\PDOException::class);
        try {
            $d->query('SELECT 1 AS a; SELECT 1/0 AS b', 10);
        } finally {
            $this->assertSame(1, (int) $d->query('SELECT 1 AS one', 10)['rows'][0][0]);
        }
    }

    /** Database insights: index catalog, usage statistics and index health with dialect-correct DROP statements. */
    public function testIndexHealth(): void
    {
        $pdo = self::$d->pdo();
        $pdo->exec('CREATE TABLE dbo.ins_parent (id int NOT NULL CONSTRAINT PK_ins_parent PRIMARY KEY, code nvarchar(20) NULL CONSTRAINT UQ_ins_code UNIQUE)');
        $pdo->exec('CREATE TABLE dbo.ins_child (id int NOT NULL CONSTRAINT PK_ins_child PRIMARY KEY, parent_id int NULL CONSTRAINT FK_ins_child_parent REFERENCES dbo.ins_parent (id), a int NULL, b int NULL, c int NULL)');
        $pdo->exec('CREATE INDEX IX_ins_a ON dbo.ins_child (a)');
        $pdo->exec('CREATE INDEX IX_ins_a_b ON dbo.ins_child (a, b) INCLUDE (c)');
        $pdo->exec('CREATE INDEX IX_ins_a_dup ON dbo.ins_child (a)');
        $pdo->exec('CREATE UNIQUE INDEX UX_ins_code ON dbo.ins_parent (code) WHERE code IS NOT NULL');
        $pdo->exec('CREATE TABLE dbo.ins_nopk (x int NULL)');
        try {
            $d = self::$d;
            $this->assertTrue($d->capabilities()['index_usage']);
            $catalog = array_column($d->indexCatalog(), null, 'name');
            $child = array_column($catalog['ins_child']['indexes'], null, 'name');
            $this->assertTrue($child['PK_ins_child']['primary']);
            $this->assertSame(['a', 'b'], $child['IX_ins_a_b']['columns']);
            $this->assertSame(['c'], $child['IX_ins_a_b']['include']);
            $this->assertSame('NONCLUSTERED', $child['IX_ins_a']['type']);
            $this->assertNotNull(array_column($catalog['ins_parent']['indexes'], null, 'name')['UX_ins_code']['predicate']);

            $usage = $d->indexUsage();
            $this->assertSame(['available', 'reason', 'source', 'since', 'resets_on_restart', 'rows'], array_keys($usage));
            $h = IndexHealth::analyze($d->indexCatalog(), $usage, 'sqlsrv', fn(string $n): string => $d->quoteIdentifier($n), 'dbo');
            $this->assertSame(['IX_ins_a_dup'], array_column($h['duplicates'], 'index'));
            $this->assertSame('DROP INDEX [IX_ins_a_dup] ON [dbo].[ins_child];', $h['duplicates'][0]['drop_sql']);
            $this->assertSame(['IX_ins_a'], array_column($h['redundant'], 'index'));
            $this->assertContains('ins_nopk', array_column($h['no_primary_key'], 'table'));
            $this->assertContains('FK_ins_child_parent', array_column($h['unindexed_foreign_keys'], 'name'));
            if ($usage['available']) {
                $this->assertTrue($h['unused']['resets_on_restart']);
                $this->assertNotContains('PK_ins_child', array_column($h['unused']['items'], 'index'));
            }
            $pdo->exec((string) $h['duplicates'][0]['drop_sql']);
            $pdo->exec((string) $h['redundant'][0]['drop_sql']);
            $after = IndexHealth::analyze($d->indexCatalog(), $usage, 'sqlsrv', fn(string $n): string => $d->quoteIdentifier($n), 'dbo');
            $this->assertNotContains('ins_child', array_column($after['duplicates'], 'table'));
        } finally {
            $pdo->exec('DROP TABLE dbo.ins_child');
            $pdo->exec('DROP TABLE dbo.ins_parent');
            $pdo->exec('DROP TABLE dbo.ins_nopk');
        }
    }

    public function testExplainNeverChangesData(): void
    {
        $d = self::$d;
        $d->pdo()->exec('CREATE TABLE explained (id int); INSERT INTO explained VALUES (1)');
        foreach (["SELECT 1\nDELETE FROM explained", "EXEC('SET SHOWPLAN_TEXT OFF'); DELETE FROM explained", "SET SHOWPLAN_TEXT OFF\nDELETE FROM explained"] as $sql) {
            try {
                $d->explain($sql);
            } catch (\PDOException $e) {
                $this->assertStringContainsString('SHOWPLAN', $e->getMessage());
            }
        }
        $this->assertSame(1, (int) $d->fetchValue('SELECT COUNT(*) FROM explained'));
    }

    public function testTableBehindABareName(): void
    {
        $d = self::$d;
        $this->assertTrue($d->readsCurrentTable('books'));
        $d->pdo()->exec('CREATE SCHEMA bare');
        $d->pdo()->exec('CREATE TABLE bare.books (id int PRIMARY KEY)');
        try {
            $d->select(self::$db, 'bare');
            $this->assertFalse($d->readsCurrentTable('books'), 'the server reads dbo.books');
            $d->select(self::$db, 'dbo');
            $d->pdo()->exec('USE master');
            $this->assertFalse($d->readsCurrentTable('books'));
        } finally {
            $d->pdo()->exec('USE ' . $d->quoteIdentifier(self::$db));
            $d->select(self::$db, 'dbo');
            $d->pdo()->exec('DROP TABLE bare.books; DROP SCHEMA bare');
        }
    }

    public function testErrorAfterAProcedureCallStopsTheBatch(): void
    {
        $d = self::$d;
        $d->pdo()->exec('CREATE TABLE after_call (id int)');
        $res = (new ScriptRunner($d))->run(["EXEC sp_executesql N'SELECT 1'\nINSERT INTO after_call VALUES (1/0)\nINSERT INTO after_call VALUES (2);"]);
        $this->assertNotNull(end($res['results'])['error']);
        $this->assertSame(0, (int) $d->fetchValue('SELECT COUNT(*) FROM after_call'));
        $d->pdo()->exec('DROP TABLE after_call');
    }
}
