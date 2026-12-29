<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\SqliteDriver;
use PHPUnit\Framework\TestCase;

/** A structure change through the SQLite table rebuild must leave everything else as it was. */
final class SqliteTableRebuildTest extends TestCase
{
    private ?SqliteDriver $d = null;
    private string $file = '';

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite not available');
        }
        $this->file = (string) tempnam(sys_get_temp_dir(), 'ldb_rebuild_');
        $this->d = new SqliteDriver();
        $this->d->connect(['driver' => 'sqlite', 'file' => $this->file, 'options' => []]);
        $this->runSql([
            'CREATE TABLE owner (id INTEGER PRIMARY KEY, code TEXT UNIQUE)',
            "CREATE TABLE item (
                id INTEGER PRIMARY KEY AUTOINCREMENT, -- the key, never reused
                owner_id INT CONSTRAINT fk_owner REFERENCES owner(id) ON DELETE SET NULL DEFERRABLE INITIALLY DEFERRED,
                qty INT NOT NULL ON CONFLICT ABORT DEFAULT (1 + 1) CONSTRAINT positive CHECK (qty > 0),
                sku VARCHAR(20) COLLATE NOCASE UNIQUE ON CONFLICT REPLACE,
                note TEXT DEFAULT 'qty, (note)', -- free text
                total INT GENERATED ALWAYS AS (qty * 2) STORED,
                -- a word in a string is no column: 'note'
                CONSTRAINT qty_max CHECK (qty < 100 AND note <> 'sku')
                UNIQUE (owner_id, qty) ON CONFLICT IGNORE
            )",
            'CREATE INDEX ix_desc ON item (qty DESC, note COLLATE NOCASE)',
            'CREATE INDEX ix_part ON item (lower(note)) WHERE qty > 1',
            'CREATE TABLE item_log (item_qty INT, n INT REFERENCES item(sku))',
            'CREATE TRIGGER tr_item AFTER UPDATE OF qty ON item BEGIN INSERT INTO item_log (item_qty) VALUES (NEW.qty); END',
            'CREATE VIEW v_item AS SELECT id, qty FROM item',
            "INSERT INTO owner VALUES (1, 'a')",
            "INSERT INTO item (id, owner_id, qty, sku, note) VALUES (1, 1, 2, 'A1', 'x'), (2, 1, 3, 'A2', 'y'), (9, NULL, 4, 'A9', NULL)",
            'DELETE FROM item WHERE id = 9',
        ]);
    }

    protected function tearDown(): void
    {
        $this->d = null;
        if ($this->file !== '') {
            @unlink($this->file);
        }
    }

    private function runSql(array $sqls): void
    {
        foreach ($sqls as $sql) {
            $this->d->query($sql, 1);
        }
    }

    /** @return string[] executed statements */
    private function alter(string $table, array $spec): array
    {
        $sqls = $this->d->buildAlterTable($table, $spec);
        $this->runSql($sqls);
        $this->assertSame([], $this->d->query('PRAGMA foreign_key_check', 5)['rows']);
        return $sqls;
    }

    private function sql(string $name): string
    {
        return (string) $this->d->fetchValue('SELECT sql FROM sqlite_master WHERE name = ?', [$name]);
    }

    /** modify entry as the structure form sends it. */
    private function modify(string $table, string $column, array $patch): array
    {
        $c = array_column($this->d->tableInfo($table)['columns'], null, 'name')[$column];
        $definition = array_intersect_key($c, array_flip(['name', 'type', 'length', 'unsigned', 'nullable', 'default_kind', 'default', 'auto_increment', 'comment', 'collation']));
        if ($c['generated']) {
            $definition['generated'] = $c['generated'];
        }
        if ($c['extra']) {
            $definition['extra'] = $c['extra'];
        }
        return ['column' => $column, 'definition' => $patch + $definition];
    }

    public function testUnchangedPartsStayAsWritten(): void
    {
        $before = $this->sql('item');
        $indexes = [$this->sql('ix_desc'), $this->sql('ix_part'), $this->sql('tr_item')];
        $this->alter('item', ['modify' => [$this->modify('item', 'note', ['type' => 'CLOB'])]]);

        $normalize = static fn(string $sql): string => trim((string) preg_replace('/\s+/', ' ', $sql));
        $expected = str_replace(['CREATE TABLE item', 'note TEXT DEFAULT', "\n                UNIQUE (owner"], ['CREATE TABLE "item"', 'note CLOB DEFAULT', ",\n                UNIQUE (owner"], $before);
        $this->assertSame($normalize($expected), $normalize(str_replace("\n,", ',', $this->sql('item'))));
        $this->assertSame($indexes, [$this->sql('ix_desc'), $this->sql('ix_part'), $this->sql('tr_item')]);

        $this->runSql(["INSERT INTO item (qty, sku) VALUES (5, 'B')", 'UPDATE item SET qty = 6 WHERE id = 1']);
        $this->assertSame(10, (int) $this->d->fetchValue('SELECT max(id) FROM item'), 'ids of deleted rows are not used again');
        $this->assertSame(6, (int) $this->d->fetchValue('SELECT item_qty FROM item_log'));
        $this->assertCount(3, $this->d->query('SELECT * FROM v_item', 10)['rows']);
    }

    /** SQLite keeps the table name of a trigger as it was typed. */
    public function testTriggerWithTheTableNameInAnotherCaseSurvives(): void
    {
        $this->d->pdo()->exec('CREATE TABLE Mixed (a, b); CREATE TRIGGER tr_mixed AFTER INSERT ON mixed BEGIN SELECT 1; END');
        $sql = $this->d->buildAlterTable('Mixed', ['modify' => [['column' => 'a', 'definition' => ['name' => 'a', 'type' => 'TEXT']]]]);
        $this->assertStringContainsString('tr_mixed', implode(";\n", $sql));
        $this->assertContains(['tr_mixed', 'Mixed'], array_map(static fn(array $t): array => [$t['name'], $t['table']], $this->d->listTriggers()));
    }

    public function testPositionAfterAColumnRenamedByTheSameChange(): void
    {
        $this->d->pdo()->exec('CREATE TABLE pos (a INTEGER PRIMARY KEY, b TEXT, c TEXT)');
        $this->alter('pos', [
            'modify' => [
                ['after' => 'c2'] + $this->modify('pos', 'a', ['name' => 'a2']),
                $this->modify('pos', 'c', ['name' => 'c2', 'type' => 'CLOB']),
            ],
            'add' => [['name' => 'x', 'type' => 'TEXT', 'nullable' => true, 'after' => 'c2']],
        ]);
        $info = $this->d->tableInfo('pos');
        $this->assertSame(['b', 'c2', 'x', 'a2'], array_column($info['columns'], 'name'));
        $this->assertStringNotContainsString('AUTOINCREMENT', $this->sql('pos'));
    }

    public function testRenameWithTypeChangeReachesEverythingThatUsesTheColumn(): void
    {
        $this->alter('item', ['modify' => [
            $this->modify('item', 'qty', ['name' => 'amount', 'type' => 'BIGINT']),
            $this->modify('item', 'sku', ['name' => 'code']),
        ]]);
        $sql = $this->sql('item');
        foreach (['CHECK ("amount" > 0)', 'BIGINT NOT NULL ON CONFLICT ABORT DEFAULT (1 + 1) CONSTRAINT positive', 'qty_max CHECK ("amount" < 100', 'AS ("amount" * 2) STORED', 'UNIQUE ON CONFLICT REPLACE'] as $part) {
            $this->assertStringContainsString($part, $sql);
        }
        $this->assertStringContainsString('"amount" DESC', $this->sql('ix_desc'));
        $this->assertStringContainsString('REFERENCES item("code")', $this->sql('item_log'));
        $this->runSql(['UPDATE item SET amount = 7 WHERE id = 2']);
        $this->assertSame(7, (int) $this->d->fetchValue('SELECT item_qty FROM item_log'));
        $this->assertCount(2, $this->d->query('SELECT * FROM v_item', 10)['rows']);
    }

    public function testRenameToTheNameOfAnotherChangedColumn(): void
    {
        $this->runSql(['CREATE TABLE s (a INT, b TEXT, c TEXT, CHECK (a > 0))', "INSERT INTO s VALUES (1, 'b', 'c')"]);
        $this->alter('s', ['modify' => [$this->modify('s', 'a', ['name' => 'b']), $this->modify('s', 'b', ['name' => 'a'])]]);
        $this->assertSame([1, 'b', 'c'], $this->d->browse('s', [])['rows'][0]);
        $this->assertSame(['b', 'a', 'c'], array_column($this->d->tableInfo('s')['columns'], 'name'));
        $this->alter('s', ['drop' => ['c'], 'modify' => [$this->modify('s', 'b', ['name' => 'c', 'type' => 'BIGINT'])]]);
        $this->assertSame([1, 'b'], $this->d->browse('s', [])['rows'][0]);
        $this->assertSame(['c', 'a'], array_column($this->d->tableInfo('s')['columns'], 'name'));
        $this->assertStringContainsString('CHECK ("c" > 0)', $this->sql('s'));
    }

    /** The name of a key without one comes from its columns, so the rename changes it. */
    public function testDroppedKeyOfARenamedColumn(): void
    {
        $this->runSql(['CREATE TABLE f (a INT REFERENCES owner(id), b INT REFERENCES owner(id))']);
        $this->alter('f', ['modify' => [$this->modify('f', 'a', ['name' => 'b']), $this->modify('f', 'b', ['name' => 'c'])], 'drop_fk' => ['fk_b']]);
        $this->assertSame([['b']], array_column($this->d->tableInfo('f')['foreign_keys'], 'columns'));
    }

    public function testColumnBecomesGeneratedOrLosesTheRowid(): void
    {
        $this->runSql(['CREATE TABLE g (id INTEGER PRIMARY KEY, n INT DEFAULT 5)', 'INSERT INTO g (id) VALUES (3)']);
        $this->alter('g', ['modify' => [
            $this->modify('g', 'n', ['generated' => 'id + 1', 'extra' => 'STORED GENERATED']),
            $this->modify('g', 'id', ['type' => 'TEXT', 'auto_increment' => false]),
        ]]);
        $this->assertEquals([['id' => '3', 'n' => 4]], $this->d->fetchAll('SELECT * FROM g')); // PHP < 8.1 returns numbers as strings
        $this->assertFalse($this->d->tableInfo('g')['columns'][0]['nullable'], 'the rowid column never held NULL');
    }

    public function testDroppedKeysAndConstraints(): void
    {
        $this->runSql(['DROP TRIGGER tr_item', 'DROP TABLE item_log']);
        $info = $this->d->tableInfo('item');
        $this->assertSame('DEFERRABLE INITIALLY DEFERRED', $info['foreign_keys'][0]['deferrable']);
        $unique = array_values(array_filter($info['indexes'], static fn(array $ix): bool => $ix['columns'] === ['sku']))[0]['name'];
        $this->alter('item', ['drop_fk' => ['fk_owner_id'], 'drop_index' => [$unique], 'drop_check' => ['CHECK (qty>0)'], 'add_check' => ['CONSTRAINT note_len CHECK (length(note) < 9)']]);
        $sql = $this->sql('item');
        $this->assertStringNotContainsString('REFERENCES', $sql);
        $this->assertStringNotContainsString('REPLACE', $sql);
        $this->assertStringNotContainsString('positive', $sql);
        $this->assertStringContainsString('note_len', $sql);
        $this->assertStringContainsString('COLLATE NOCASE', $sql);

        // "note" also stands in strings and comments, which must not take other constraints with it
        $this->runSql(['DROP INDEX ix_desc', 'DROP INDEX ix_part']);
        $this->alter('item', ['drop' => ['total']]);
        $this->alter('item', ['drop' => ['owner_id'], 'modify' => [$this->modify('item', 'qty', ['nullable' => true, 'default_kind' => 'null', 'default' => null])]]);
        $this->assertStringContainsString('qty_max CHECK (qty < 100', $this->sql('item'));
        $this->assertStringNotContainsString('UNIQUE', $this->sql('item'));
        $qty = array_column($this->d->tableInfo('item')['columns'], null, 'name')['qty'];
        $this->assertSame([true, 'null'], [$qty['nullable'], $qty['default_kind']]);
    }

    public function testPrimaryKeyChanges(): void
    {
        $this->runSql(['CREATE TABLE k (a INT, b TEXT, PRIMARY KEY (a DESC, b)) WITHOUT ROWID', "INSERT INTO k VALUES (1, 'x')"]);
        $this->alter('k', ['modify' => [$this->modify('k', 'b', ['type' => 'VARCHAR', 'length' => '9'])]]);
        $this->assertStringContainsString('PRIMARY KEY (a DESC, b)', $this->sql('k'));
        $this->assertStringContainsString('WITHOUT ROWID', $this->sql('k'));

        $this->runSql(['CREATE TABLE p (id INTEGER PRIMARY KEY, v TEXT)', "INSERT INTO p VALUES (4, 'x')"]);
        $this->alter('p', ['modify' => [$this->modify('p', 'id', ['name' => 'pid', 'comment' => null])]]);
        $this->assertStringNotContainsString('AUTOINCREMENT', $this->sql('p'), 'the form ticks auto_increment for every rowid key');
        $this->alter('p', ['add_index' => [['name' => 'PRIMARY', 'columns' => ['v'], 'primary' => true]]]);
        $this->assertSame(['v'], array_column(array_filter($this->d->tableInfo('p')['columns'], static fn(array $c): bool => $c['primary']), 'name'));
        $this->assertSame(1, substr_count($this->sql('p'), 'PRIMARY KEY'));

        $this->runSql(['CREATE TABLE q (id INT, PRIMARY KEY (id))']);
        $this->alter('q', ['modify' => [$this->modify('q', 'id', ['type' => 'INTEGER', 'nullable' => false, 'auto_increment' => true])]]);
        $this->assertStringContainsString('PRIMARY KEY AUTOINCREMENT', $this->sql('q'));
    }

    public function testFailingNewIndexUndoesTheRebuild(): void
    {
        $this->d->pdo()->exec('UPDATE item SET note = 1');
        $before = $this->sql('item');
        $change = ['modify' => [$this->modify('item', 'note', ['type' => 'CLOB'])], 'add_index' => [['name' => 'u_note', 'unique' => true, 'columns' => ['note']]]];
        try {
            $this->alter('item', $change);
            $this->fail('duplicates in a unique index');
        } catch (\PDOException $e) {
            $this->assertSame($before, $this->sql('item'));
        }
        $this->d->pdo()->exec('UPDATE item SET note = id');
        $this->alter('item', $change);
        $this->assertNotSame('', $this->sql('u_note'));
    }
}
