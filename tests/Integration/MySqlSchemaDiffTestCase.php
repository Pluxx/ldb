<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\MySqlDriver;
use Ldb\Diff\MigrationPlanner;
use Ldb\Diff\SchemaReader;
use PHPUnit\Framework\TestCase;

/**
 * Schema diff round trip on two throwaway MySQL-family databases. Subclasses name the env prefix
 * (LDB_TEST_MYSQL_* / LDB_TEST_MARIADB_*, see MySqlDriverTestCase).
 */
abstract class MySqlSchemaDiffTestCase extends TestCase
{
    use SchemaDiffAssertions;

    private ?MySqlDriver $src = null;
    private ?MySqlDriver $tgt = null;
    private string $srcDb = '';
    private string $tgtDb = '';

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
        $params = [
            'driver' => 'mysql',
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => (int) ($parts['port'] ?? 3306),
            'user' => (string) getenv(static::envPrefix() . '_USER'),
            'password' => (string) getenv(static::envPrefix() . '_PASS'),
            'database' => null,
            'options' => [],
        ];
        $suffix = bin2hex(random_bytes(3));
        $this->srcDb = 'ldb_diff_src_' . $suffix;
        $this->tgtDb = 'ldb_diff_tgt_' . $suffix;
        $this->src = new MySqlDriver();
        $this->src->connect($params);
        $this->src->createDatabase($this->srcDb, 'utf8mb4_unicode_ci');
        $this->src->createDatabase($this->tgtDb, 'utf8mb4_unicode_ci');
        $this->src->select($this->srcDb);
        $this->tgt = new MySqlDriver();
        $this->tgt->connect($params);
        $this->tgt->select($this->tgtDb);

