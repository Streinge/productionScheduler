<?php

namespace Tests\Feature;

use App\Enums\NomenclatureKind;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductSewingCost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->manager = User::factory()->manager()->create();
    }

    public function testFindsByPartOfNameIgnoringCyrillicCase(): void
    {
        $this->product('Костюм рабочий Дока', 'КОС930', 540);
        $this->product('Халат Доктор', 'VIR856', 300);

        $this->search('дока')
            ->assertOk()
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.name', 'Костюм рабочий Дока')
            ->assertJsonPath('items.0.sku', 'КОС930')
            ->assertJsonPath('items.0.sewingCost', 540);
    }

    public function testYoAndYeFindEachOther(): void
    {
        $this->product('Футболка чёрная', 'ФУТ517', 18.7);
        $this->product('Футболка черная', 'ФУТ518', 19);

        $this->search('черн')->assertOk()->assertJsonCount(2, 'items');
        $this->search('чёрн')->assertOk()->assertJsonCount(2, 'items');
    }

    public function testOneRowPerNomenclatureWithFreshestCost(): void
    {
        $nomenclature = Nomenclature::factory()->create(['name' => 'Костюм Дока', 'sku' => 'КОС930']);
        $small = Product::factory()->create(['nomenclature_id' => $nomenclature->id, 'product_characteristic_name' => 'р.44-46/170-176']);
        $large = Product::factory()->create(['nomenclature_id' => $nomenclature->id, 'product_characteristic_name' => 'р.60-62/182-188']);
        ProductSewingCost::factory()->actual()->create(['product_id' => $small->id, 'sewing_cost' => 500, 'effective_at' => '2026-08-01']);
        ProductSewingCost::factory()->actual()->create(['product_id' => $large->id, 'sewing_cost' => 560, 'effective_at' => '2026-09-01']);

        $this->search('дока')
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.nomenclatureId', $nomenclature->id)
            ->assertJsonPath('items.0.productId', $large->id)
            ->assertJsonPath('items.0.sewingCost', 560);
    }

    public function testSizesOfOneSkuMakeOneRowWithLowestCostAndNameWithoutSize(): void
    {
        $this->product('Китель "Кадет" р.28/122', 'КУР319', 630);
        $cheapest = $this->product('Китель "Кадет" р.30/128', 'КУР319', 600);
        $this->product('Китель "Кадет" р.52/170', 'КУР319', 726);
        $this->product('Китель "Кадет" р.54/176', 'КУР319', null);

        $this->search('кадет')
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.productId', $cheapest->id)
            ->assertJsonPath('items.0.name', 'Китель "Кадет"')
            ->assertJsonPath('items.0.sku', 'КУР319')
            ->assertJsonPath('items.0.sewingCost', 600);
    }

    public function testSkuWithoutAnyCostGivesNull(): void
    {
        $first = $this->product('Китель "Кадет" р.28/122', 'КУР319', null);
        $this->product('Китель "Кадет" р.30/128', 'КУР319', null);

        $this->search('кадет')
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.productId', $first->id)
            ->assertJsonPath('items.0.sewingCost', null);
    }

    public function testFindsBySkuInAnyCase(): void
    {
        $this->product('Китель "Кадет" р.28/122', 'КУР319', 630);
        $this->product('Шапка флисовая', 'М773н', 23);

        $this->search('кур319')->assertJsonCount(1, 'items')->assertJsonPath('items.0.sku', 'КУР319');
        $this->search('М773н')->assertJsonCount(1, 'items')->assertJsonPath('items.0.sku', 'М773н');
    }

    public function testOldNonActualCostIsIgnored(): void
    {
        $product = $this->product('Костюм Дока', 'КОС930', 540);
        ProductSewingCost::factory()->create(['product_id' => $product->id, 'sewing_cost' => 900, 'effective_at' => '2026-12-01']);

        $this->search('дока')->assertJsonPath('items.0.sewingCost', 540);
    }

    public function testNomenclatureWithoutCostIsShownWithNull(): void
    {
        $product = $this->product('Костюм Дока', 'КОС930', null);

        $this->search('дока')
            ->assertJsonCount(1, 'items')
            ->assertJsonPath('items.0.productId', $product->id)
            ->assertJsonPath('items.0.sewingCost', null);
    }

    public function testServicesAndMaterialsAreNotOffered(): void
    {
        $this->product('Нанесение логотипа Дока', 'УСЛ-0001', 50, NomenclatureKind::Service);
        $this->product('Ткань Дока', 'ТКН001', null, NomenclatureKind::Material);

        $this->search('дока')->assertJsonCount(0, 'items');
    }

    public function testLikeWildcardsInInputAreLiteral(): void
    {
        $this->product('Костюм Дока', 'КОС930', 540);

        $this->search('%%')->assertJsonCount(0, 'items');
        $this->search('д_ка')->assertJsonCount(0, 'items');
    }

    public function testShortInputGivesNothing(): void
    {
        $this->product('Костюм Дока', 'КОС930', 540);

        $this->search('д')->assertOk()->assertJsonCount(0, 'items');
    }

    public function testResultIsLimited(): void
    {
        foreach (range(1, 25) as $index) {
            $this->product("Костюм Дока {$index}", "КОС{$index}", 540);
        }

        $this->search('дока')->assertJsonCount(20, 'items');
    }

    public function testUserWithoutRoleIsRefused(): void
    {
        $this->actingAs(User::factory()->create())
            ->getJson('/products/search?q=дока')
            ->assertForbidden();
    }

    private function search(string $q)
    {
        return $this->actingAs($this->manager)->getJson('/products/search?q=' . urlencode($q));
    }

    private function product(string $name, string $sku, ?float $cost, NomenclatureKind $kind = NomenclatureKind::Product): Product
    {
        $nomenclature = Nomenclature::factory()->create(['name' => $name, 'sku' => $sku, 'kind' => $kind]);
        $product = Product::factory()->create(['nomenclature_id' => $nomenclature->id]);

        if ($cost !== null) {
            ProductSewingCost::factory()->actual()->create(['product_id' => $product->id, 'sewing_cost' => $cost]);
        }

        return $product;
    }
}
