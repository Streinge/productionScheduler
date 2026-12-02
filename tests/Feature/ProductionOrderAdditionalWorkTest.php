<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderAdditionalWork;
use App\Models\WorkshopSection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionOrderAdditionalWorkTest extends TestCase
{
    use RefreshDatabase;

    public function testOrderKeepsSeveralAdditionalWorks(): void
    {
        $order = ProductionOrder::factory()->create();

        $order->additionalWorks()->create([
            'product_id' => Product::factory()->create()->id,
            'quantity' => 200
        ]);
        $order->additionalWorks()->create([
            'product_id' => Product::factory()->create()->id,
            'quantity' => 12
        ]);

        $this->assertSame(2, $order->additionalWorks()->count());
        $this->assertSame(212, $order->additionalWorks()->sum('quantity'));
    }

    public function testWorkKnowsItsProduct(): void
    {
        $order = ProductionOrder::factory()->create();
        $product = Product::factory()->create(['product_characteristic_name' => 'Базовая']);

        $work = $order->additionalWorks()->create(['product_id' => $product->id, 'quantity' => 200]);

        $this->assertSame($product->id, $work->product->id);
        $this->assertSame('Базовая', $work->product->product_characteristic_name);
    }

    public function testSameProductIsNotStoredTwiceInOneOrder(): void
    {
        $order = ProductionOrder::factory()->create();
        $product = Product::factory()->create();

        $order->additionalWorks()->create(['product_id' => $product->id, 'quantity' => 200]);

        $this->expectException(UniqueConstraintViolationException::class);

        $order->additionalWorks()->create(['product_id' => $product->id, 'quantity' => 12]);
    }

    public function testSameProductIsAllowedInDifferentOrders(): void
    {
        $section = WorkshopSection::factory()->create();
        $first = ProductionOrder::factory()->create(['workshop_section_id' => $section->id]);
        $second = ProductionOrder::factory()->create(['workshop_section_id' => $section->id]);
        $product = Product::factory()->create();

        $first->additionalWorks()->create(['product_id' => $product->id, 'quantity' => 200]);
        $second->additionalWorks()->create(['product_id' => $product->id, 'quantity' => 200]);

        $this->assertSame(2, ProductionOrderAdditionalWork::query()->count());
    }

    public function testAdditionalWorksAreRemovedWithTheOrder(): void
    {
        $order = ProductionOrder::factory()->create();
        $order->additionalWorks()->create([
            'product_id' => Product::factory()->create()->id,
            'quantity' => 200
        ]);

        $order->delete();

        $this->assertSame(0, ProductionOrderAdditionalWork::query()->count());
    }

    public function testProductUsedInAdditionalWorkCannotBeDeleted(): void
    {
        $order = ProductionOrder::factory()->create();
        $product = Product::factory()->create();
        $order->additionalWorks()->create(['product_id' => $product->id, 'quantity' => 200]);

        $this->expectException(QueryException::class);

        $product->delete();
    }

    public function testOrderOfWorkCannotBeChangedByMassAssignment(): void
    {
        $section = WorkshopSection::factory()->create();
        $order = ProductionOrder::factory()->create(['workshop_section_id' => $section->id]);
        $another = ProductionOrder::factory()->create(['workshop_section_id' => $section->id]);

        $work = $order->additionalWorks()->create([
            'product_id' => Product::factory()->create()->id,
            'quantity' => 200
        ]);
        $work->fill(['production_order_id' => $another->id]);

        $this->assertSame($order->id, $work->production_order_id);
    }
}
