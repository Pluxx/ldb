<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\MySqlDriver;
use Ldb\Http\ApiException;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Database settings (db.info / db.alter / db.copy) against MySQL-family servers. Env prefix per
 * subclass (<PREFIX>_DSN / _USER / _PASS, see MySqlDriverTestCase). Every test works on its own
 * throwaway databases "ldb_ds_<random>[_copy|_moved]" and drops them again.
 */
abstract class MySqlDatabaseSettingsTestCase extends TestCase
{
    private ?MySqlDriver $d = null;
    private string $db = '';
    /** @var array<string,mixed> connect() parameters */
    private array $login = [];
    /** @var string[] */
    private array $cleanup = [];

    abstract protected static function envPrefix(): string;

    protected function setUp(): void
    {
        $dsn = getenv(static::envPrefix() . '_DSN');
        if (!$dsn || !extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('Set ' . static::envPrefix() . '_DSN/USER/PASS to run these integration tests');
        }
        $parts = [];
        foreach (explode(';', (string) preg_replace('/^mysql:/', '', (string) $dsn)) as $kv) {
            if (strpos($kv, '=') !== false) {
                [$k, $v] = explode('=', $kv, 2);
                $parts[strtolower(trim($k))] = trim($v);
            }
        }
        $this->login = [
            'driver' => 'mysql',
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => (int) ($parts['port'] ?? 3306),
            'user' => (string) getenv(static::envPrefix() . '_USER'),
            'password' => (string) getenv(static::envPrefix() . '_PASS'),
            'database' => null,
            'options' => [],
        ];
        $this->d = $this->connectAs($this->login['user'], $this->login['password']);
        $this->db = 'ldb_ds_' . bin2hex(random_bytes(4));
        $this->cleanup = [$this->db, $this->db . '_copy', $this->db . '_moved'];
        $this->d->createDatabase($this->db, 'utf8mb4_unicode_ci');
        $q = '`' . $this->db . '`';
        $pdo = $this->d->pdo();
        $pdo->exec("CREATE TABLE $q.authors (id INT PRIMARY KEY AUTO_INCREMENT, name VARCHAR(50) NOT NULL, code VARCHAR(10) COLLATE utf8mb4_bin) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE $q.books (id INT PRIMARY KEY AUTO_INCREMENT, author_id INT, title VARCHAR(100), title_len INT AS (CHAR_LENGTH(title)) VIRTUAL,
            CONSTRAINT fk_b_a FOREIGN KEY (author_id) REFERENCES authors (id) ON DELETE CASCADE) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE $q.legacy (id INT PRIMARY KEY, note VARCHAR(20)) CHARACTER SET latin1 COLLATE latin1_swedish_ci");
        $pdo->exec("INSERT INTO $q.authors (name, code) VALUES ('Ann', 'A'), ('Bob', 'B')");
        $pdo->exec("INSERT INTO $q.books (author_id, title) VALUES (1, 'Ännchen'), (1, 'Zwei'), (2, '日本語')");
        $pdo->exec("INSERT INTO $q.legacy VALUES (1, 'x')");
        $pdo->exec("CREATE VIEW $q.v_books AS SELECT b.title, a.name FROM $q.books b JOIN $q.authors a ON a.id = b.author_id");
        $pdo->exec("CREATE VIEW $q.v_count AS SELECT COUNT(*) AS n FROM $q.v_books");
        $pdo->exec("CREATE FUNCTION $q.twice(x INT) RETURNS INT DETERMINISTIC RETURN x * 2");
        $pdo->exec("CREATE TRIGGER $q.trg_books BEFORE INSERT ON $q.books FOR EACH ROW SET NEW.title = TRIM(NEW.title)");
    }

    private function connectAs(string $user, string $password): MySqlDriver
    {
        $driver = new MySqlDriver();
        $driver->connect(['user' => $user, 'password' => $password] + $this->login);
        return $driver;
    }

