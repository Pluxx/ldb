<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit;

use Ldb\Routine\MySqlDefinition;
use PHPUnit\Framework\TestCase;

/** Forms of SHOW CREATE that need a special sql_mode; the usual ones are covered per engine by RoutineEditorMySqlTestCase. */
final class MySqlDefinitionTest extends TestCase
{
    public function testNoBackslashEscapesAndAnsiQuotes(): void
    {
        $ddl = "CREATE DEFINER=\"root\"@\"%\" FUNCTION \"a \"\"q\"() RETURNS varchar(9) CHARSET utf8mb4\n    COMMENT 'C:\\'\nRETURN 'PROCEDURE \\'";
        $this->assertSame(
            ['parameters' => [], 'returns' => 'varchar(9) CHARSET utf8mb4', 'body' => "RETURN 'PROCEDURE \\'"],
            (new MySqlDefinition($ddl, false))->routine(),
        );
    }

    public function testTriggerOrderIsNotPartOfTheBody(): void
    {
        $ddl = "CREATE TRIGGER `t` BEFORE INSERT ON `for each row` FOR EACH ROW FOLLOWS `x` /* why */ SET NEW.a = 1";
        $this->assertSame('/* why */ SET NEW.a = 1', (new MySqlDefinition($ddl))->triggerBody());
    }

    public function testBackslashesInEnumValues(): void
    {
        $ddl = "CREATE FUNCTION `f`(a enum('x\\\\','y\\'z')) RETURNS int\nRETURN 1";
        $this->assertSame("enum('x\\\\','y''z')", (new MySqlDefinition($ddl))->routine()['parameters'][0]['type']);
    }

    public function testOtherFormsAreNotGuessed(): void
    {
        $this->assertNull((new MySqlDefinition('CREATE FUNCTION f() RETURN int AS BEGIN RETURN 1; END'))->routine());
        $this->assertNull((new MySqlDefinition(''))->eventBody());
    }
}
