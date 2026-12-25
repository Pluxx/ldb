<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\PgSqlDriver;
use PHPUnit\Framework\TestCase;

/** Schema diff round trip on two throwaway PostgreSQL databases; env LDB_TEST_PGSQL_DSN/USER/PASS. */
final class PgSqlSchemaDiffTest extends TestCase
{
    use SchemaDiffAssertions;

    private ?PgSqlDriver $admin = null;
    private ?PgSqlDriver $src = null;
    private ?PgSqlDriver $tgt = null;
    private string $srcDb = '';
    private string $tgtDb = '';

    protected function setUp(): void
    {
        $dsn = getenv('LDB_TEST_PGSQL_DSN');
        if (!$dsn || !extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Set LDB_TEST_PGSQL_DSN/USER/PASS to run these integration tests');
        }
        $parts = [];
        foreach (explode(';', (string) preg_replace('/^pgsql:/', '', (string) $dsn)) as $kv) {
            if (strpos($kv, '=') !== false) {
                [$k, $v] = explode('=', $kv, 2);
                $parts[strtolower(trim($k))] = trim($v);
            }
        }
        $params = [
            'driver' => 'pgsql',
            'host' => $parts['host'] ?? '127.0.0.1',
            'port' => (int) ($parts['port'] ?? 5432),
            'user' => (string) getenv('LDB_TEST_PGSQL_USER'),
            'password' => (string) getenv('LDB_TEST_PGSQL_PASS'),
            'database' => $parts['dbname'] ?? 'postgres',
            'options' => [],
        ];
        $suffix = bin2hex(random_bytes(3));
        $this->srcDb = 'ldb_diff_src_' . $suffix;
        $this->tgtDb = 'ldb_diff_tgt_' . $suffix;
        $this->admin = new PgSqlDriver();
        $this->admin->connect($params);
        $this->admin->createDatabase($this->srcDb);
        $this->admin->createDatabase($this->tgtDb);
        $this->src = new PgSqlDriver();
        $this->src->connect($params);
        $this->src->select($this->srcDb, 'public');
        $this->tgt = new PgSqlDriver();
        $this->tgt->connect($params);
        $this->tgt->select($this->tgtDb, 'public');

        foreach ([
            'CREATE TABLE authors (id serial PRIMARY KEY, name varchar(200) NOT NULL, email varchar(255), bio text, CONSTRAINT uq_email UNIQUE (email))',
            'CREATE TABLE books (id serial PRIMARY KEY, author_id integer NOT NULL REFERENCES authors(id) ON DELETE CASCADE, title varchar(300) NOT NULL, '
                . 'price numeric(10,2) NOT NULL DEFAULT 0, published date, CONSTRAINT chk_price CHECK (price >= 0))',
            'CREATE INDEX ix_title ON books (lower(title))',
            "COMMENT ON TABLE books IS 'All books'",
            'CREATE TABLE tags (id integer PRIMARY KEY, label varchar(50) NOT NULL, book_id integer REFERENCES books(id))',
            'CREATE VIEW v_books AS SELECT b.id, b.title, a.name FROM books b JOIN authors a ON a.id = b.author_id',
            'CREATE VIEW v_prices AS SELECT id, price FROM books',
            'CREATE FUNCTION f_count() RETURNS bigint LANGUAGE sql AS $$ SELECT count(*) FROM books $$',
            'CREATE FUNCTION trg_fn() RETURNS trigger LANGUAGE plpgsql AS $$ BEGIN NEW.title := trim(NEW.title); RETURN NEW; END $$',
            'CREATE TRIGGER trg_books_bi BEFORE INSERT ON books FOR EACH ROW EXECUTE FUNCTION trg_fn()',
        ] as $sql) {
            $this->src->pdo()->exec($sql);
        }
        foreach ([
            'CREATE TABLE authors (id serial PRIMARY KEY, name varchar(100) NOT NULL, email varchar(255), legacy integer)',
            'CREATE TABLE books (id serial PRIMARY KEY, author_id integer NOT NULL REFERENCES authors(id), title varchar(200) NOT NULL, price numeric(8,2), '
                . 'CONSTRAINT books_old_check CHECK (price > -1))',
            'CREATE INDEX ix_old ON books (price)',
            'CREATE TABLE obsolete (id integer PRIMARY KEY)',
            'CREATE VIEW v_books AS SELECT b.id, b.title FROM books b',
            // unchanged view on a column whose type changes: must be dropped and recreated
            'CREATE VIEW v_prices AS SELECT id, price FROM books',
            'CREATE VIEW v_old AS SELECT 1 AS x',
            'CREATE FUNCTION f_old() RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$',
            "INSERT INTO authors (id, name, email) VALUES (1, 'Ann', 'ann@example.com'), (2, 'Bob', NULL)",
            "INSERT INTO books (id, author_id, title, price) VALUES (1, 1, 'A', 1.5), (2, 2, 'B', 2)",
        ] as $sql) {
            $this->tgt->pdo()->exec($sql);
        }
    }

