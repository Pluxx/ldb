<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit;

use Ldb\Sql\SelectSource;
use PHPUnit\Framework\TestCase;

final class SelectSourceTest extends TestCase
{
    /** @return array<array{0:bool,1:string}> */
    public function statements(): array
    {
        return [
            [true, 'SELECT * FROM books'],
            [true, "SELECT id, `title` FROM `books` WHERE title IN (SELECT name FROM (SELECT 1 name) x) ORDER BY id, title;"],
            [true, 'SELECT books.id, books.title FROM shop.books'],
            [true, 'SELECT b.* FROM authors a JOIN books b ON b.author = a.id'],
            [false, 'SELECT id, title AS name FROM books'],
            [false, 'SELECT id, title name FROM books'],
            [false, 'SELECT id, upper(title) FROM books'],
            [false, 'SELECT * FROM other.books'],
            [false, 'SELECT * FROM authors books'],
            [false, 'SELECT * FROM authors AS books'],
            [false, 'SELECT * FROM (SELECT id, title AS name FROM books) books'],
            [false, 'SELECT id, title FROM books UNION SELECT id, name FROM authors'],
            [false, 'WITH books AS (SELECT 1 AS id) SELECT * FROM books'],
        ];
    }

    /** @dataProvider statements */
    public function testOnlyPlainColumnsOfTheTableItself(bool $expected, string $sql): void
    {
        self::assertSame($expected, SelectSource::isUnaliased($sql, 'mysql', 'books', ['shop', null]));
    }

    public function testNameBeforeTheTableIsTheSchema(): void
    {
        foreach (['public.users' => true, 'app.public.users' => true, 'app.users' => false, 'public.app.users' => false] as $table => $expected) {
            self::assertSame($expected, SelectSource::isUnaliased("SELECT * FROM $table", 'pgsql', 'users', ['app', 'public']), $table);
        }
    }
}
