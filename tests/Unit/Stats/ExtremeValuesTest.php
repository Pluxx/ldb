<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Stats;

use Ldb\Db\SqliteDriver;
use Ldb\Stats\TableStats;
use PHPUnit\Framework\TestCase;

/** Column details with values whose range does not fit a double (hostile or extreme data). */
final class ExtremeValuesTest extends TestCase
{
    public function testHistogramIsSkippedWhenTheRangeOverflows(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite not available');
        }
        $file = (string) tempnam(sys_get_temp_dir(), 'ldb_extreme_');
        try {
            $db = new SqliteDriver();
            $db->connect(['driver' => 'sqlite', 'file' => $file, 'create' => true, 'options' => []]);
            $db->pdo()->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, x REAL)');
            $db->pdo()->exec('INSERT INTO t (x) VALUES (-1.7e308), (1.7e308), (0)');

            // max - min is INF: no histogram (instead of an internal error), the rest still works.
            $r = TableStats::for($db)->columnDetail('t', 'x', ['threshold' => 100000]);
            $this->assertNull($r['histogram']);
            $this->assertNull($r['histogram_kind']);
            $this->assertCount(3, $r['top']);
        } finally {
            @unlink($file);
        }
    }
}
