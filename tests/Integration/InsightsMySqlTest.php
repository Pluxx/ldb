<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

/** Database insights on MySql; env LDB_TEST_MYSQL_DSN / _USER / _PASS (see InsightsMySqlTestCase). */
final class InsightsMySqlTest extends InsightsMySqlTestCase
{
    protected static function envPrefix(): string
    {
        return 'LDB_TEST_MYSQL';
    }
}
