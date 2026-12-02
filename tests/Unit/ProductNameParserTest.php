<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use App\Support\ParsedProductName;
use App\Support\ProductNameParser;
use App\Support\Exceptions\ProductNameException;

class ProductNameParserTest extends TestCase
{
    #[DataProvider('provideNames')]
    public function testParse(string $incoming, string $nomenclature, string $characteristic): void
    {
        $productName = (new ProductNameParser())->parse($incoming);
        $this->assertSame($nomenclature, $productName->nomenclature);
        $this->assertSame($characteristic, $productName->characteristic);

    }

    public static function provideNames(): array
    {
        return [
            "полный, но с пробелами и лишними запятыми" => [
                ' Костюм,  рабочий,  "Монтажник", р.48-50/170-176,  василек/синий ', 'Костюм, рабочий, "Монтажник", р.48-50/170-176', 'василек/синий'
            ],
            "номенклатура без всего" => ['Тестовая строка', 'Тестовая строка', ProductNameParser::DEFAULT_CHARACTERISTIC],
            "номенклатура c запятой и пробелом" => ['Тестовая строка, ', 'Тестовая строка', ProductNameParser::DEFAULT_CHARACTERISTIC],
        ];
    }

    #[DataProvider('provideNamesWithSize')]
    public function testNameWithoutSize(string $nomenclature, string $expected): void
    {
        $this->assertSame(
            $expected,
            (new ProductNameParser())->getNameProductWithoutSize($nomenclature)
        );
    }

    public static function provideNamesWithSize(): array
    {
        return [
            "размер после запятой" => [
                'Халат мужской Доктор, р.60-62/182-188', 'Халат мужской Доктор'
            ],
            "размер без запятой" => [
                'Китель парадный "Кадет" с отложным воротником р.44/164',
                'Китель парадный "Кадет" с отложным воротником'
            ],
            "размера нет вовсе" => ['Шапка флисовая', 'Шапка флисовая'],
            "размер с пробелом после точки" => [
                'Костюм медицинский Ольга, р. 48-50/170-176', 'Костюм медицинский Ольга'
            ],
            "«бр.» — брюки, а не размер" => ['Костюм "Алиса" с бр.', 'Костюм "Алиса" с бр.'],
            "«бр.» внутри, размер дальше" => [
                'Костюм повара "Шеф" женский (к-ка+бр.) рукав 3/4 р.48-50/170-176',
                'Костюм повара "Шеф" женский (к-ка+бр.) рукав 3/4'
            ],
            "«кор.» — короткий рукав" => ['Футболка мужская кор.рукав Сетка', 'Футболка мужская кор.рукав Сетка'],
            "буквенный размер" => ['Жилет черный "КБ тепло комфортно" р. М', 'Жилет черный "КБ тепло комфортно"'],
            "«р.» в самом начале" => ['р.52 Халат', ''],
            "размер без «р.» в конце" => ['Брюки спортивные 46/170-176', 'Брюки спортивные'],
            "детский размер без «р.»" => ['Куртка "Карина+" 36/140', 'Куртка "Карина+"'],
            "дробь внутри названия — не размер" => [
                'Легинсы женские Polar ОЗ/25-26 для бега', 'Легинсы женские Polar ОЗ/25-26 для бега'
            ],
        ];
    }

    public function testIsParserReturnObject(): void
    {
        $incoming = "Тестовая строка";
        $this->assertInstanceOf(ParsedProductName::class, (new ProductNameParser())->parse($incoming));
    }


    public function testException(): void
    {
        $this->expectException(ProductNameException::class);
        $productName = (new ProductNameParser())->parse("");
    }

}
