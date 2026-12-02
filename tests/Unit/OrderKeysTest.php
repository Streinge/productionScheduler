<?php

namespace Tests\Unit;

use App\Support\Import\OrderKeys;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class OrderKeysTest extends TestCase
{
    public function testKeysAreParsedIntoNumberAndYear(): void
    {
        $keys = OrderKeys::parse(['И0000000348/2026', 'А0000000353/2023']);

        $this->assertSame([['И0000000348', 2026], ['А0000000353', 2023]], $keys);
    }

    public function testSpacesAroundNumberAreTrimmed(): void
    {
        $keys = OrderKeys::parse([' И0000000348 /2026']);

        $this->assertSame([['И0000000348', 2026]], $keys);
    }

    public function testEmptyListGivesEmptyResult(): void
    {
        $this->assertSame([], OrderKeys::parse([]));
    }

    public function testKeyWithoutYearIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        OrderKeys::parse(['И0000000348']);
    }

    public function testNonNumericYearIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        OrderKeys::parse(['И0000000348/две тысячи']);
    }

    public function testEmptyNumberIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        OrderKeys::parse(['/2026']);
    }
}
