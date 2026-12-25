<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Stats;

use Ldb\Stats\ColumnKinds;
use Ldb\Stats\Histogram;
use Ldb\Stats\ProfileSql;
use Ldb\Stats\TableStats;
use PHPUnit\Framework\TestCase;

final class ProfileSqlTest extends TestCase
{
    public function testPlanFullWhenSmallOrForced(): void
    {
        $this->assertSame('full', ProfileSql::plan('mysql', false, 500, 1000, false, false)['mode']);
        $this->assertSame('full', ProfileSql::plan('pgsql', false, 5000000, 1000, true, true)['mode']);
        $this->assertSame('full', ProfileSql::plan('pgsql', false, 5000000, 0, false, true)['mode'], 'threshold 0 = never sample');
    }

    public function testPlanSamplesLargeTables(): void
    {
        $pg = ProfileSql::plan('pgsql', false, 1000000, 100000, false, true);
        $this->assertSame(['mode' => 'tablesample', 'rows' => 100000, 'percent' => 10.0], $pg);
        $tiny = ProfileSql::plan('sqlsrv', false, PHP_INT_MAX, 10, false, true);
        $this->assertSame(0.0001, $tiny['percent']);
        $this->assertSame(['mode' => 'limit', 'rows' => 100000, 'percent' => null], ProfileSql::plan('mysql', false, 1000000, 100000, false, false));
        $this->assertSame('limit', ProfileSql::plan('sqlite', false, 1000000, 100000, false, false)['mode']);
        // PostgreSQL relation without TABLESAMPLE support (foreign table) and unknown estimates use LIMIT.
        $this->assertSame('limit', ProfileSql::plan('pgsql', false, 1000000, 100000, false, false)['mode']);
        $this->assertSame('limit', ProfileSql::plan('pgsql', false, null, 100000, false, true)['mode']);
    }

    public function testViewsAreAlwaysSampledWithLimitUnlessFull(): void
    {
        $this->assertSame('limit', ProfileSql::plan('pgsql', true, 10, 100000, false, true)['mode']);
        $this->assertSame('full', ProfileSql::plan('pgsql', true, null, 100000, true, true)['mode']);
    }

    public function testSource(): void
    {
        $full = ['mode' => 'full', 'rows' => null, 'percent' => null];
        $this->assertSame('"t"', ProfileSql::source('pgsql', '"t"', ['"a"'], $full));
        $ts = ['mode' => 'tablesample', 'rows' => 100, 'percent' => 2.5];
        $this->assertSame('"s"."t" TABLESAMPLE SYSTEM (2.5000) REPEATABLE (42)', ProfileSql::source('pgsql', '"s"."t"', ['"a"'], $ts));
        $this->assertSame('[dbo].[t] TABLESAMPLE (2.5000 PERCENT) REPEATABLE (42)', ProfileSql::source('sqlsrv', '[dbo].[t]', ['[a]'], $ts));
        $lim = ['mode' => 'limit', 'rows' => 1000, 'percent' => null];
        $this->assertSame('(SELECT `a`, `b` FROM `d`.`t` LIMIT 1000) AS ldb_s', ProfileSql::source('mysql', '`d`.`t`', ['`a`', '`b`'], $lim));
        $this->assertSame('(SELECT TOP (1000) [a] FROM [dbo].[v]) AS ldb_s', ProfileSql::source('sqlsrv', '[dbo].[v]', ['[a]'], $lim));
        $this->assertSame('(SELECT * FROM "t" LIMIT 1000) AS ldb_s', ProfileSql::source('sqlite', '"t"', [], $lim));
    }

