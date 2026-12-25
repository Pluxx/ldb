<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Controller\TableController;
use Ldb\Http\ApiException;
use PHPUnit\Framework\TestCase;

/** Structure changes on SQL Server are applied completely or not at all. */
final class SqlSrvRunStatementsTest extends TestCase
{
    public function testFailureAlsoUndoesChangesAroundANestedTransaction(): void
    {
        $db = SqlSrvServer::driver();
        if ($db === null) {
            $this->markTestSkipped('SQL Server is not configured');
        }
        $db->pdo()->exec('DROP TABLE IF EXISTS run_statements; CREATE TABLE run_statements (id int, a int, b int, c AS (a + 1))');
        $run = new \ReflectionMethod(TableController::class, 'runStatements');
        $run->setAccessible(true);
        $controller = (new \ReflectionClass(TableController::class))->newInstanceWithoutConstructor();
        $changes = static fn(string $added): array => [
            'drop' => ['b'],
            'modify' => [['column' => 'c', 'definition' => ['name' => 'c', 'type' => 'int', 'generated' => 'a + 2']]],
            'add' => [['name' => $added, 'type' => 'int', 'nullable' => true]],
        ];
        $columns = static fn(): array => $db->pdo()->query("SELECT name FROM sys.columns WHERE object_id = OBJECT_ID('run_statements') ORDER BY name")->fetchAll(\PDO::FETCH_COLUMN);
        $table = 'run_statements';
        try {
            $run->invoke($controller, $db, $db->buildAlterTable($table, $changes('a')));
            $this->fail('the duplicate column was accepted');
        } catch (ApiException $e) {
            $this->assertSame(['a', 'b', 'c', 'id'], $columns());
        }
        $run->invoke($controller, $db, $db->buildAlterTable($table, $changes('d')));
        $this->assertSame(['a', 'c', 'd', 'id'], $columns());
        $db->pdo()->exec('DROP TABLE run_statements');
    }
}