    protected function tearDown(): void
    {
        if ($this->d !== null) {
            foreach ($this->cleanup as $db) {
                $this->d->pdo()->exec('DROP DATABASE IF EXISTS `' . $db . '`');
            }
            $this->d = null;
        }
    }

    private function value(string $sql, array $params = [])
    {
        $st = $this->d->pdo()->prepare($sql);
        $st->execute($params);
        $v = $st->fetchColumn();
        $st->closeCursor();
        return $v;
    }

    public function testInfoReportsDefaultsAndDifferingTables(): void
    {
        $info = $this->d->databaseInfo($this->db);
        $this->assertSame('utf8mb4', $info['settings']['charset']);
        $this->assertSame('utf8mb4_unicode_ci', $info['settings']['collation']);
        $this->assertSame(3, $info['table_count']);
        $this->assertSame(2, $info['view_count']);
        $byName = array_column($info['tables'], null, 'name');
        $this->assertTrue($byName['legacy']['differs']);
        $this->assertTrue($byName['authors']['differs'], 'utf8mb4_bin column differs from the default');
        $this->assertSame(1, $byName['authors']['columns_differing']);
        $this->assertFalse($byName['books']['differs']);
        $this->assertSame('view', $byName['v_books']['type']);
        $this->assertSame(1, $info['objects']['routines']);
        $this->assertSame(1, $info['objects']['triggers']);
        $this->expectException(ApiException::class);
        $this->d->databaseInfo($this->db . '_missing');
    }