    public function testAggregateSkipsUnsupportedAggregates(): void
    {
        $int = ColumnKinds::classify('mysql', ['type' => 'int']);
        $text = ColumnKinds::classify('mysql', ['type' => 'longtext']);
        $sql = ProfileSql::aggregate('mysql', '`t`', [['`id`', $int], ['`body`', $text]]);
        $this->assertSame(
            'SELECT COUNT(*) AS n, COUNT(`id`) AS c0_nn, COUNT(DISTINCT `id`) AS c0_d, MIN(`id`) AS c0_mn, MAX(`id`) AS c0_mx, AVG(`id`) AS c0_avg, '
            . 'COUNT(`body`) AS c1_nn, AVG(CHAR_LENGTH(`body`)) AS c1_avg FROM `t`',
            $sql,
        );
        $ntext = ColumnKinds::classify('sqlsrv', ['type' => 'ntext']);
        $this->assertSame(
            'SELECT COUNT_BIG(*) AS n, COUNT_BIG(CASE WHEN [n] IS NOT NULL THEN 1 END) AS c0_nn FROM [t]',
            ProfileSql::aggregate('sqlsrv', '[t]', [['[n]', $ntext]]),
        );
        $money = ColumnKinds::classify('sqlsrv', ['type' => 'money']);
        $this->assertStringContainsString('AVG(CAST([m] AS FLOAT)) AS c0_avg', ProfileSql::aggregate('sqlsrv', '[t]', [['[m]', $money]]));
        $bytea = ColumnKinds::classify('pgsql', ['type' => 'bytea']);
        $this->assertStringContainsString('AVG(octet_length("b")) AS c0_avg', ProfileSql::aggregate('pgsql', '"t"', [['"b"', $bytea]]));
    }

    public function testTopValuesAliasesCannotShadowColumns(): void
    {
        $this->assertSame(
            'SELECT "n" AS ldb_v, COUNT(*) AS ldb_n FROM "t" GROUP BY "n" ORDER BY COUNT(*) DESC, "n" LIMIT 10',
            ProfileSql::topValues('pgsql', '"t"', '"n"'),
        );
        $this->assertSame(
            'SELECT TOP (5) [n] AS ldb_v, COUNT_BIG(*) AS ldb_n FROM [t] GROUP BY [n] ORDER BY COUNT_BIG(*) DESC, [n]',
            ProfileSql::topValues('sqlsrv', '[t]', '[n]', 5),
        );
    }

    public function testHistogramSql(): void
    {
        [$e, $w] = ProfileSql::histogramExpr('mysql', '`d`', 'date');
        $this->assertSame('(TO_SECONDS(`d`) - 62167219200)', $e);
        [$e, $w] = ProfileSql::histogramExpr('pgsql', '"d"', 'date');
        $this->assertSame('"d" IS NOT NULL AND isfinite("d")', $w);
        [$e, $w] = ProfileSql::histogramExpr('sqlite', '"x"', 'number');
        $this->assertSame("typeof(\"x\") IN ('integer', 'real')", $w);
        // Negative bounds are parenthesised (no "--" comment) and SQLite avoids FLOOR.
        $this->assertSame(
            'SELECT ldb_b, COUNT(*) AS ldb_n FROM (SELECT FLOOR(("x" - (-5.0)) / (2.50000000000000000E+0)) AS ldb_b FROM "t" WHERE "x" IS NOT NULL) ldb_h GROUP BY ldb_b',
            ProfileSql::bucketSql('pgsql', '"t"', '"x"', '"x" IS NOT NULL', -5.0, 2.5),
        );
        $this->assertStringContainsString('CAST(("x" - (0.0)) / (1.0) AS INTEGER)', ProfileSql::bucketSql('sqlite', '"t"', '"x"', '1', 0.0, 1.0));
    }

    public function testNumberLiteral(): void
    {
        $this->assertSame('3.0', ProfileSql::number(3.0));
        $this->assertSame('-12.0', ProfileSql::number(-12.0));
        $this->assertSame(0.1, (float) ProfileSql::number(0.1));
        $this->assertSame(1.0E+20, (float) ProfileSql::number(1.0E+20));
        $this->expectException(\InvalidArgumentException::class);
        ProfileSql::number(INF);
    }

