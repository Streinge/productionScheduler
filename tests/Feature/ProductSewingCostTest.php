<?php

namespace Tests\Feature;

use App\Enums\SewingCostSource;
use App\Models\Product;
use App\Models\ProductSewingCost;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductSewingCostTest extends TestCase
{
    use RefreshDatabase;

    public function testActualCostIsFoundByProduct(): void
    {
        $product = Product::factory()->create();
        ProductSewingCost::factory()->create(['product_id' => $product->id, 'sewing_cost' => 600]);
        ProductSewingCost::factory()->actual()->create(['product_id' => $product->id, 'sewing_cost' => 630]);

        $this->assertSame(630.0, ProductSewingCost::getActualCostByProductId($product->id));
    }

    public function testProductWithoutActualCostReturnsNull(): void
    {
        $product = Product::factory()->create();
        ProductSewingCost::factory()->create(['product_id' => $product->id, 'sewing_cost' => 600]);

        $this->assertNull(ProductSewingCost::getActualCostByProductId($product->id));
    }

    public function testProductCannotHaveTwoActualCosts(): void
    {
        $product = Product::factory()->create();
        ProductSewingCost::factory()->actual()->create(['product_id' => $product->id]);

        $this->expectException(UniqueConstraintViolationException::class);

        ProductSewingCost::factory()->actual()->create(['product_id' => $product->id]);
    }

    public function testProductKeepsAnyNumberOfOutdatedCosts(): void
    {
        $product = Product::factory()->create();
        ProductSewingCost::factory()->count(3)->create(['product_id' => $product->id]);

        $this->assertSame(3, $product->sewingCosts()->count());
    }

    public function testActualCostRelationReturnsTheActualRow(): void
    {
        $product = Product::factory()->create();
        ProductSewingCost::factory()->create(['product_id' => $product->id, 'sewing_cost' => 600]);
        $actual = ProductSewingCost::factory()->actual()->create([
            'product_id' => $product->id,
            'sewing_cost' => 630
        ]);

        $this->assertSame($actual->id, $product->actualSewingCost()->first()->id);
    }

    public function testSourceAndDateAreReadBack(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create();

        $cost = ProductSewingCost::factory()->create([
            'product_id' => $product->id,
            'source' => SewingCostSource::HeadProduction,
            'entered_by_id' => $user->id,
            'effective_at' => '2026-09-21'
        ]);

        $stored = $cost->fresh();

        $this->assertSame(SewingCostSource::HeadProduction, $stored->source);
        $this->assertSame('Ввёл начальник производства', $stored->source->label());
        $this->assertSame('2026-09-21', $stored->effective_at->format('Y-m-d'));
        $this->assertSame($user->id, $stored->enteredBy->id);
    }

    public function testFlagAndAuthorAreNotMassAssignable(): void
    {
        $user = User::factory()->create();
        $product = Product::factory()->create();
        $cost = ProductSewingCost::factory()->create(['product_id' => $product->id]);

        $cost->fill(['is_actual' => true, 'entered_by_id' => $user->id]);

        $this->assertFalse($cost->is_actual);
        $this->assertNull($cost->entered_by_id);
    }

    public function testProductWithStoredCostCannotBeDeleted(): void
    {
        $product = Product::factory()->create();
        ProductSewingCost::factory()->actual()->create(['product_id' => $product->id]);

        $this->expectException(QueryException::class);

        $product->delete();
    }
}
