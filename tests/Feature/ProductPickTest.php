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
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class ProductPickTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private object $catalog;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->manager()->create();

        $this->catalog = new class implements OneCProductCatalog
        {
            public ?OneCProduct $product = null;

            public bool $down = false;

            public array $asked = [];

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
                return null;
            }

            public function byNameAndSku(string $name, string $sku): ?OneCProduct
            {
                $this->asked[] = [$name, $sku];

                if ($this->down) {
                    throw new QueryException('onec', 'select 1', [], new \Exception('connection refused'));
                }

                return $this->product;
            }
        };

        $this->app->instance(OneCProductCatalog::class, $this->catalog);
    }

    public function testOurCostIsUsedWhenOneCHasNone(): void
    {
        $product = $this->product(540);

        $this->pick($product)
            ->assertOk()
            ->assertJsonPath('item.productId', $product->id)
            ->assertJsonPath('item.sewingCost', 540);

        $this->assertSame([['Костюм Дока', 'КОС930']], $this->catalog->asked);
    }

    public function testPickedNameIsShownWithoutSizeButReconciledInFull(): void
    {
        $product = $this->product(540);
        $product->nomenclature->update(['name' => 'Костюм Дока р.44-46/170-176']);

        $this->pick($product)->assertOk()->assertJsonPath('item.name', 'Костюм Дока');

        $this->assertSame([['Костюм Дока р.44-46/170-176', 'КОС930']], $this->catalog->asked);
    }

    public function testOneCCostWinsOverOurs(): void
    {
        $product = $this->product(610, SewingCostSource::Manager);
        $this->catalog->product = new OneCProduct('a1', 'Костюм Дока', 'КОС930', 540.0);

        $this->pick($product)->assertJsonPath('item.sewingCost', 540);

        $this->assertSame(SewingCostSource::OneC, $product->fresh()->actualSewingCost->source);
    }

    public function testNoCostAnywhereAsksManager(): void
    {
        $product = $this->product(null);

        $this->pick($product)
            ->assertStatus(422)
            ->assertJsonPath('needsCost', true)
            ->assertJsonPath('message', 'Нужна цена пошива: в 1С её нет — укажите цену за единицу.');

        $this->pick($product, 610)->assertOk()->assertJsonPath('item.sewingCost', 610);

        $cost = $product->fresh()->actualSewingCost;
        $this->assertSame(SewingCostSource::Manager, $cost->source);
        $this->assertSame($this->manager->id, $cost->entered_by_id);
    }

    public function testOneCUnavailableFallsBackToOurCost(): void
    {
        Log::spy();
        $product = $this->product(540);
        $this->catalog->down = true;

        $this->pick($product)->assertOk()->assertJsonPath('item.sewingCost', 540);

        Log::shouldHaveReceived('warning')->once();
    }

    public function testServiceIsRefused(): void
    {
        $product = $this->product(50, SewingCostSource::OneC, NomenclatureKind::Service);

        $this->pick($product)
            ->assertStatus(422)
            ->assertJsonPath('needsCost', false);
    }

    public function testUserWithoutRoleIsRefused(): void
    {
        $product = $this->product(540);

        $this->actingAs(User::factory()->create())
            ->postJson("/products/{$product->id}/pick")
            ->assertForbidden();
    }

    private function product(
        ?float $cost,
        SewingCostSource $source = SewingCostSource::OneC,
        NomenclatureKind $kind = NomenclatureKind::Product
    ): Product {
        $nomenclature = Nomenclature::factory()->create(['name' => 'Костюм Дока', 'sku' => 'КОС930', 'kind' => $kind]);
        $product = Product::factory()->create(['nomenclature_id' => $nomenclature->id]);

        if ($cost !== null) {
            ProductSewingCost::factory()->actual()->create([
                'product_id' => $product->id,
                'sewing_cost' => $cost,
                'source' => $source
            ]);
        }

        return $product;
    }

    private function pick(Product $product, ?float $cost = null)
    {
        return $this->actingAs($this->manager)
            ->postJson("/products/{$product->id}/pick", $cost === null ? [] : ['sewingCost' => $cost]);
    }
}
