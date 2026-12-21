<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

/** Database insights on MariaDb; env LDB_TEST_MARIADB_DSN / _USER / _PASS (see InsightsMySqlTestCase). */
final class InsightsMariaDbTest extends InsightsMySqlTestCase
{
    protected static function envPrefix(): string
    {
        return 'LDB_TEST_MARIADB';
    }
}