    public function testChangeDefaultCollationAndConvertTables(): void
    {
        $changes = ['charset' => 'utf8mb4', 'collation' => 'utf8mb4_general_ci', 'convert_tables' => true];
        $plan = $this->d->buildAlterDatabase($this->db, $changes);
        $this->assertCount(4, $plan['sql'], 'ALTER DATABASE + 3 base tables (views skipped)');
        $this->assertSame(['convert_rewrites_tables'], $plan['warnings']);
        $this->assertSame('utf8mb4_unicode_ci', $this->value('SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$this->db]), 'plan does not execute');

        $this->d->alterDatabase($this->db, $changes);
        $this->assertSame('utf8mb4_general_ci', $this->value('SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$this->db]));
        $this->assertSame('0', (string) $this->value(
            "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_TYPE = 'BASE TABLE' AND TABLE_COLLATION <> 'utf8mb4_general_ci'",
            [$this->db],
        ));
        $this->assertSame('0', (string) $this->value(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND COLLATION_NAME IS NOT NULL AND COLLATION_NAME <> 'utf8mb4_general_ci'",
            [$this->db],
        ));
        $this->assertSame('x', $this->value('SELECT note FROM `' . $this->db . '`.legacy WHERE id = 1'));
        $info = $this->d->databaseInfo($this->db);
        $this->assertSame(0, $info['differing_tables']);
    }

    public function testConvertOnlySelectedTables(): void
    {
        $this->d->alterDatabase($this->db, ['convert_tables' => true, 'tables' => ['legacy']]);
        $this->assertSame('utf8mb4_unicode_ci', $this->value('SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$this->db, 'legacy']));
        $this->assertSame('utf8mb4_bin', $this->value('SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?', [$this->db, 'authors', 'code']), 'not selected → untouched');
        $this->expectException(ApiException::class);
        $this->d->buildAlterDatabase($this->db, ['convert_tables' => true, 'tables' => ['v_books']]);
    }

    public function testCopyDatabaseWithDataAndObjects(): void
    {
        $target = $this->db . '_copy';
        $preview = $this->d->copyDatabase($this->db, $target, ['preview' => true]);
        $this->assertFalse($preview['executed']);
        $this->assertStringStartsWith('CREATE DATABASE `' . $target . '`', $preview['sql'][0]);
        $this->assertFalse($this->value('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$target]), 'preview creates nothing');

        $res = $this->d->copyDatabase($this->db, $target);
        $this->assertTrue($res['executed']);
        $this->assertSame([], $res['skipped']);
        $this->assertSame(['tables' => 3, 'views' => 2, 'routines' => 1, 'triggers' => 1, 'events' => 0], $res['copied']);
        $this->assertFalse($res['dropped']);
        $qt = '`' . $target . '`';
        $this->assertSame('utf8mb4_unicode_ci', $this->value('SELECT DEFAULT_COLLATION_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$target]));
        $this->assertSame('3', (string) $this->value("SELECT COUNT(*) FROM $qt.books"));
        $this->assertSame('日本語', $this->value("SELECT title FROM $qt.books WHERE author_id = 2"));
        $this->assertSame('7', (string) $this->value("SELECT title_len FROM $qt.books WHERE title = 'Ännchen'"), 'generated column recomputed');
        $this->assertSame('fk_b_a', $this->value('SELECT CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = ?', [$target]));
        $this->assertSame('3', (string) $this->value("SELECT n FROM $qt.v_count"));
        $def = (string) $this->value('SELECT VIEW_DEFINITION FROM information_schema.VIEWS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?', [$target, 'v_books']);
        $this->assertStringNotContainsString('`' . $this->db . '`', $def, 'view points at the copy');
        $this->assertSame('8', (string) $this->value("SELECT $qt.twice(4)"));
        $this->d->pdo()->exec("INSERT INTO $qt.books (author_id, title) VALUES (2, '  pad  ')");
        $this->assertSame('pad', $this->value("SELECT title FROM $qt.books WHERE author_id = 2 ORDER BY id DESC LIMIT 1"), 'trigger copied');
        $this->assertSame('3', (string) $this->value('SELECT COUNT(*) FROM `' . $this->db . '`.books'), 'source untouched');

        $this->expectException(ApiException::class);
        $this->d->copyDatabase($this->db, $target);
    }

    public function testMoveDatabaseDropsSource(): void
    {
        $target = $this->db . '_moved';
        $this->d->select($this->db);
        $res = $this->d->copyDatabase($this->db, $target, ['drop_source' => true]);
        $this->assertTrue($res['dropped']);
        $this->assertFalse($this->value('SELECT 1 FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?', [$this->db]));
        $this->assertSame('2', (string) $this->value('SELECT COUNT(*) FROM `' . $target . '`.authors'));
        $this->assertSame(2, (int) $this->value('SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = ?', [$target]));
    }

    /** The server does not show triggers, events and routines to this account, so a move would delete them unnoticed. */
    public function testMoveKeepsTheSourceWhenObjectsMayBeHidden(): void
    {
        $target = $this->db . '_moved';
        $root = $this->d->pdo();
        $user = 'ldb_' . bin2hex(random_bytes(3));
        $pattern = str_replace('_', '\\_', $this->db) . '%';
        $basic = 'SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, ALTER, INDEX, REFERENCES, CREATE VIEW, SHOW VIEW';
        $root->exec("CREATE USER '$user'@'%' IDENTIFIED BY 'Zz_pw_12345!'");
        try {
            $root->exec("GRANT $basic ON `$pattern`.* TO '$user'@'%'");
            $plan = $this->connectAs($user, 'Zz_pw_12345!')->copyDatabase($this->db, $target, ['drop_source' => true, 'preview' => true]);
            $this->assertStringNotContainsString('DROP DATABASE', implode(";\n", $plan['sql']));
            foreach (['trigger', 'event', 'routine'] as $type) {
                $this->assertContains([$type, '*'], array_map(static fn(array $s): array => [$s['type'], $s['name']], $plan['skipped']));
            }
            $root->exec("GRANT TRIGGER, EVENT, EXECUTE ON `$pattern`.* TO '$user'@'%'");
            $plan = $this->connectAs($user, 'Zz_pw_12345!')->copyDatabase($this->db, $target, ['drop_source' => true, 'preview' => true]);
            $this->assertNotContains('*', array_column($plan['skipped'], 'name'));
        } finally {
            $root->exec("DROP USER '$user'@'%'");
        }
    }

    public function testMoveKeepsZeroIdsZeroDatesAndSqlModes(): void
    {
        $target = $this->db . '_moved';
        $this->d->select($this->db);
        $pdo = $this->d->pdo();
        $mode = $this->d->sqlMode();
        $pdo->exec("SET SESSION sql_mode = 'ANSI_QUOTES'");
        $pdo->exec("CREATE TABLE old (id INT PRIMARY KEY AUTO_INCREMENT, d DATE NOT NULL DEFAULT '0000-00-00')");
        $pdo->exec('INSERT INTO old () VALUES (), ()');
        $pdo->exec('UPDATE old SET id = 0 WHERE id = 2');
        $pdo->exec('CREATE FUNCTION quoted() RETURNS INT READS SQL DATA RETURN (SELECT COUNT(*) FROM "old")');
        $pdo->exec("SET SESSION sql_mode = '$mode'");

        $res = $this->d->copyDatabase($this->db, $target, ['drop_source' => true]);
        $this->assertTrue($res['dropped'], json_encode($res['skipped']));
        $this->assertSame([['id' => 0, 'd' => '0000-00-00'], ['id' => 1, 'd' => '0000-00-00']], $this->d->fetchAll("SELECT * FROM `$target`.old ORDER BY id"));
        $this->assertSame(2, $this->d->fetchValue("SELECT `$target`.quoted()"));
        $modes = $this->d->fetchAll('SELECT ROUTINE_NAME AS name, SQL_MODE AS mode FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = ? ORDER BY 1', [$target]);
        $this->assertSame(['quoted' => 'ANSI_QUOTES', 'twice' => $mode], array_column($modes, 'mode', 'name'));
        $this->assertSame($mode, $this->d->sqlMode());
    }

    public function testObjectsThatCannotBeCopiedKeepTheSource(): void
    {
        $target = $this->db . '_moved';
        $this->d->select($this->db);
        $pdo = $this->d->pdo();
        $pdo->exec('CREATE EVENT later ON SCHEDULE EVERY 1 DAY DO DELETE FROM legacy');
        $comment = 'like ON COMPLETION PRESERVE ENABLE';
        $pdo->exec("CREATE EVENT never ON SCHEDULE EVERY 1 DAY DISABLE ON SLAVE COMMENT '$comment' DO DELETE FROM legacy");
        $pdo->exec('CREATE TABLE gone (id INT)');
        $pdo->exec('CREATE VIEW broken AS SELECT id FROM gone');
        $pdo->exec('DROP TABLE gone');
        if ($this->d->isMariaDb()) { // known before anything runs: the plan must not contain the DROP
            $pdo->exec('CREATE SEQUENCE numbers');
            $plan = $this->d->copyDatabase($this->db, $target, ['drop_source' => true, 'preview' => true]);
            $this->assertStringNotContainsString('DROP DATABASE', implode(";\n", $plan['sql']));
            $this->assertNotContains('move_drops_source', $plan['warnings']);
        }
        $res = $this->d->copyDatabase($this->db, $target, ['drop_source' => true]);
        $this->assertFalse($res['dropped']);
        $this->assertContains(['view', 'broken'], array_map(static fn(array $s): array => [$s['type'], $s['name']], $res['skipped']));
        $this->assertSame(2, $res['copied']['events']);
        $events = 'SELECT EVENT_NAME AS name, STATUS AS status, EVENT_COMMENT AS comment FROM information_schema.EVENTS WHERE EVENT_SCHEMA = ? ORDER BY 1';
        $disabled = [['name' => 'later', 'status' => 'DISABLED', 'comment' => ''], ['name' => 'never', 'status' => 'DISABLED', 'comment' => $comment]];
        $this->assertSame($disabled, $this->d->fetchAll($events, [$target]), 'they still run in the source');

        $copy = $this->db . '_copy';
        $this->assertSame(2, $this->d->copyDatabase($this->db, $copy)['copied']['events']);
        $this->assertSame($disabled, $this->d->fetchAll($events, [$copy]));
    }
}
