<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\PgSqlDriver;
use Ldb\Db\TableBatch;
use Ldb\Http\ApiException;

/** Copying, moving, and dropping or emptying related tables, on every engine. */
final class TableCopyTest extends TwoDatabasesTestCase
{
    private function runSql(array $statements): void
    {
        foreach ($statements as $sql) {
            $this->source->pdo()->exec($sql);
        }
    }

    /** "a_parent" sorts before the table that refers to it. */
    private function createRelatedTables(string $engine): void
    {
        $this->createDatabases($engine);
        $this->runSql([
            'CREATE TABLE a_parent (id INT PRIMARY KEY)',
            'CREATE TABLE b_child (id INT PRIMARY KEY, parent_id INT NULL, FOREIGN KEY (parent_id) REFERENCES a_parent (id))',
            'CREATE VIEW a_view AS SELECT id FROM a_parent',
            'CREATE VIEW b_view AS SELECT id FROM a_view',
            'INSERT INTO a_parent VALUES (1), (2)',
            'INSERT INTO b_child VALUES (1, 1)',
        ]);
    }

    /** @dataProvider engines */
    public function testRelatedTablesInOneGo(string $engine): void
    {
        $this->createRelatedTables($engine);
        $batch = new TableBatch($this->source);
        $this->assertSame(3, $batch->empty(['a_parent', 'b_child']));

        if ($engine !== 'sqlsrv') { // never truncates a referenced table
            $this->runSql(['INSERT INTO a_parent VALUES (1)', 'INSERT INTO b_child VALUES (1, 1)']);
            $batch->truncate(['a_parent', 'b_child']);
            $this->assertSame(0, (int) $this->source->fetchValue('SELECT COUNT(*) FROM a_parent'));
        }
        $batch->drop(['a_parent', 'a_view', 'b_child', 'b_view']);
        $this->assertSame([], $this->source->listTables());
    }

    /** @dataProvider engines */
    public function testNothingIsLostWhenOneTableIsStillReferenced(string $engine): void
    {
        $this->createRelatedTables($engine);
        $this->runSql(['CREATE TABLE a_other (id INT PRIMARY KEY)', 'INSERT INTO a_other VALUES (1)']);
        foreach (['empty', 'truncate'] as $operation) {
            if ($operation === 'truncate' && $engine === 'sqlite') {
                continue; // the same DELETE
            }
            try {
                (new TableBatch($this->source))->$operation(['a_other', 'a_parent']);
                $this->fail($operation . ' of a referenced table');
            } catch (\PDOException | ApiException $e) {
                $this->assertSame(1, (int) $this->source->fetchValue('SELECT COUNT(*) FROM a_other'), $operation);
            }
        }
    }

    /** @return array<string,array{0:string,1:string,2:string}> */
    public static function structures(): array
    {
        $common = 'g INT GENERATED ALWAYS AS (n * 2) STORED, CHECK (n > 0), FOREIGN KEY (p_id) REFERENCES a_parent (id), FOREIGN KEY (self_id) REFERENCES t (id)';
        return [
            'mysql' => ['mysql', "id INT AUTO_INCREMENT PRIMARY KEY, p_id INT, self_id INT, n INT, d DATE NOT NULL DEFAULT '0000-00-00', $common", ''],
            'mariadb' => ['mariadb', "id INT AUTO_INCREMENT PRIMARY KEY, p_id INT, self_id INT, n INT, d DATE NOT NULL DEFAULT '0000-00-00', $common", ''],
            'pgsql' => ['pgsql', "id serial PRIMARY KEY, p_id INT, self_id INT, n INT, d DATE, $common", 'CREATE INDEX partly ON t (n) WHERE n > 1'],
            'sqlite' => ['sqlite', "id INTEGER PRIMARY KEY, p_id INT, self_id INT, n INT, d DATE, $common", 'CREATE INDEX partly ON t (abs(n)) WHERE n > 1'],
            'sqlsrv' => ['sqlsrv', 'id INT IDENTITY PRIMARY KEY, p_id INT, self_id INT, n INT CONSTRAINT positive CHECK (n > 0), d DATE, g AS (n * 2) PERSISTED, '
                . 'FOREIGN KEY (p_id) REFERENCES a_parent (id), FOREIGN KEY (self_id) REFERENCES t (id)', 'CREATE INDEX partly ON t (n DESC) WHERE n > 1'],
        ];
    }

