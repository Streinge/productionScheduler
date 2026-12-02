<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderManualReview;
use App\Models\WorkshopSection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductionOrderManualReviewTest extends TestCase
{
    use RefreshDatabase;

    public function testOrderKeepsSeveralReasonsAtOnce(): void
    {
        $order = ProductionOrder::factory()->create();

        $order->manualReviews()->create(['reason' => ManualReviewReason::MissingPrice]);
        $order->manualReviews()->create([
            'reason' => ManualReviewReason::FractionalQuantity,
            'details' => 'Шапка флисовая — 3.5 шт'
        ]);

        $reasons = $order->manualReviews()->pluck('reason')->all();

        $this->assertCount(2, $reasons);
        $this->assertContainsEquals(ManualReviewReason::MissingPrice, $reasons);
        $this->assertContainsEquals(ManualReviewReason::FractionalQuantity, $reasons);
    }

    public function testReasonIsReadAsEnum(): void
    {
        $order = ProductionOrder::factory()->create();
        $order->manualReviews()->create(['reason' => ManualReviewReason::ServiceWithoutSku]);

        $review = $order->manualReviews()->first();

        $this->assertSame(ManualReviewReason::ServiceWithoutSku, $review->reason);
        $this->assertSame('Услуга без артикула и цены: задайте стоимость пошива', $review->reason->label());
    }

    public function testSameReasonIsNotStoredTwiceForOneOrder(): void
    {
        $order = ProductionOrder::factory()->create();
        $order->manualReviews()->create(['reason' => ManualReviewReason::MissingSku]);

        $this->expectException(QueryException::class);

        $order->manualReviews()->create(['reason' => ManualReviewReason::MissingSku]);
    }

    public function testSameReasonIsAllowedForDifferentOrders(): void
    {
        $section = WorkshopSection::factory()->create();
        $first = ProductionOrder::factory()->create(['workshop_section_id' => $section->id]);
        $second = ProductionOrder::factory()->create(['workshop_section_id' => $section->id]);

        $first->manualReviews()->create(['reason' => ManualReviewReason::MissingSku]);
        $second->manualReviews()->create(['reason' => ManualReviewReason::MissingSku]);

        $this->assertSame(2, ProductionOrderManualReview::query()->count());
    }

    public function testReasonsAreRemovedWithTheOrder(): void
    {
        $order = ProductionOrder::factory()->create();
        $order->manualReviews()->create(['reason' => ManualReviewReason::EmptyTableParts]);

        $order->delete();

        $this->assertSame(0, ProductionOrderManualReview::query()->count());
    }

    public function testOrderOfReasonCannotBeChangedByMassAssignment(): void
    {
        $section = WorkshopSection::factory()->create();
        $order = ProductionOrder::factory()->create(['workshop_section_id' => $section->id]);
        $another = ProductionOrder::factory()->create(['workshop_section_id' => $section->id]);

        $review = $order->manualReviews()->create(['reason' => ManualReviewReason::MissingPrice]);
        $review->fill(['production_order_id' => $another->id]);

        $this->assertSame($order->id, $review->production_order_id);
    }
}
