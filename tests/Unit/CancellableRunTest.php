<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit;

use Ldb\Db\SqliteDriver;
use Ldb\Http\ApiException;
use Ldb\Sql\CancellableRun;
use Ldb\Tests\Unit\Support\FakeSqliteDriver;
use PHPUnit\Framework\TestCase;

/** Cancellation of table.browse (CancellableRun + the driver's is_cancelled hook). */
final class CancellableRunTest extends TestCase
{
    public function testReturnsTheResultWhenNotCancelled(): void
    {
        $res = CancellableRun::run(new FakeSqliteDriver(), static fn(): array => ['ok' => 1], static fn(): bool => false);
        $this->assertSame(['ok' => 1], $res);
    }

    public function testFlaggedRunEndsAsCancelledEvenWhenTheWorkSucceeded(): void
    {
        $this->assertCancelled(static fn(): array => ['ok' => 1], static fn(): bool => true);
    }

    public function testDatabaseErrorOfAFlaggedRunIsACancel(): void
    {
        $this->assertCancelled(static function (): void {
            throw new \PDOException('connection lost');
        }, static fn(): bool => true);
    }

    public function testMysqlInterruptedErrorIsACancel(): void
    {
        $e = new \PDOException('Query execution was interrupted');
        $e->errorInfo = ['70100', 1317, 'Query execution was interrupted'];
        $this->assertCancelled(static function () use ($e): void {
            throw $e;
        }, static fn(): bool => false);
    }

    public function testOtherDatabaseErrorsAreRethrown(): void
    {
        $e = new \PDOException('no such table');
        $e->errorInfo = ['HY000', 1, 'no such table'];
        try {
            CancellableRun::run(new FakeSqliteDriver(), static function () use ($e): void {
                throw $e;
            }, static fn(): bool => false);
            $this->fail('expected the PDOException');
        } catch (\PDOException $caught) {
            $this->assertSame($e, $caught);
        }
    }

    public function testBrowseStopsBeforeTheCountWhenCancelled(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite not available');
        }
        $dir = sys_get_temp_dir() . '/ldb_cancel_' . bin2hex(random_bytes(4));
        mkdir($dir);
        $file = $dir . '/t.sqlite';
        try {
            $db = new SqliteDriver();
            $db->connect(['driver' => 'sqlite', 'file' => $file, 'create' => true, 'options' => []]);
            $db->pdo()->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
            $db->pdo()->exec("INSERT INTO t VALUES (1, 'a'), (2, 'b')");

            $res = $db->browse('t', ['page' => 1, 'per_page' => 10, 'is_cancelled' => static fn(): bool => false]);
            $this->assertCount(2, $res['rows']);
            $this->assertSame(2, $res['total']);

            $polls = 0;
            try {
                $db->browse('t', ['page' => 1, 'per_page' => 10, 'is_cancelled' => static function () use (&$polls): bool {
                    $polls++;
                    return true;
                }]);
                $this->fail('expected a cancelled ApiException');
            } catch (ApiException $e) {
                $this->assertSame('cancelled', $e->getErrorCode());
            }
            $this->assertSame(1, $polls);
        } finally {
            unset($db);
            @unlink($file);
            @rmdir($dir);
        }
    }

    /** @param callable():mixed $work @param callable():bool $isCancelled */
    private function assertCancelled(callable $work, callable $isCancelled): void
    {
        try {
            CancellableRun::run(new FakeSqliteDriver(), $work, $isCancelled);
            $this->fail('expected a cancelled ApiException');
        } catch (ApiException $e) {
            $this->assertSame('cancelled', $e->getErrorCode());
        }
    }
}
