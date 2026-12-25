<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

/** MySQL privilege manager; env LDB_TEST_MYSQL_DSN / LDB_TEST_MYSQL_USER / LDB_TEST_MYSQL_PASS. */
final class PrivilegesMySqlTest extends PrivilegesMySqlTestCase
{
    protected static function envPrefix(): string
    {
        return 'LDB_TEST_MYSQL';
    }

    /** Dynamic privileges have a grant option of their own, which the server keeps in memory after REVOKE GRANT OPTION. */
    public function testGrantOptionOfDynamicPrivileges(): void
    {
        $acct = self::q(self::$user) . '@`%`';
        self::$d->pdo()->exec("GRANT BACKUP_ADMIN ON *.* TO $acct WITH GRANT OPTION");
        self::$d->pdo()->exec("GRANT SELECT ON *.* TO $acct");
        // MySQL 8.0.11 gives the grant option for all privileges here: then the copy may have it as well
        if (self::$d->fetchValue('SELECT Grant_priv FROM mysql.user WHERE User = ?', [self::$user]) === 'N') {
            // copied as is, WITH GRANT OPTION would also cover SELECT
            $plan = $this->manager()->plan($this->newUser(), '%', ['clone_from' => ['user' => self::$user, 'host' => '%']]);
            $this->assertStringNotContainsString('GRANT OPTION', implode(array_column($plan['statements'], 'sql')));
            $this->assertSame(['GRANT BACKUP_ADMIN ON *.* … WITH GRANT OPTION'], $plan['warnings'][0]['items']);
        }

        $this->applyOk(['global' => ['remove' => ['GRANT OPTION']]]);
        $this->assertStringNotContainsString('GRANT OPTION', $this->grantsText());
        $this->assertStringContainsString('BACKUP_ADMIN', $this->grantsText());
    }
}
