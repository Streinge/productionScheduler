<?php

namespace Tests\Feature;

use App\Models\ProductionOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InternalOrdersArchiveTest extends TestCase
{
    use RefreshDatabase;

    public function testInternalOrdersLeaveWorkWithSewingOrder(): void
    {
        [$sewing, $embroidery, $logo] = $this->orders();
        $admin = User::factory()->planner()->create();

        $sewing->archive($admin);

        $this->assertTrue($embroidery->fresh()->isArchived());
        $this->assertTrue($logo->fresh()->isArchived());
        $this->assertSame($admin->id, $embroidery->fresh()->archived_by_id);
    }

    public function testInternalOrdersReturnWithSewingOrder(): void
    {
        [$sewing, $embroidery, $logo] = $this->orders();
        $sewing->archive(User::factory()->planner()->create());

        $sewing->fresh()->returnFromArchive();

        $this->assertFalse($embroidery->fresh()->isArchived());
        $this->assertFalse($logo->fresh()->isArchived());
    }

    public function testOtherOrdersStayInWork(): void
    {
        [$sewing] = $this->orders();
        $other = ProductionOrder::factory()->create(['workshop_section_id' => $sewing->workshop_section_id]);

        $sewing->archive(User::factory()->planner()->create());

        $this->assertFalse($other->fresh()->isArchived());
    }

    public function testReviewScreenButtonArchivesInternalOrders(): void
    {
        [$sewing, $embroidery] = $this->orders();
        $this->actingAs(User::factory()->planner()->create());

        $this->post("/orders/{$sewing->id}/archive")->assertSessionHasNoErrors();

        $this->assertTrue($embroidery->fresh()->isArchived());
    }

    /**
     * @return ProductionOrder[]
     */
    private function orders(): array
    {
        $sewing = ProductionOrder::factory()->create(['order_number' => 'И0000000500']);

        $internal = fn (string $suffix) => ProductionOrder::factory()->create([
            'order_number' => 'И0000000500'.$suffix,
            'order_year' => $sewing->order_year,
            'parent_order_id' => $sewing->id,
            'workshop_section_id' => $sewing->workshop_section_id
        ]);

        return [$sewing, $internal(ProductionOrder::EMBROIDERY_SUFFIX), $internal(ProductionOrder::LOGO_SUFFIX)];
    }
}