    protected function tearDown(): void
    {
        $this->src = null;
        $this->tgt = null;
        if ($this->admin !== null) {
            foreach ([$this->srcDb, $this->tgtDb] as $db) {
                try {
                    $this->admin->pdo()->exec('DROP DATABASE IF EXISTS "' . $db . '" WITH (FORCE)');
                } catch (\Throwable $e) {
                    try {
                        $this->admin->dropDatabase($db);
                    } catch (\Throwable $e2) {
                    }
                }
            }
        }
        $this->admin = null;
    }

    /** @return string[] */
    private static function expected(): array
    {
        return [
            'table_added:tags:tags',
            'table_removed:obsolete:obsolete',
            'column_added:authors:bio',
            'column_removed:authors:legacy',
            'column_changed:authors:name',
            'column_changed:books:price',
            'index_added:authors:uq_email',
            'index_added:books:ix_title',
            'index_removed:books:ix_old',
            'check_added:books:chk_price',
            'option_changed:books:books',
            'view_changed:v_books',
            'view_removed:v_old',
            'routine_added:FUNCTION:f_count()',
            'routine_removed:FUNCTION:f_old()',
            'trigger_added:books.trg_books_bi',
        ];
    }

    public function testRoundTripAtomic(): void
    {
        $r = $this->roundTrip($this->src, $this->tgt, self::expected(), 'atomic');
        $codes = array_column($r['plan']['warnings'], 'code');
        $this->assertContains('view_recreated', $codes, 'v_prices depends on books.price');
        $this->assertSame(2, (int) $this->tgt->pdo()->query('SELECT count(*) FROM books')->fetchColumn());
        $this->assertSame(2, (int) $this->tgt->pdo()->query('SELECT f_count()')->fetchColumn());
    }

    public function testAtomicFailureRollsBackEverything(): void
    {
        // a NULL price makes SET NOT NULL fail: nothing must be left half-applied
        $this->tgt->pdo()->exec("INSERT INTO books (id, author_id, title, price) VALUES (3, 1, 'C', NULL)");
        $s = (new \Ldb\Diff\SchemaReader($this->src))->read();
        $t = (new \Ldb\Diff\SchemaReader($this->tgt))->read();
        $changes = (new \Ldb\Diff\SchemaComparer())->compare($s, $t);
        $plan = (new \Ldb\Diff\MigrationPlanner($this->tgt, $s, $t))->plan($changes);
        $res = \Ldb\Diff\PlanExecutor::run($this->tgt, $plan['statements'], 'atomic');
        $this->assertTrue($res['failed']);
        $this->assertTrue($res['rolled_back']);
        $this->assertCount(count($changes), $this->diff($this->src, $this->tgt), 'target unchanged');
    }