        foreach ([
            'CREATE TABLE authors (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(200) NOT NULL, email VARCHAR(255) NULL, bio TEXT NULL, UNIQUE KEY uq_email (email)) ENGINE=InnoDB',
            'CREATE TABLE books (id INT AUTO_INCREMENT PRIMARY KEY, author_id INT NOT NULL, title VARCHAR(300) NOT NULL, price DECIMAL(10,2) NOT NULL DEFAULT 0, published DATE NULL, '
                . 'INDEX ix_title (title), CONSTRAINT fk_books_author FOREIGN KEY (author_id) REFERENCES authors (id) ON DELETE CASCADE, CONSTRAINT chk_price CHECK (price >= 0)) ENGINE=InnoDB',
            'CREATE TABLE tags (id INT NOT NULL PRIMARY KEY, label VARCHAR(50) NOT NULL, book_id INT NULL, CONSTRAINT fk_tags_book FOREIGN KEY (book_id) REFERENCES books (id)) ENGINE=InnoDB',
            'CREATE VIEW v_books AS SELECT b.id, b.title, a.name FROM books b JOIN authors a ON a.id = b.author_id',
            'CREATE VIEW v_titles AS SELECT title FROM v_books',
            'CREATE PROCEDURE p_count() BEGIN SELECT COUNT(*) FROM books; END',
            'CREATE TRIGGER trg_books_bi BEFORE INSERT ON books FOR EACH ROW SET NEW.title = TRIM(NEW.title)',
        ] as $sql) {
            $this->src->query($sql, 1);
        }
        foreach ([
            'CREATE TABLE authors (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL, email VARCHAR(255) NULL, legacy INT NULL) ENGINE=InnoDB',
            'CREATE TABLE books (id INT AUTO_INCREMENT PRIMARY KEY, title VARCHAR(200) NOT NULL, author_id INT NOT NULL, price DECIMAL(8,2) NULL, '
                . 'INDEX ix_old (price), CONSTRAINT fk_books_author FOREIGN KEY (author_id) REFERENCES authors (id)) ENGINE=InnoDB',
            'CREATE TABLE obsolete (id INT PRIMARY KEY) ENGINE=InnoDB',
            'CREATE VIEW v_books AS SELECT b.id, b.title FROM books b',
            'CREATE VIEW v_old AS SELECT 1 AS x',
            'CREATE FUNCTION f_old() RETURNS INT DETERMINISTIC RETURN 1',
            "INSERT INTO authors (id, name, email) VALUES (1, 'Ann', 'ann@example.com'), (2, 'Bob', NULL)",
            "INSERT INTO books (id, author_id, title, price) VALUES (1, 1, 'A', 1.50), (2, 2, 'B', 2)",
        ] as $sql) {
            $this->tgt->query($sql, 1);
        }
    }

    protected function tearDown(): void
    {
        if ($this->src !== null) {
            $this->src->select(null);
            foreach ([$this->srcDb, $this->tgtDb] as $db) {
                try {
                    $this->src->dropDatabase($db);
                } catch (\Throwable $e) {
                }
            }
        }
        $this->src = null;
        $this->tgt = null;
    }

    public function testRoundTrip(): void
    {
        $expect = [
            'table_added:tags:tags',
            'table_removed:obsolete:obsolete',
            'column_added:authors:bio',
            'column_removed:authors:legacy',
            'column_changed:authors:name',
            'column_changed:books:price',
            'column_changed:books:title',
            'index_added:authors:uq_email',
            'index_added:books:ix_title',
            'index_removed:books:ix_old',
            'fk_changed:books:fk_books_author',
            'check_added:books:chk_price',
            'view_changed:v_books',
            'view_added:v_titles',
            'view_removed:v_old',
            'routine_added:PROCEDURE:p_count',
            'routine_removed:FUNCTION:f_old',
            'trigger_added:books.trg_books_bi',
        ];
        if (!$this->tgt->capabilities()['check_constraints']) {
            // MySQL < 8.0.16 parses CHECK but neither enforces nor stores it: nothing to compare.
            $expect = array_values(array_diff($expect, ['check_added:books:chk_price']));
        }
        $r = $this->roundTrip($this->src, $this->tgt, $expect, 'none');
        $byId = [];
        foreach ($r['changes'] as $c) {
            $byId[$c['id']] = $c;
        }
        $moved = array_merge($byId['column_changed:books:title']['fields'], $byId['column_changed:books:author_id']['fields'] ?? []);
        $this->assertContains('position', $moved, 'title/author_id swapped');
        $this->assertContains('not_null', $byId['column_changed:books:price']['warnings']);
        $this->assertTrue($byId['table_removed:obsolete:obsolete']['destructive']);
        $this->assertSame(2, (int) $this->tgt->pdo()->query('SELECT COUNT(*) FROM books')->fetchColumn());
        // the procedure works in the target database
        $res = $this->tgt->query('CALL p_count()', 10);
        $this->assertSame(2, (int) $res['rows'][0][0]);
    }

    public function testExcludedChangeRemainsAndAtomicMode(): void
    {
        $r = $this->roundTrip($this->src, $this->tgt, ['column_removed:authors:legacy'], 'atomic', ['column_removed:authors:legacy', 'table_removed:obsolete:obsolete']);
        $this->assertNotEmpty($r['plan']['excluded']);
    }

    public function testIgnoreOptions(): void
    {
        $this->src->query("ALTER TABLE authors COMMENT = 'people'", 1);
        $this->src->query("ALTER TABLE authors MODIFY email VARCHAR(255) NULL COMMENT 'mail'", 1);
        $all = array_column($this->diff($this->src, $this->tgt), 'id');
        $this->assertContains('option_changed:authors:authors', $all);
        $quiet = array_column($this->diff($this->src, $this->tgt, ['ignore' => ['comments' => true]]), 'id');
        $this->assertNotContains('option_changed:authors:authors', $quiet);
        $this->assertNotContains('column_changed:authors:email', $quiet);
    }

    /** Differences beyond the usual column and index properties must not be reported as "equal". */
    public function testSpecialAttributes(): void
    {
        $isMariaDb = $this->src->isMariaDb();
        $invisible = $this->src->capabilities()['invisible_columns'] ? 'INVISIBLE' : '';
        $partitions = "PARTITION BY RANGE (id) (PARTITION p0 VALUES LESS THAN (10), PARTITION p1 VALUES LESS THAN MAXVALUE)";
        $hidden = $this->src->since('8.0.0', '10.6.0') ? ($isMariaDb ? 'IGNORED' : 'INVISIBLE') : '';
        $check = $isMariaDb ? "CHECK (n > 1 and 'a' <> 'it\\'s')" : '';
        $this->src->pdo()->exec("CREATE TABLE special (a INT NOT NULL, z INT(5) UNSIGNED ZEROFILL, i INT $invisible, n INT NULL $check,
            g VARCHAR(20) AS (CONCAT('it\\'s ', a)) STORED, b VARBINARY(4) DEFAULT 0x610062, PRIMARY KEY (a DESC), KEY ix_desc (z DESC, i), KEY ix_hidden (n) $hidden)");
        $this->src->pdo()->exec("CREATE TABLE parts_new (id INT NOT NULL) $partitions");
        $this->src->pdo()->exec("CREATE TABLE parts (id INT NOT NULL) $partitions");
        $this->tgt->pdo()->exec('CREATE TABLE parts (id INT NOT NULL)');
        $partitioning = 'option_changed:parts:parts';

        $created = $this->roundTrip($this->src, $this->tgt, ['table_added:special:special', $partitioning], 'none', [$partitioning]);
        $this->assertNotContains('partitioning_unsupported', array_column($created['plan']['warnings'], 'code'), 'not selected');
        $note = (new MigrationPlanner($this->tgt, (new SchemaReader($this->src))->read(), (new SchemaReader($this->tgt))->read()))->plan($created['after']);
        $this->assertSame([], $note['statements']);
        $this->assertSame(['partitioning_unsupported'], array_column($note['warnings'], 'code'));

        $this->tgt->pdo()->exec('DROP TABLE special');
        $this->tgt->pdo()->exec("CREATE TABLE special (a INT NOT NULL, z INT(5) UNSIGNED, i INT, n INT NULL,
            g VARCHAR(20) AS (CONCAT('its ', a)) STORED, b VARBINARY(4) DEFAULT 'a', PRIMARY KEY (a), KEY ix_desc (z, i), KEY ix_hidden (n))");
        $expected = ['column_changed:special:z', 'column_changed:special:g', 'column_changed:special:b'];
        if ($invisible !== '') {
            $expected[] = 'column_changed:special:i';
        }
        if ($isMariaDb) {
            $expected[] = 'column_changed:special:n';
        }
        if ($this->src->since('8.0.0', '10.8.0')) {
            array_push($expected, 'index_changed:special:ix_desc', 'index_changed:special:PRIMARY');
        }
        if ($hidden !== '') {
            $expected[] = 'index_changed:special:ix_hidden';
        }
        $this->roundTrip($this->src, $this->tgt, $expected, 'none', [$partitioning]);
    }

    public function testOrderOfDropsMovesAndNewFunctions(): void
    {
        $this->src->pdo()->exec('CREATE FUNCTION f_one() RETURNS INT DETERMINISTIC RETURN 1');
        $this->src->pdo()->exec('CREATE VIEW v_one AS SELECT f_one() AS n');
        $this->src->pdo()->exec('CREATE TABLE moved (c INT, d INT, renamed DATE, e INT, a INT, b INT)');
        $this->src->pdo()->exec('CREATE TABLE key_p (n INT, UNIQUE KEY uq_new (n)) ENGINE=InnoDB');
        $this->src->pdo()->exec('CREATE TABLE key_c (n INT, KEY k (n), CONSTRAINT fk_c FOREIGN KEY (n) REFERENCES key_p (n)) ENGINE=InnoDB');
        $this->tgt->pdo()->exec('CREATE TABLE moved (a INT, b INT, old_name DATE, c INT, d INT, e INT)');
        $this->tgt->pdo()->exec('CREATE TABLE key_p (n INT, UNIQUE KEY uq_old (n)) ENGINE=InnoDB');
        $this->tgt->pdo()->exec('CREATE TABLE key_c (n INT, KEY k (n), CONSTRAINT fk_c FOREIGN KEY (n) REFERENCES key_p (n)) ENGINE=InnoDB');
        $this->tgt->pdo()->exec('CREATE TABLE a_parent (id INT PRIMARY KEY, b INT, KEY (b)) ENGINE=InnoDB');
        $this->tgt->pdo()->exec('CREATE TABLE b_child (id INT PRIMARY KEY, FOREIGN KEY (id) REFERENCES a_parent (id)) ENGINE=InnoDB');
        $this->tgt->pdo()->exec('ALTER TABLE a_parent ADD FOREIGN KEY (b) REFERENCES b_child (id)');
        $this->roundTrip($this->src, $this->tgt, ['table_removed:a_parent:a_parent', 'column_renamed:moved:renamed', 'view_added:v_one', 'index_changed:key_p:uq_new'], 'none', [], ['detect_renames' => true]);
    }

    public function testTriggerOrder(): void
    {
        $trigger = static fn(string $name, int $n): string => "CREATE TRIGGER $name BEFORE INSERT ON ordered FOR EACH ROW SET NEW.a = NEW.a * 10 + $n";
        foreach (['CREATE TABLE ordered (a INT)', $trigger('t_z', 1), $trigger('t_new', 2), $trigger('t_a', 3), $trigger('t_m', 4)] as $sql) {
            $this->src->pdo()->exec($sql);
        }
        foreach (['CREATE TABLE ordered (a INT)', $trigger('t_z', 9), $trigger('t_a', 3), $trigger('t_m', 4)] as $sql) {
            $this->tgt->pdo()->exec($sql);
        }
        $this->roundTrip($this->src, $this->tgt, ['trigger_changed:ordered.t_z', 'trigger_added:ordered.t_new'], 'none');
        $this->tgt->pdo()->exec('INSERT INTO ordered VALUES (0)');
        $this->assertSame(1234, (int) $this->tgt->pdo()->query('SELECT a FROM ordered')->fetchColumn());

        $this->tgt->pdo()->exec('DROP TRIGGER t_z');
        $this->tgt->pdo()->exec($trigger('t_z', 1));
        $this->assertSame([], $this->diff($this->src, $this->tgt));
        $notes = \Ldb\Diff\SchemaComparer::notCompared((new \Ldb\Diff\SchemaReader($this->src))->read(), (new \Ldb\Diff\SchemaReader($this->tgt))->read());
        $this->assertSame([['object' => 'ordered', 'source' => 'BEFORE INSERT: t_z, t_new, t_a, t_m', 'target' => 'BEFORE INSERT: t_new, t_a, t_m, t_z']], array_column($notes, 'params'));
    }
}
