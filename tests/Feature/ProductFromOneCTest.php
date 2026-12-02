<?php

namespace Tests\Feature;

use App\Enums\NomenclatureKind;
use App\Enums\SewingCostSource;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductSewingCost;
use App\Models\User;
use App\Support\ProductSearch\OneCProduct;
use App\Support\ProductSearch\OneCProductCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\TestCase;

class ProductFromOneCTest extends TestCase
{
    use RefreshDatabase;

    private const REF = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private User $manager;

    private object $catalog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->manager()->create();

        $this->catalog = new class implements OneCProductCatalog
        {
            public ?OneCProduct $product = null;

            public function byPhrase(string $phrase, int $limit): Collection
            {
                return new Collection();
            }

            public function byAllWords(array $words, int $limit): Collection
            {
                return new Collection();
            }

            public function byRef(string $ref): ?OneCProduct
            {
                return $this->product?->ref === $ref ? $this->product : null;
            }

            public function byNameAndSku(string $name, string $sku): ?OneCProduct
            {
                return null;
            }
        };

        $this->app->instance(OneCProductCatalog::class, $this->catalog);
    }

    public function testProductWithOneCCostIsStoredAsBaseCharacteristic(): void
    {
        $this->inOneC('Костюм Дока', 'КОС930', 540.0);

        $this->choose()
            ->assertOk()
            ->assertJsonPath('item.name', 'Костюм Дока')
            ->assertJsonPath('item.sku', 'КОС930')
            ->assertJsonPath('item.sewingCost', 540);

        $product = Product::sole();
        $this->assertSame('Базовая', $product->product_characteristic_name);
        $this->assertSame(NomenclatureKind::Product, $product->nomenclature->kind);

        $cost = $product->actualSewingCost;
        $this->assertSame(540.0, $cost->sewing_cost);
        $this->assertSame(SewingCostSource::OneC, $cost->source);
        $this->assertNull($cost->entered_by_id);
    }

    public function testNoCostInOneCSoManagerCostIsStoredWithWhoEnteredIt(): void
    {
        $this->inOneC('Костюм Дока', 'КОС930', null);

        $this->choose(['sewingCost' => 610])
            ->assertOk()
            ->assertJsonPath('item.sewingCost', 610);

        $cost = Product::sole()->actualSewingCost;
        $this->assertSame(SewingCostSource::Manager, $cost->source);
        $this->assertSame($this->manager->id, $cost->entered_by_id);
    }

    public function testManagerCostIsIgnoredWhenOneCHasIt(): void
    {
        $this->inOneC('Костюм Дока', 'КОС930', 540.0);

        $this->choose(['sewingCost' => 999])->assertJsonPath('item.sewingCost', 540);

        $this->assertSame(SewingCostSource::OneC, Product::sole()->actualSewingCost->source);
    }

    public function testNoCostAnywhereIsRefusedAndNothingIsStored(): void
    {
        $this->inOneC('Костюм Дока', 'КОС930', null);

        $this->choose()
            ->assertStatus(422)
            ->assertJsonPath('message', 'Нужна цена пошива: в 1С её нет — укажите цену за единицу.')
            ->assertJsonPath('needsCost', true);

        $this->assertSame(0, Nomenclature::count());
        $this->assertSame(0, Product::count());
    }

    public function testNoCostInOneCButOursAlreadyStoredIsEnough(): void
    {
        $this->inOneC('Костюм Дока', 'КОС930', null);
        $this->choose(['sewingCost' => 610]);

        $this->choose()->assertOk()->assertJsonPath('item.sewingCost', 610);
    }

    public function testStoredCostIsNotAskedAgainSoSecondManagerCostIsIgnored(): void
    {
        $this->inOneC('Костюм Дока', 'КОС930', null);
        $this->choose(['sewingCost' => 610]);

        $this->choose(['sewingCost' => 700])->assertJsonPath('item.sewingCost', 610);

        $this->assertSame(1, ProductSewingCost::count());
    }

    public function testOneCCostAppearedSoItReplacesManagerCost(): void
    {
        $this->inOneC('Костюм Дока', 'КОС930', null);
        $this->choose(['sewingCost' => 610]);

        $this->inOneC('Костюм Дока', 'КОС930', 540.0);
        $this->choose()->assertJsonPath('item.sewingCost', 540);

        $this->assertSame(SewingCostSource::OneC, Product::sole()->actualSewingCost->source);
    }

    public function testRepeatedChoiceDoesNotDuplicateAndFollowsOneCCostChange(): void
    {
        $this->inOneC('Костюм Дока', 'КОС930', 540.0);
        $this->choose();

        $this->inOneC('Костюм Дока', 'КОС930', 560.0);
        $this->choose()->assertJsonPath('item.sewingCost', 560);

        $this->assertSame(1, Product::count());
        $this->assertSame(2, ProductSewingCost::count());
        $this->assertSame(1, ProductSewingCost::where('is_actual', true)->count());
    }

    public function testChosenProductIsFoundByOurSearchAfterwards(): void
    {
        $this->inOneC('Костюм Дока', 'КОС930', 540.0);
        $this->choose();

        $this->actingAs($this->manager)
            ->getJson('/products/search?q=' . urlencode('дока'))
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.sewingCost', 540);
    }

    public function testUnknownRefIsRefused(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/products/from-1c', ['ref' => self::REF])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Изделие не найдено в 1С.');
    }

    public function testProductWithoutSkuIsRefused(): void
    {
        $this->inOneC('Костюм Дока', null, 540.0);

        $this->choose()
            ->assertStatus(422)
            ->assertJsonPath('message', 'У изделия в 1С нет артикула — заведите артикул в 1С.')
            ->assertJsonPath('needsCost', false);
    }

    public function testManagerCostMustBePositive(): void
    {
        $this->inOneC('Костюм Дока', 'КОС930', null);

        $this->choose(['sewingCost' => 0])->assertStatus(422)->assertJsonValidationErrors('sewingCost');
    }

    public function testUserWithoutRoleIsRefused(): void
    {
        $this->actingAs(User::factory()->create())
            ->postJson('/products/from-1c', ['ref' => self::REF])
            ->assertForbidden();
    }

    private function inOneC(string $name, ?string $sku, ?float $cost): void
    {
        $this->catalog->product = new OneCProduct(self::REF, $name, $sku, $cost);
    }

    private function choose(array $extra = [])
    {
        return $this->actingAs($this->manager)
            ->postJson('/products/from-1c', ['ref' => self::REF] + $extra);
    }
}
