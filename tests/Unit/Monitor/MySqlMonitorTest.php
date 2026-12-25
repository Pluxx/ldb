<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Monitor;

use Ldb\Db\MySqlDriver;
use Ldb\Monitor\MySqlMonitor;
use PHPUnit\Framework\TestCase;

final class MySqlMonitorTest extends TestCase
{
    public function testWithoutAccessToTheSlowLogThePerformanceSchemaIsUsed(): void
    {
        $answer = function (array $rows): \PDOStatement {
            $statement = $this->createMock(\PDOStatement::class);
            $statement->method('fetchAll')->willReturn($rows);
            return $statement;
        };
        $pdo = $this->createMock(\PDO::class);
        $pdo->method('query')->willReturn($answer(['slow_query_log' => 'ON', 'log_output' => 'TABLE', 'performance_schema' => 'ON']));
        $pdo->method('prepare')->willReturnCallback(static function (string $sql) use ($answer): \PDOStatement {
            if (strpos($sql, 'mysql.slow_log') !== false) {
                throw new \PDOException('SELECT command denied');
            }
            return $answer([]);
        });
        $driver = $this->createMock(MySqlDriver::class);
        $driver->method('pdo')->willReturn($pdo);
        $monitor = new MySqlMonitor($driver);

        $log = $monitor->slowLog(5, 'auto', 'total');
        $this->assertSame(['digest', ['digest']], [$log['source'], $log['sources']]);

        $this->expectExceptionMessage('denied');
        $monitor->slowLog(5, 'slow_log', 'total');
    }
}
