<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Privileges;

use Ldb\Privileges\MySqlGrantCollector;
use Ldb\Privileges\MySqlPrivilegePlanner;
use PHPUnit\Framework\TestCase;

final class MySqlGrantCollectorTest extends TestCase
{
    /** @return array<string,string[]> shown database => privileges */
    private function databases(string ...$grants): array
    {
        $collector = new MySqlGrantCollector(new MySqlPrivilegePlanner(false, '8.0.36'));
        foreach ($grants as $grant) {
            $collector->add($grant);
        }
        return array_column($collector->levels()['databases'], 'privileges', 'db');
    }

    public function testSeveralGrantsOnOneDatabaseAddUp(): void
    {
        $databases = $this->databases(
            'GRANT SELECT ON `app`.* TO `u`@`%`',
            'GRANT INSERT ON `app`.* TO `u`@`%` WITH GRANT OPTION',
        );
        $this->assertSame(['app'], array_keys($databases));
        $this->assertContains('SELECT', $databases['app']);
        $this->assertContains('INSERT', $databases['app']);
    }

    /** "l" and "p" are the internal prefixes of literal names and patterns. */
    public function testDatabasesWithSimilarNamesAreKeptApart(): void
    {
        $databases = $this->databases('GRANT SELECT ON `app`.* TO `u`@`%`', 'GRANT INSERT ON `lapp`.* TO `u`@`%`');
        $this->assertSame(['SELECT'], $databases['app']);
        $this->assertSame(['INSERT'], $databases['lapp']);
    }
}