    public function testRoundTripAutoCommitWithExclusion(): void
    {
        $this->roundTrip($this->src, $this->tgt, self::expected(), 'none', ['routine_removed:FUNCTION:f_old()', 'index_removed:books:ix_old']);
    }

    public function testRoutinesWithNamedArguments(): void
    {
        $this->src->pdo()->exec("CREATE FUNCTION f_add(a integer, OUT b integer, VARIADIC \"C\" text[] DEFAULT '{}') LANGUAGE sql AS 'SELECT a + 1'");
        $this->src->pdo()->exec("CREATE FUNCTION f_body(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a + 2'");
        $this->src->pdo()->exec("CREATE FUNCTION f_body(a text) RETURNS integer LANGUAGE sql AS 'SELECT 0'");
        $this->tgt->pdo()->exec("CREATE FUNCTION f_body(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a + 1'");
        $this->tgt->pdo()->exec("CREATE FUNCTION f_gone(a integer) RETURNS integer LANGUAGE sql AS 'SELECT a'");
        $r = $this->roundTrip($this->src, $this->tgt, [
            'routine_changed:FUNCTION:f_body(a integer)',
            'routine_added:FUNCTION:f_body(a text)',
            'routine_removed:FUNCTION:f_gone(a integer)',
        ], 'atomic');
        $this->assertNotContains('definition_missing', array_column($r['plan']['warnings'], 'code'));
        $this->assertSame(3, (int) $this->tgt->pdo()->query('SELECT f_body(1)')->fetchColumn());
        // types only, as older links have it
        $this->assertStringContainsString('SELECT a + 2', $this->src->createStatement('f_body(integer)', 'routine'));
    }

    public function testDeferrableConstraintsAndIdentityKind(): void
    {
        $source = 'CREATE TABLE %s (id integer GENERATED ALWAYS AS IDENTITY, s integer GENERATED ALWAYS AS IDENTITY, u integer, p integer, '
            . 'CONSTRAINT %1$s_pk PRIMARY KEY (id) DEFERRABLE, CONSTRAINT %1$s_uq UNIQUE (u) DEFERRABLE INITIALLY DEFERRED, '
            . 'CONSTRAINT %1$s_fk FOREIGN KEY (p) REFERENCES %1$s (id) DEFERRABLE INITIALLY DEFERRED)';
        // a foreign key cannot reference a deferrable key
        $source = str_replace('REFERENCES %1$s (id)', 'REFERENCES authors (id)', $source);
        $this->src->pdo()->exec(sprintf($source, 'special'));
        $this->src->pdo()->exec(sprintf($source, 'special_new'));
        $this->tgt->pdo()->exec('CREATE TABLE special (id integer GENERATED BY DEFAULT AS IDENTITY, s serial, u integer, p integer, '
            . 'CONSTRAINT special_pk PRIMARY KEY (id), CONSTRAINT special_uq UNIQUE (u), CONSTRAINT special_fk FOREIGN KEY (p) REFERENCES authors (id))');
        $this->tgt->pdo()->exec('INSERT INTO special (u) VALUES (1), (2)');
        $this->roundTrip($this->src, $this->tgt, [
            'table_added:special_new:special_new',
            'column_changed:special:id',
            'column_changed:special:s',
            'index_changed:special:PRIMARY',
            'index_changed:special:special_uq',
            'fk_changed:special:special_fk',
        ], 'atomic');
        $this->assertSame(3, (int) $this->tgt->pdo()->query('INSERT INTO special (u) VALUES (3) RETURNING s')->fetchColumn());
    }

