<?php

declare(strict_types=1);

namespace Ldb\Tests\Unit\Db;

use Ldb\Db\NumberRange;
use PHPUnit\Framework\TestCase;

final class NumberRangeTest extends TestCase
{
    /** @return array<int,array{0:bool,1:string,2:?string,3:string}> */
    public function cases(): array
    {
        return [
            [true, 'integer', null, '2147483647'],
            [false, 'integer', null, '2147483648'],
            [true, 'int', null, '-2147483648'],
            [false, 'int', null, '1.5'],
            [false, 'int', null, '5.0'],
            [true, 'smallint', null, '0000032767'],
            [false, 'tinyint', null, '-1'],
            [false, 'bit', null, '5'],
            [true, 'bigint', null, '9223372036854775807'],
            [false, 'bigint', null, '9223372036854775808'],
            [true, 'decimal', '6,2', '9999.990'],
            [false, 'decimal', '6,2', '10000'],
            [false, 'decimal', '6,2', '1.555'],
            [true, 'numeric', '2,2', '0.25'],
            [true, 'numeric', null, '123456789012345678901234567890.5'],
            [false, 'numeric', null, '1e5'],
            [true, 'money', null, '-1.5'],
            [true, 'smallmoney', null, '214748.3647'],
            [false, 'smallmoney', null, '214748.3648'],
            [false, 'smallmoney', null, '1.00001'],
            [true, 'double precision', null, '1e5'],
            [true, 'real', null, '0.0'],
            [false, 'float', null, '1e999'],
            [false, 'real', null, '1e39'],
            [false, 'double precision', null, '1e-999'],
        ];
    }

    /** @dataProvider cases */
    public function testHolds(bool $expected, string $type, ?string $length, string $number): void
    {
        $this->assertSame($expected, NumberRange::holds($type, $length, $number));
    }
}
