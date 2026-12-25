<?php

declare(strict_types=1);

namespace Ldb\Tests\Integration;

use Ldb\Http\ApiException;

/** MariaDB privilege manager; env LDB_TEST_MARIADB_DSN / LDB_TEST_MARIADB_USER / LDB_TEST_MARIADB_PASS. */
final class PrivilegesMariaDbTest extends PrivilegesMySqlTestCase
{
    protected static function envPrefix(): string
    {
        return 'LDB_TEST_MARIADB';
    }

    /** SHOW GRANTS of a role lists what it inherits, and a user may have the same name. */
    public function testRoleShowsOnlyItsOwnPrivileges(): void
    {
        $inner = $this->newRole('ldb_in_');
        $outer = $this->newRole('ldb_out_');
        self::$accounts[] = [$outer, '%'];
        self::$d->saveUser($outer, '%', 'pw', [], true);
        foreach ([[$inner, 'SELECT'], [$outer, 'INSERT']] as [$role, $priv]) {
            self::$d->pdo()->exec("GRANT $priv ON " . self::q(self::$db) . '.* TO ' . self::q($role));
        }
        self::$d->pdo()->exec('GRANT DELETE ON ' . self::q(self::$db) . '.* TO ' . self::q($outer) . '@`%`');
        self::$d->pdo()->exec('GRANT ' . self::q($inner) . ' TO ' . self::q($outer));
        $state = $this->manager()->read($outer, null);
        $this->assertTrue($state['account']['is_role']);
        $this->assertSame([['db' => self::$db, 'pattern' => true, 'privileges' => ['INSERT']]], $state['databases']);
        $this->assertSame(['DELETE'], $this->manager()->read($outer, '%')['databases'][0]['privileges']);
    }

    /** RENAME USER would hit a user of the same name. */
    public function testRoleCannotBeRenamed(): void
    {
        $role = $this->newRole('ldb_ren_');
        $this->assertFalse($this->manager()->read($role, null)['features']['rename']);
        $this->expectException(ApiException::class);
        $this->expectExceptionMessage('cannot rename roles');
        $this->manager()->plan($role, null, ['rename' => ['user' => $role . 'x']]);
    }

    /** MariaDB 11.3+: ALL includes SHOW CREATE ROUTINE, so revoking everything has to take it away. */
    public function testRevokeAllLeavesNothing(): void
    {
        self::$d->pdo()->exec('GRANT ALL ON ' . self::q(self::$db) . '.* TO ' . self::q(self::$user) . '@`%`');
        $held = $this->manager()->read(self::$user, '%')['databases'][0];
        $this->applyOk(['databases' => [['db' => $held['db'], 'pattern' => $held['pattern'], 'remove' => $held['privileges']]]]);
        $this->assertStringNotContainsString(self::$db, str_replace('\\', '', $this->grantsText()));
    }
}