    public function testColumnKinds(): void
    {
        $k = static fn(string $d, string $t): array => ColumnKinds::classify($d, ['type' => $t]);
        $this->assertSame('number', $k('pgsql', 'bigint')['kind']);
        $this->assertTrue($k('pgsql', 'bigint')['integer']);
        $this->assertSame('date', $k('pgsql', 'timestamp with time zone')['histogram']);
        $this->assertFalse($k('pgsql', 'json')['distinct'], 'json has no equality operator');
        $this->assertFalse($k('pgsql', 'boolean')['minmax'], 'no min(boolean)');
        $this->assertNull($k('pgsql', 'money')['avg']);
        $this->assertFalse($k('sqlsrv', 'text')['distinct']);
        $this->assertFalse($k('sqlsrv', 'image')['top']);
        $this->assertFalse($k('sqlsrv', 'bit')['minmax']);
        $this->assertFalse($k('mysql', 'mediumtext')['distinct']);
        $this->assertSame('length', $k('mysql', 'mediumtext')['avg']);
        $this->assertSame('spatial', $k('mysql', 'point')['kind']);
        $this->assertSame('number', $k('sqlite', 'BIGINT')['kind']);
        $this->assertSame('date', $k('sqlite', 'DATETIME')['kind']);
        $this->assertSame('string', $k('sqlite', 'VARCHAR')['kind']);
        $this->assertSame('other', $k('sqlite', '')['kind']);
        $this->assertSame('number', $k('sqlite', 'DECIMAL')['kind']);
        $this->assertSame(['json', null, null], [$k('sqlite', 'JSON')['kind'], $k('sqlite', 'JSON')['avg'], $k('sqlite', 'UUID')['avg']]);
    }

    public function testHistogramPlan(): void
    {
        $this->assertSame(['lo' => 0.0, 'hi' => 6.0, 'width' => 1.0, 'count' => 7], Histogram::plan(0, 6, true));
        $this->assertSame(['lo' => 0.0, 'hi' => 99.0, 'width' => 10.0, 'count' => 10], Histogram::plan(0, 99, true));
        $this->assertSame(['lo' => 0.0, 'hi' => 100.0, 'width' => 11.0, 'count' => 10], Histogram::plan(0, 100, true));
        $this->assertSame(['lo' => 5.0, 'hi' => 5.0, 'width' => 1.0, 'count' => 1], Histogram::plan(5, 5, false));
        $p = Histogram::plan(0, 1, false);
        $this->assertSame(10, $p['count']);
        $this->assertEqualsWithDelta(0.1, $p['width'], 1e-12);
    }

    public function testHistogramBucketsClampEdges(): void
    {
        $plan = Histogram::plan(0, 10, false);
        $b = Histogram::buckets($plan, [['ldb_b' => '0', 'ldb_n' => '3'], ['ldb_b' => '10', 'ldb_n' => '2'], ['ldb_b' => '-1', 'ldb_n' => 1], ['ldb_b' => null, 'ldb_n' => 9]], false);
        $this->assertCount(10, $b);
        $this->assertSame(4, $b[0]['count']);
        $this->assertSame(2, $b[9]['count'], 'the maximum lands in the last bucket');
        $this->assertSame(10.0, $b[9]['to']);
        $ints = Histogram::buckets(Histogram::plan(0, 99, true), [['ldb_b' => 3, 'ldb_n' => 1]], true);
        $this->assertSame(['from' => 30.0, 'to' => 39.0, 'count' => 1], $ints[3]);
        $last = Histogram::buckets(Histogram::plan(0, 36, true), [], true);
        $this->assertSame(['from' => 36.0, 'to' => 36.0, 'count' => 0], $last[9], 'the last bucket ends at the maximum, not at 39');
    }

    public function testInterruptionDetection(): void
    {
        $e = new \PDOException('timeout');
        $e->errorInfo = ['HY000', 3024, 'Query execution was interrupted, maximum statement execution time exceeded'];
        $this->assertTrue(TableStats::isInterruption($e));
        $e->errorInfo = ['57014', 7, 'canceling statement due to statement timeout'];
        $this->assertTrue(TableStats::isInterruption($e));
        $e->errorInfo = ['42883', 7, 'function min(json) does not exist'];
        $this->assertFalse(TableStats::isInterruption($e));
    }
}