    public function testRoutinesComeBeforeWhatUsesThem(): void
    {
        foreach ([
            'CREATE FUNCTION f_ok(integer) RETURNS boolean LANGUAGE sql IMMUTABLE AS $$ SELECT $1 >= 0 $$',
            'CREATE TABLE parts (id integer PRIMARY KEY, n integer DEFAULT 1 CHECK (f_ok(n)))',
            'CREATE FUNCTION f_parts() RETURNS SETOF parts LANGUAGE sql AS $$ SELECT * FROM parts $$',
            'CREATE FUNCTION f_total() RETURNS bigint LANGUAGE sql AS $$ SELECT count(*) FROM parts $$',
            'CREATE VIEW v_parts AS SELECT id, f_total() AS total FROM f_parts()',
            'CREATE FUNCTION f_view() RETURNS SETOF v_parts LANGUAGE sql AS $$ SELECT * FROM v_parts $$',
            'ALTER TABLE books ADD CONSTRAINT chk_ok CHECK (f_ok(author_id))',
        ] as $sql) {
            $this->src->pdo()->exec($sql);
        }
        $this->tgt->pdo()->exec('CREATE FUNCTION f_gone(integer) RETURNS boolean LANGUAGE sql IMMUTABLE AS $$ SELECT true $$; '
            . 'ALTER TABLE books ADD CONSTRAINT chk_gone CHECK (f_gone(author_id)); CREATE FUNCTION f_row(obsolete) RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$');
        $r = $this->roundTrip($this->src, $this->tgt, ['routine_added:FUNCTION:f_ok(integer)', 'routine_removed:FUNCTION:f_gone(integer)'], 'atomic');
        $this->assertNotContains('not_compared', array_column($r['plan']['warnings'], 'code'));
    }

    /** Views and routines can name each other, in both directions. */
    public function testRoutinesAndViewsThatNeedEachOther(): void
    {
        $this->src->pdo()->exec('CREATE VIEW w AS SELECT 1 AS a, 2 AS b; CREATE FUNCTION f_w() RETURNS SETOF w LANGUAGE sql AS $$ SELECT * FROM w $$;'
            . 'CREATE VIEW v_f AS SELECT * FROM f_w(); CREATE VIEW v_keep AS SELECT id, price FROM books');
        $this->tgt->pdo()->exec('CREATE VIEW w AS SELECT 1 AS a; CREATE FUNCTION f_gone(w) RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$;'
            . 'CREATE VIEW v_keep AS SELECT id, price FROM books; CREATE FUNCTION f_kept(v_keep) RETURNS integer LANGUAGE sql AS $$ SELECT 1 $$;'
            . 'CREATE VIEW v_gone AS SELECT f_gone(w) AS n FROM w');
        $this->roundTrip($this->src, $this->tgt, ['view_changed:w', 'view_added:v_f', 'view_removed:v_gone', 'routine_added:FUNCTION:f_w()',
            'routine_removed:FUNCTION:f_gone(w)', 'routine_removed:FUNCTION:f_kept(v_keep)'], 'atomic');
    }

    /** BEGIN ATOMIC is checked at once and binds the routine to the columns it uses. */
    public function testRoutinesWithAStandardBodyFollowTheColumns(): void
    {
        if ($this->src->pgVersion() < 140000) {
            $this->markTestSkipped('BEGIN ATOMIC needs PostgreSQL 14');
        }
        $this->src->pdo()->exec('CREATE FUNCTION f_bio() RETURNS text LANGUAGE sql BEGIN ATOMIC SELECT bio FROM authors; END');
        $this->tgt->pdo()->exec('CREATE FUNCTION f_legacy() RETURNS integer LANGUAGE sql BEGIN ATOMIC SELECT legacy FROM authors; END');
        $this->roundTrip($this->src, $this->tgt, ['routine_added:FUNCTION:f_bio()', 'routine_removed:FUNCTION:f_legacy()', 'column_added:authors:bio', 'column_removed:authors:legacy'], 'atomic');
    }

