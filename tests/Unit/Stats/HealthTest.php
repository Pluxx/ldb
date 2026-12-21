<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Stats;

use Ldb\Stats\Headroom;
use Ldb\Stats\HealthRules;
use PHPUnit\Framework\TestCase;

final class HealthTest extends TestCase
{
    public function testMaxForTypes(): void
    {
        $this->assertSame('2147483647', Headroom::maxFor('mysql', 'int'));
        $this->assertSame('4294967295', Headroom::maxFor('mysql', 'int', true));
        $this->assertSame('18446744073709551615', Headroom::maxFor('mysql', 'bigint', true));
        $this->assertSame('255', Headroom::maxFor('mysql', 'tinyint', true));
        $this->assertSame('8388607', Headroom::maxFor('mysql', 'mediumint'));
        $this->assertSame('32767', Headroom::maxFor('pgsql', 'smallint'));
        $this->assertSame('2147483647', Headroom::maxFor('pgsql', 'integer', true), 'unsigned is MySQL only');
        $this->assertSame('9223372036854775807', Headroom::maxFor('pgsql', 'int8'));
        $this->assertSame('255', Headroom::maxFor('sqlsrv', 'tinyint'));
        $this->assertSame('99999', Headroom::maxFor('sqlsrv', 'numeric', false, 5));
        $this->assertSame('9223372036854775807', Headroom::maxFor('sqlite', 'INTEGER'));
        $this->assertNull(Headroom::maxFor('pgsql', 'uuid'));
    }

    public function testPercentAndLevels(): void
    {
        $this->assertSame(50.0, Headroom::percent('1073741823', '2147483647'));
        $this->assertSame(100.0, Headroom::percent('18446744073709551615', '18446744073709551615'));
        $this->assertNull(Headroom::percent(null, '127'));
        $this->assertSame('ok', Headroom::level(74.99));
        $this->assertSame('warning', Headroom::level(75.0));
        $this->assertSame('warning', Headroom::level(89.9));
        $this->assertSame('danger', Headroom::level(90.0));
        $this->assertSame('ok', Headroom::level(null));
        $e = Headroom::entry('id', 'tinyint', '120', '127');
        $this->assertSame('danger', $e['level']);
        $this->assertSame(94.49, $e['percent']);
    }

    public function testDecimalHelpers(): void
    {
        $this->assertSame('18446744073709551614', Headroom::minusOne('18446744073709551615'));
        $this->assertSame('99', Headroom::minusOne('100'));
        $this->assertSame('0', Headroom::minusOne('1'));
        $this->assertSame('0', Headroom::minusOne('0'));
        $this->assertSame('2147483647', Headroom::min('9223372036854775807', '2147483647'));
        $this->assertSame('32767', Headroom::min('32767', null));
        $this->assertSame('100', Headroom::min('100', '200'));
    }

    private static function ids(array $w): array
    {
        return array_column($w, 'id');
    }

    public function testStructureWarnings(): void
    {
        $w = HealthRules::warnings('mysql', ['primary_key' => false, 'index_count' => 0, 'size' => []]);
        $this->assertSame(['no_primary_key', 'no_indexes'], self::ids($w));
        $w = HealthRules::warnings('mysql', ['primary_key' => true, 'index_count' => 1, 'identity' => [Headroom::entry('id', 'int', '2000000000', '2147483647')]]);
        $this->assertSame(['headroom'], self::ids($w));
        $this->assertSame('danger', $w[0]['severity']);
        $this->assertSame('id', $w[0]['params']['column']);
    }

    public function testMySqlFragmentation(): void
    {
        $base = ['primary_key' => true, 'index_count' => 1];
        $w = HealthRules::warnings('mysql', $base + ['size' => ['data' => 40000000, 'index' => 10000000, 'free' => 20000000]]);
        $this->assertSame(['fragmented'], self::ids($w));
        $this->assertSame('optimize', $w[0]['action']);
        $this->assertSame([], HealthRules::warnings('mysql', $base + ['size' => ['data' => 400000000, 'index' => 0, 'free' => 20000000]]), 'below 20 %');
        $this->assertSame([], HealthRules::warnings('mysql', $base + ['size' => ['data' => 100, 'index' => 0, 'free' => 4000000]]), 'below 10 MiB');
    }

    public function testPostgresMaintenance(): void
    {
        $base = ['primary_key' => true, 'index_count' => 1, 'rows' => ['estimate' => 10000]];
        $analyzed = ['last_analyze' => null, 'last_autoanalyze' => '2026-01-01T00:00:00Z'];
        $w = HealthRules::warnings('pgsql', $base + ['dead' => ['live' => 8000, 'dead' => 4000, 'modified_since_analyze' => 0], 'maintenance' => $analyzed]);
        $this->assertSame(['dead_tuples'], self::ids($w));
        $this->assertSame('vacuum', $w[0]['action']);
        $this->assertSame(33.3, $w[0]['params']['percent']);

        $w = HealthRules::warnings('pgsql', $base + ['dead' => ['live' => 10000, 'dead' => 0, 'modified_since_analyze' => 0], 'maintenance' => []]);
        $this->assertSame(['never_analyzed'], self::ids($w));
        $this->assertSame('analyze', $w[0]['action']);

        $w = HealthRules::warnings('pgsql', $base + ['dead' => ['live' => 10000, 'dead' => 10, 'modified_since_analyze' => 5000], 'maintenance' => $analyzed]);
        $this->assertSame(['stale_stats'], self::ids($w));

        $empty = ['primary_key' => true, 'index_count' => 1, 'rows' => ['estimate' => 0, 'exact' => 0]];
        $this->assertSame([], HealthRules::warnings('pgsql', $empty + ['dead' => ['live' => 0, 'dead' => 0], 'maintenance' => []]), 'empty table');
    }

    public function testSqliteFreePages(): void
    {
        $base = ['primary_key' => true, 'index_count' => 1];
        $w = HealthRules::warnings('sqlite', $base + ['size' => ['free' => 3000000, 'file' => 10000000]]);
        $this->assertSame(['sqlite_free'], self::ids($w));
        $this->assertSame('vacuum', $w[0]['action']);
        $this->assertSame([], HealthRules::warnings('sqlite', $base + ['size' => ['free' => 3000000, 'file' => 100000000]]));
    }
}