    /** @dataProvider structures */
    public function testCopyKeepsStructureAndRows(string $engine, string $columns, string $index): void
    {
        $this->createRelatedTables($engine);
        $isMySql = in_array($engine, ['mysql', 'mariadb'], true);
        if ($this->source instanceof PgSqlDriver && $this->source->pgVersion() < 120000) {
            $columns = str_replace('GENERATED ALWAYS AS (n * 2) STORED', 'DEFAULT 6', $columns);
        }
        $mode = $isMySql ? $this->source->fetchValue('SELECT @@SESSION.sql_mode') : null;
        $this->runSql(array_filter([
            $isMySql ? "SET SESSION sql_mode = ''" : '',
            "CREATE TABLE t ($columns)",
            $index,
            'INSERT INTO t (p_id, self_id, n) VALUES (1, NULL, 3)',
            $isMySql ? 'UPDATE t SET id = 0' : '',
            $isMySql ? "SET SESSION sql_mode = '$mode'" : '',
        ]));
        $this->source->copyTable('t', 'copy', true);

        $sql = 'SELECT id, p_id, self_id, n, g, d FROM ';
        $this->assertEquals($this->source->fetchAll($sql . 't'), $this->source->fetchAll($sql . 'copy'));
        $before = $this->source->tableInfo('t');
        $after = $this->source->tableInfo('copy');
        $this->assertSame(array_column($before['columns'], 'generated'), array_column($after['columns'], 'generated'));
        $this->assertCount(count($before['indexes']), $after['indexes']);
        $references = array_column($after['foreign_keys'], 'ref_table');
        sort($references);
        $this->assertSame(['a_parent', 'copy'], $references);
        if ($isMySql) {
            $this->assertSame($mode, $this->source->fetchValue('SELECT @@SESSION.sql_mode'));
        }
        if ($isMySql && !$this->source->capabilities()['check_constraints']) {
            return; // the server ignores CHECK
        }
        $this->expectException(\PDOException::class); // the check
        $this->source->pdo()->exec('INSERT INTO copy (n) VALUES (-1)');
    }

    public function testFailedCopyLeavesNoTable(): void
    {
        $this->createDatabases('sqlsrv');
        $this->runSql(['CREATE TABLE t (id INT, v INT CONSTRAINT positive CHECK (v > 0))', 'ALTER TABLE t NOCHECK CONSTRAINT positive', 'INSERT INTO t VALUES (1, -1)']);
        $this->assertSame([['type' => 'disabled state of constraint', 'name' => 'positive']], $this->source->copyOmissions('t'));
        try {
            $this->source->copyTable('t', 'copy', true);
            $this->fail('the row violates the constraint');
        } catch (\PDOException $e) {
            $this->assertSame(['t'], array_column($this->source->listTables(), 'name'));
        }
    }

    /** @return array<string,array{0:string}> */
    public static function movableEngines(): array
    {
        return array_diff_key(self::engines(), ['sqlite' => 1]);
    }

    /** @dataProvider movableEngines */
    public function testMoveKeepsEverythingOrRefuses(string $engine): void
    {
        $this->createRelatedTables($engine);
        $isMySql = in_array($engine, ['mysql', 'mariadb'], true);
        $target = $isMySql ? $this->databases[1] : 'app';
        $this->runSql([
            'pgsql' => ['CREATE SCHEMA app', "CREATE FUNCTION f() RETURNS trigger LANGUAGE plpgsql AS 'BEGIN RETURN NEW; END'",
                'CREATE TRIGGER tr BEFORE INSERT ON a_parent FOR EACH ROW EXECUTE FUNCTION f()'],
            'sqlsrv' => ['CREATE SCHEMA app', 'CREATE TRIGGER tr ON a_parent AFTER INSERT AS SELECT 1'],
        ][$engine] ?? ['CREATE TRIGGER tr BEFORE INSERT ON a_parent FOR EACH ROW SET NEW.id = NEW.id']);

        if ($isMySql) {
            try {
                $this->source->moveTable('a_parent', $target);
                $this->fail('a table with triggers');
            } catch (ApiException $e) {
                $this->assertStringContainsString('has triggers', $e->getMessage());
                $this->assertSame(2, (int) $this->source->fetchValue('SELECT COUNT(*) FROM a_parent'));
            }
            $this->runSql(['DROP TRIGGER tr']);
        }
        $this->source->moveTable('a_parent', $target);
        $this->assertNotContains('a_parent', array_column($this->source->listTables(), 'name'));
        $this->assertSame($isMySql ? $target : 'app', $this->source->tableInfo('b_child')['foreign_keys'][0]['ref_schema'], 'incoming foreign key');
        $isMySql ? $this->source->select($target) : $this->source->select($this->databases[0], $target);
        $this->assertSame(2, (int) $this->source->fetchValue('SELECT COUNT(*) FROM ' . $this->source->quoteTable('a_parent')));
        $this->assertCount($isMySql ? 0 : 1, $this->source->tableInfo('a_parent')['triggers']);
    }

    /** @return array<string,array{0:string,1:string,2:array{type:string,name:string}}> */
    public static function omissions(): array
    {
        return [
            'pgsql' => ['pgsql', 'CREATE TABLE t (id INT PRIMARY KEY) PARTITION BY RANGE (id)', ['type' => 'partitioning', 'name' => 't']],
            'sqlsrv' => ['sqlsrv', "CREATE TABLE t (id INT PRIMARY KEY, secret INT MASKED WITH (FUNCTION = 'default()'))", ['type' => 'data mask of column', 'name' => 'secret']],
        ];
    }

    /** @dataProvider omissions */
    public function testCopyIntoAnotherSchemaAndWhatItLacks(string $engine, string $table, array $omission): void
    {
        $this->createRelatedTables($engine);
        $this->runSql(['CREATE SCHEMA app', $table]);
        $this->assertSame([$omission], $this->source->copyOmissions('t'));
        $this->source->copyTable('b_child', 'b_child', true, 'app');
        $this->source->select($this->databases[0], 'app');
        $this->assertSame(['b_child'], array_column($this->source->listTables(), 'name'));
        $this->expectException(ApiException::class);
        $this->source->copyTable('b_child', 'x', true, 'no_such_schema');
    }
}