    /** CREATE OR REPLACE can change neither the result nor argument names, nor take defaults away. */
    public function testReplacedRoutinesAndKeys(): void
    {
        $create = static fn(string $args, string $result, string $body): string => "CREATE FUNCTION f_new($args) RETURNS $result LANGUAGE sql AS 'SELECT $body'";
        foreach ([[$this->src, 'bigint', 'b', '', 'uq_new'], [$this->tgt, 'integer', 'a', ' DEFAULT true', 'uq_old']] as [$db, $result, $argument, $default, $key]) {
            $db->pdo()->exec($create('', $result, "1::$result") . ';' . $create("$argument text", 'integer', '2') . ';' . $create("x date, y boolean$default", 'integer', '3'));
            $db->pdo()->exec("CREATE TABLE key_p (n integer, CONSTRAINT $key UNIQUE (n)); CREATE TABLE key_c (n integer CONSTRAINT fk_c REFERENCES key_p (n))");
        }
        $this->src->pdo()->exec('CREATE VIEW v_new AS SELECT f_new() AS n');
        $this->tgt->pdo()->exec('CREATE VIEW v_new AS SELECT f_new() AS n; CREATE TABLE a_parent (id integer PRIMARY KEY); CREATE TABLE b_child (id integer REFERENCES a_parent)');
        $r = $this->roundTrip($this->src, $this->tgt, [
            'routine_changed:FUNCTION:f_new()', 'routine_changed:FUNCTION:f_new(x date, y boolean)', 'routine_added:FUNCTION:f_new(b text)', 'index_changed:key_p:uq_new',
        ], 'atomic');
        $this->assertContains('routine_recreated', array_column($r['plan']['warnings'], 'code'));
    }

    public function testSaysWhatItDoesNotCompare(): void
    {
        $same = ["CREATE TYPE same AS ENUM ('a')", 'CREATE TABLE plain (id integer PRIMARY KEY, during int4range)', 'CREATE TABLE child (LIKE plain)'];
        foreach (array_merge($same, [
            "CREATE DOMAIN positive AS integer CHECK (VALUE > 0)",
            'ALTER TABLE plain ADD CONSTRAINT no_overlap EXCLUDE USING gist (during WITH &&)',
            'ALTER TABLE plain SET UNLOGGED', 'ALTER TABLE plain ENABLE ROW LEVEL SECURITY', 'CREATE POLICY own ON plain FOR SELECT USING (id > 1)',
            'ALTER TABLE child INHERIT plain',
            'CREATE TABLE ranged (id integer) PARTITION BY RANGE (id)', 'CREATE TABLE ranged_1 PARTITION OF ranged FOR VALUES FROM (1) TO (9)',
        ]) as $sql) {
            $this->src->pdo()->exec(str_replace('(LIKE plain)', '(id integer NOT NULL, during int4range)', $sql));
        }
        $this->tgt->pdo()->exec(str_replace('(LIKE plain)', '(id integer NOT NULL, during int4range)', implode(';', $same)));
        $s = (new \Ldb\Diff\SchemaReader($this->src))->read();
        $t = (new \Ldb\Diff\SchemaReader($this->tgt))->read();
        $params = array_column(array_column(\Ldb\Diff\SchemaComparer::notCompared($s, $t), 'params'), 'source', 'object');
        $this->assertSame('DOMAIN positive AS integer CHECK ((VALUE > 0))', $params['public']);
        foreach (['UNLOGGED', 'ROW LEVEL SECURITY', 'POLICY own', 'EXCLUDE USING gist', 'INHERITED BY child'] as $part) {
            $this->assertStringContainsString($part, $params['plain']);
        }
        $this->assertStringContainsString('PARTITION BY RANGE (id)', $params['ranged']);
        $this->assertStringContainsString('ranged_1 FOR VALUES', $params['ranged']);
        $ids = array_column((new \Ldb\Diff\SchemaComparer())->compare($s, $t), 'id');
        $this->assertSame([], preg_grep('/:plain:|:child:/', $ids), 'no plain index in place of the exclusion constraint');
    }
}
