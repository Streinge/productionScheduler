<?php

namespace Tests\Unit;

use App\Support\ProductSearch\ProductSearchQuery;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ProductSearchQueryTest extends TestCase
{
    #[DataProvider('queries')]
    public function testCommonWordsColorsAndSizesAreDropped(string $input, array $expected): void
    {
        $this->assertSame($expected, ProductSearchQuery::of($input)->words);
    }

    /**
     * @return array<string, array{0: string, 1: string[]}>
     */
    public static function queries(): array
    {
        return [
            'пример пользователя' => ['Костюм рабочий мужской Дока', ['дока']],
            'регистр не важен' => ['КОСТЮМ Рабочий СОП Дока', ['дока']],
            'цвет из списка' => ['Халат темно-синий Аякс', ['аякс']],
            'цвет с сокращением' => ['Фартук т.-серый Повар', ['повар']],
            'ё и е — оба в списке' => ['Куртка чёрный', ['куртк']],
            'размер с приставкой' => ['Куртка р.52', ['куртк']],
            'размер диапазоном' => ['Куртка 48-50/170-176', ['куртк']],
            'рост отдельно' => ['Куртка 170-176', ['куртк']],
            'буквенный размер' => ['Футболка XL', ['футболк']],
            'буквенный с приставкой' => ['Футболка р.XXL', ['футболк']],
            'буквенный с уточнением' => ['Футболка р.L(48-50/170-176)', ['футболк']],
            'артикул не размер и не режется' => ['Китель М1126б', ['кител', 'м1126б']],
            'запятые как пробелы' => ['Куртка, утепленный, серый', ['куртк']],
            'повтор слова один раз' => ['Дока дока', ['дока']],
            'все слова из списка' => ['Костюм рабочий зимний', []],
            'не из списка остаётся' => ['Костюм детский', ['детск']],
            'другая форма слова из списка' => ['Костюма рабочего Дока', ['дока']],
            'род не важен' => ['Куртка летняя', ['куртк']],
            'форма цвета' => ['Халат синего цвета Аякс', ['цвет', 'аякс']],
            'короткое слово не режется' => ['Брюки ЛД', ['брюк', 'лд']]
        ];
    }

    public function testPhraseKeepsInputWithCollapsedSpaces(): void
    {
        $query = ProductSearchQuery::of('  Костюм   рабочий  Дока ');

        $this->assertSame('Костюм рабочий Дока', $query->phrase);
        $this->assertFalse($query->isEmpty());
    }

    public function testBlankInputIsEmpty(): void
    {
        $query = ProductSearchQuery::of('   ');

        $this->assertTrue($query->isEmpty());
        $this->assertSame([], $query->words);
    }
}
