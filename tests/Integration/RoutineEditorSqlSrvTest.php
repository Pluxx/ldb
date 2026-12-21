<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Db\SqlSrvDriver;
use Ldb\Http\ApiException;
use Ldb\Routine\RoutineEditor;
use Ldb\Routine\SqlSrvRoutineEditor;
use PHPUnit\Framework\TestCase;

/**
 * Routine / trigger editor against a real SQL Server (env LDB_TEST_SQLSRV_DSN / _USER / _PASS, see
 * SqlSrvServer). A throwaway database "ldb_it_<random>" with a table "items" is created and dropped.
 */
final class RoutineEditorSqlSrvTest extends TestCase
{
    private static ?SqlSrvDriver $d = null;
    private static string $db = '';
    private static array $params = [];

    public static function setUpBeforeClass(): void
    {
        self::$d = null;
        $params = SqlSrvServer::params(null);
        if ($params === null) {
            return;
        }
        self::$params = $params;
        $d = new SqlSrvDriver();
        $d->connect($params);
        self::$db = 'ldb_it_' . bin2hex(random_bytes(4));
        $d->createDatabase(self::$db, 'Latin1_General_100_CI_AS_SC_UTF8');
        $d->select(self::$db, 'dbo');
        $d->pdo()->exec('CREATE TABLE items (id int IDENTITY(1,1) PRIMARY KEY, label nvarchar(50) NOT NULL)');
        $d->pdo()->exec('CREATE TABLE item_log (id int IDENTITY(1,1) PRIMARY KEY, msg nvarchar(100) NOT NULL)');
        $d->pdo()->exec("INSERT INTO items (label) VALUES (N'a'), (N'b'), (N'ü')");
        self::$d = $d;
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$d !== null) {
            $d = new SqlSrvDriver();
            $d->connect(self::$params);
            self::$d = null;
            gc_collect_cycles();
            $d->pdo()->exec('ALTER DATABASE ' . $d->quoteIdentifier(self::$db) . ' SET SINGLE_USER WITH ROLLBACK IMMEDIATE');
            $d->dropDatabase(self::$db);
        }
    }

    protected function setUp(): void
    {
        if (self::$d === null) {
            $this->markTestSkipped('Set LDB_TEST_SQLSRV_DSN/USER/PASS to run SQL Server integration tests');
        }
    }

    private function editor(): SqlSrvRoutineEditor
    {
        $e = RoutineEditor::forDriver(self::$d);
        $this->assertInstanceOf(SqlSrvRoutineEditor::class, $e);
        return $e;
    }

    private function save(SqlSrvRoutineEditor $e, array $plan, string $kind = 'routine'): void
    {
        $e->executePlan($e->prepareSave($kind, $plan, null));
    }

    private function assertNotFound(callable $fn): void
    {
        try {
            $fn();
            $this->fail('Expected not_found');
        } catch (ApiException $ex) {
            $this->assertSame('not_found', $ex->getErrorCode());
        }
    }

    public function testProcedureWithOutputParametersRoundTrip(): void
    {
        $e = $this->editor();
        $this->assertTrue($e->canCreateOrAlter());
        $def = [
            'type' => 'PROCEDURE', 'name' => 'count_items', 'comment' => "it's counting",
            'parameters' => [
                ['mode' => 'IN', 'name' => '@prefix', 'type' => 'nvarchar(10)', 'default' => "N'%'"],
                ['mode' => 'OUT', 'name' => '@n', 'type' => 'int'],
            ],
            'body' => "BEGIN\n  SELECT id, label FROM dbo.items WHERE label LIKE @prefix ORDER BY id;\n  SELECT @n = COUNT(*) FROM dbo.items WHERE label LIKE @prefix;\n  RETURN 7;\nEND",
        ];
        $this->save($e, $e->buildRoutineSave($def, null));

        $info = $e->routineInfo('count_items');
        $this->assertSame('PROCEDURE', $info['type']);
        $this->assertSame("it's counting", $info['comment']);
        $this->assertSame([
            ['mode' => 'IN', 'name' => '@prefix', 'type' => 'nvarchar(10)', 'default' => "N'%'"],
            ['mode' => 'OUT', 'name' => '@n', 'type' => 'int', 'default' => null],
        ], $info['parameters']);
        $this->assertSame($def['body'], $info['body']);
        $this->assertFalse($info['encrypted']);
        $this->assertNotFound(fn() => $e->routineInfo('count_items', 'FUNCTION'));
        $this->assertNotFound(fn() => $e->routineInfo('nope'));

        // default for @prefix, @n is OUTPUT
        $res = $e->execute($info, [['default' => true], ['null' => true]], 10, false);
        $this->assertCount(1, $res['results']);
        $this->assertSame([[1, 'a'], [2, 'b'], [3, 'ü']], $res['results'][0]['rows']);
        $out = array_column($res['out'], 'value', 'name');
        $this->assertEquals(7, $out['RETURN_VALUE']);
        $this->assertEquals(3, $out['@n']);
        $res = $e->execute($info, [['value' => 'b%'], ['null' => true]], 10, false);
        $this->assertEquals(1, array_column($res['out'], 'value', 'name')['@n']);

        // edit in place (CREATE OR ALTER, comment dropped)
        $edited = ['body' => "BEGIN\n  SELECT @n = 42;\nEND", 'comment' => ''] + $def;
        $plan = $e->buildRoutineSave($edited, $info);
        $this->assertStringStartsWith('CREATE OR ALTER PROCEDURE', $plan['sql'][0]);
        $this->save($e, $plan);
        $info = $e->routineInfo('count_items');
        $this->assertSame('', $info['comment']);
        $this->assertEquals(42, array_column($e->execute($info, [[], []], 10, false)['out'], 'value', 'name')['@n']);

        // rename: DROP + CREATE in one transaction
        $plan = $e->buildRoutineSave(['name' => 'count_items2'] + $edited, $info);
        $this->assertSame(['grants_lost'], $plan['warnings']);
        $this->save($e, $plan);
        $this->assertNotFound(fn() => $e->routineInfo('count_items'));
        $this->save($e, $e->buildRoutineDrop('count_items2', 'PROCEDURE'));
        $this->assertNotFound(fn() => $e->routineInfo('count_items2'));
    }

    public function testScalarInlineAndMultiStatementFunctions(): void
    {
        $e = $this->editor();
        $this->save($e, $e->buildRoutineSave([
            'type' => 'FUNCTION', 'name' => 'twice', 'parameters' => [['name' => '@a', 'type' => 'decimal(10, 2)']],
            'returns' => 'decimal(12, 2)', 'body' => 'BEGIN RETURN @a * 2 END', 'schemabinding' => true,
        ], null));
        $this->save($e, $e->buildRoutineSave([
            'type' => 'FUNCTION', 'name' => 'items_like', 'parameters' => [['name' => '@p', 'type' => 'nvarchar(10)']],
            'returns' => 'TABLE', 'body' => 'RETURN (SELECT id, label FROM dbo.items WHERE label LIKE @p)',
        ], null));
        $this->save($e, $e->buildRoutineSave([
            'type' => 'FUNCTION', 'name' => 'numbers', 'parameters' => [['name' => '@n', 'type' => 'int']],
            'returns' => '@t TABLE (i int)', 'body' => "BEGIN\n  DECLARE @i int = 1;\n  WHILE @i <= @n BEGIN INSERT @t VALUES (@i); SET @i += 1; END;\n  RETURN;\nEND",
        ], null));

        $twice = $e->routineInfo('twice', 'FUNCTION');
        $this->assertSame('scalar', $twice['function_kind']);
        $this->assertSame('decimal(12,2)', str_replace(' ', '', (string) $twice['returns']));
        $this->assertTrue($twice['schemabinding']);
        $this->assertEquals(5, $e->execute($twice, [['value' => '2.5']], 10, false)['results'][0]['rows'][0][0]);

        $like = $e->routineInfo('items_like');
        $this->assertSame('inline', $like['function_kind']);
        $this->assertSame([[1, 'a']], $e->execute($like, [['value' => 'a']], 10, false)['results'][0]['rows']);

        $numbers = $e->routineInfo('numbers');
        $this->assertSame('multi', $numbers['function_kind']);
        $this->assertSame('@t TABLE (i int)', $numbers['returns']);
        $this->assertSame([[1], [2], [3]], $e->execute($numbers, [['value' => '3']], 10, false)['results'][0]['rows']);

        // scalar -> inline cannot be ALTERed: DROP + CREATE
        $plan = $e->buildRoutineSave(['returns' => 'TABLE', 'body' => 'RETURN (SELECT @a * 3 AS x)', 'schemabinding' => false] + $twice, $twice);
        $this->assertSame('DROP FUNCTION [dbo].[twice]', $plan['sql'][0]);
        $this->save($e, $plan);
        $this->assertSame('inline', $e->routineInfo('twice')['function_kind']);

        foreach (['twice', 'items_like', 'numbers'] as $f) {
            $this->save($e, $e->buildRoutineDrop($f, 'FUNCTION'));
        }
    }

    public function testTriggerRoundTrip(): void
    {
        $e = $this->editor();
        $def = [
            'name' => 'items_audit', 'table' => 'items', 'timing' => 'AFTER', 'events' => ['INSERT', 'DELETE'],
            'body' => "BEGIN\n  SET NOCOUNT ON;\n  INSERT INTO dbo.item_log (msg) SELECT N'+' + label FROM inserted;\nEND",
        ];
        $this->save($e, $e->buildTriggerSave($def, null), 'trigger');
        $info = $e->triggerInfo('items_audit');
        $this->assertSame('items', $info['table']);
        $this->assertSame('AFTER', $info['timing']);
        $this->assertSame(['INSERT', 'DELETE'], $info['events']);
        $this->assertSame($def['body'], $info['body']);
        $this->assertTrue($info['enabled']);

        self::$d->pdo()->exec("INSERT INTO dbo.items (label) VALUES (N'trig')");
        $this->assertSame('+trig', self::$d->pdo()->query('SELECT TOP 1 msg FROM dbo.item_log ORDER BY id DESC')->fetchColumn());

        $plan = $e->buildTriggerSave(['events' => ['UPDATE']] + $def, $info);
        $this->assertStringStartsWith('CREATE OR ALTER TRIGGER [dbo].[items_audit]', $plan['sql'][0]);
        $this->save($e, $plan, 'trigger');
        $this->assertSame(['UPDATE'], $e->triggerInfo('items_audit')['events']);

        $this->save($e, $e->buildTriggerDrop('items_audit', 'items'), 'trigger');
        $this->assertNotFound(fn() => $e->triggerInfo('items_audit'));
        self::$d->pdo()->exec("DELETE FROM dbo.items WHERE label = N'trig'");
    }
}
