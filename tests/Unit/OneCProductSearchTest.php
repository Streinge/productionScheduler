<?php

namespace Tests\Unit;

use App\Support\ProductSearch\OneC\MsSqlProductCatalog;
use App\Support\ProductSearch\OneCProduct;
use App\Support\ProductSearch\OneCProductCatalog;
use App\Support\ProductSearch\OneCProductSearch;
use App\Support\ProductSearch\ProductSearchQuery;
use Illuminate\Support\Collection;
use PHPUnit\Framework\TestCase;

class OneCProductSearchTest extends TestCase
{
    public function testPhraseFoundSoWordsAreNotAsked(): void
    {
        $catalog = $this->catalog(byPhrase: [$this->product('Костюм рабочий мужской Дока')]);

        $found = (new OneCProductSearch($catalog))->search(ProductSearchQuery::of('Костюм рабочий мужской Дока'));

        $this->assertCount(1, $found['items']);
        $this->assertFalse($found['byWords']);
        $this->assertSame(['Костюм рабочий мужской Дока'], $catalog->phrases);
        $this->assertSame([], $catalog->wordSets);
    }

    public function testNothingByPhraseSoRemainingWordsAreAsked(): void
    {
        $catalog = $this->catalog(byPhrase: [], byWords: [$this->product('Костюм Дока летний')]);

        $found = (new OneCProductSearch($catalog))->search(ProductSearchQuery::of('Костюм рабочий мужской Дока'));

        $this->assertSame('Костюм Дока летний', $found['items']->first()->name);
        $this->assertTrue($found['byWords']);
        $this->assertSame([['дока']], $catalog->wordSets);
    }

    public function testOnlyCommonWordsSoNoSecondQuery(): void
    {
        $catalog = $this->catalog(byPhrase: []);

        $found = (new OneCProductSearch($catalog))->search(ProductSearchQuery::of('Костюм рабочий зимний'));

        $this->assertCount(0, $found['items']);
        $this->assertFalse($found['byWords']);
        $this->assertSame([], $catalog->wordSets);
    }

    public function testBlankInputAsksNothing(): void
    {
        $catalog = $this->catalog();

        (new OneCProductSearch($catalog))->search(ProductSearchQuery::of('  '));

        $this->assertSame([], $catalog->phrases);
    }

    public function testRowFromOneCIsReadWithItsFormatRules(): void
    {
        $product = MsSqlProductCatalog::product((object) [
            'ref' => hex2bin('a1b2c3d4e5f60718293a4b5c6d7e8f90'),
            'name' => 'Костюм   Дока  ',
            'sku' => 'КОС930    ',
            'sewing_cost' => '540.00'
        ]);

        $this->assertSame('a1b2c3d4e5f60718293a4b5c6d7e8f90', $product->ref);
        $this->assertSame('Костюм Дока', $product->name);
        $this->assertSame('КОС930', $product->sku);
        $this->assertSame(540.0, $product->sewingCost);
    }

    public function testZeroCostAndBlankSkuBecomeNull(): void
    {
        $product = MsSqlProductCatalog::product((object) [
            'ref' => hex2bin('a1b2c3d4e5f60718293a4b5c6d7e8f90'),
            'name' => 'Костюм Дока',
            'sku' => '   ',
            'sewing_cost' => '0.00'
        ]);

        $this->assertNull($product->sku);
        $this->assertNull($product->sewingCost);
    }

    public function testLikeWildcardsAreEscapedForSqlServer(): void
    {
        $this->assertSame('50\\% \\_x\\[1]', MsSqlProductCatalog::escapeLike('50% _x[1]'));
    }

    public function testYoIsSearchedAsYe(): void
    {
        $this->assertSame('черный Елка', MsSqlProductCatalog::withoutYo('чёрный Ёлка'));
    }

    private function product(string $name): OneCProduct
    {
        return new OneCProduct('a1b2', $name, 'КОС930', 540.0);
    }

    /**
     * @param  OneCProduct[]  $byPhrase
     * @param  OneCProduct[]  $byWords
     */
    private function catalog(array $byPhrase = [], array $byWords = []): OneCProductCatalog
    {
        return new class($byPhrase, $byWords) implements OneCProductCatalog
        {
            public array $phrases = [];

            public array $wordSets = [];

            public function __construct(private array $byPhrase, private array $byWords) {}

            public function byPhrase(string $phrase, int $limit): Collection
            {
                $this->phrases[] = $phrase;

                return new Collection($this->byPhrase);
            }

            public function byAllWords(array $words, int $limit): Collection
            {
                $this->wordSets[] = $words;

                return new Collection($this->byWords);
            }

            public function byRef(string $ref): ?OneCProduct
            {
                return null;
            }

            public function byNameAndSku(string $name, string $sku): ?OneCProduct
            {
                return null;
            }
        };
    }
}
