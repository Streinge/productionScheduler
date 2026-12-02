<?php

namespace Tests\Unit;

use App\Support\SewingCosts\SkuMatch;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SkuMatchTest extends TestCase
{
    #[DataProvider('provideCells')]
    public function testSkuIsFoundAsWholeWord(string $sku, ?string $cell, bool $expected): void
    {
        $this->assertSame($expected, SkuMatch::matches($sku, $cell));
    }

    public static function provideCells(): array
    {
        return [
            'тот же артикул' => ['КУР319', 'КУР319', true],
            'регистр не важен' => ['РУБ051', 'руб051', true],
            'латинская M — это русская М' => ['М1144', 'M1144', true],
            'и наоборот' => ['M1144', 'М1144', true],
            'первый из двух через дробь' => ['БР086', 'БР086/МОД951', true],
            'второй из двух через дробь' => ['МОД951', 'БР086/МОД951', true],
            'внутри скобок' => ['БР008', 'КОС866 (КУР274/ БР008)', true],
            'через пробел' => ['ТОЛ002', 'М1155 ТОЛ001 ТОЛ002', true],
            'пробел между буквами и цифрами в ячейке' => ['МОД951', 'МОД 951', true],
            'пробел в артикуле заказа' => ['МОД 951', 'МОД951', true],
            'артикул с дробью целиком' => ['БР034/1', 'БР034/1', true],
            'номер через дробь — другой артикул' => ['КУР261', 'КУР261/1 - М1116', false],
            'начало длинного артикула не считается' => ['М973Х', 'М973Х1', false],
            'хвост длинного артикула не считается' => ['ОС850', 'КОС850', false],
            'подчёркивание — часть артикула' => ['БРТР051', 'БРТР051_1/', false],
            'пустая ячейка' => ['КУР319', null, false],
            'пустой артикул' => ['  ', 'КУР319', false],
        ];
    }
}
