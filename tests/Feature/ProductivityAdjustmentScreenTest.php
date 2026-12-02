<?php

namespace Tests\Feature;

use App\Enums\RoleCode;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionProductivityAdjustment;
use App\Support\DepartmentMap;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ProductivityAdjustmentScreenTest extends TestCase
{
    use RefreshDatabase;

    private User $director;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
        $this->director = User::factory()->role(RoleCode::Director)->create();
    }

    public function testDirectorSeesTenWorkingSections(): void
    {
        $this->actingAs($this->director);

        $this->get('/sections/adjustments')->assertInertia(function (AssertableInertia $page) {
            $page->component('ProductivityAdjustments')
                ->where('limits', ['min' => -50, 'max' => 50]);

            $sections = collect($page->toArray()['props']['workshops'])->pluck('sections')->flatten(1);

            $this->assertCount(10, $sections);
            // В JSON 0.0 приезжает как 0, поэтому сравнение не строгое по типу.
            $this->assertEquals([0], $sections->pluck('percent')->unique()->values()->all());
        });
    }

    public function testOnlyDirectorGetsIn(): void
    {
        $this->actingAs(User::factory()->planner()->create())
            ->get('/sections/adjustments')
            ->assertForbidden();

        $this->actingAs(User::factory()->manager()->create())
            ->post('/sections/adjustments', ['values' => []])
            ->assertForbidden();
    }

    public function testChangedValuesAreStoredWithAuthor(): void
    {
        $section = $this->section();

        $this->actingAs($this->director)
            ->post('/sections/adjustments', ['values' => [
                ['sectionId' => $section->id, 'percent' => 12.5]
            ]])
            ->assertSessionHasNoErrors();

        $row = WorkshopSectionProductivityAdjustment::query()->sole();

        $this->assertSame('12.50', $row->percent);
        $this->assertTrue($row->is_actual);
        $this->assertSame($this->director->id, $row->entered_by_id);
    }

    public function testZeroForSectionWithoutAdjustmentWritesNothing(): void
    {
        $values = (new DepartmentMap())->workingSections()
            ->map(fn (WorkshopSection $section) => ['sectionId' => $section->id, 'percent' => 0])
            ->all();

        $this->actingAs($this->director)
            ->post('/sections/adjustments', ['values' => $values])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Ничего не изменилось');

        $this->assertSame(0, WorkshopSectionProductivityAdjustment::query()->count());
    }

    public function testPercentOutsideLimitsIsRejected(): void
    {
        $this->actingAs($this->director)
            ->post('/sections/adjustments', ['values' => [
                ['sectionId' => $this->section()->id, 'percent' => 50.5]
            ]])
            ->assertSessionHasErrors('values.0.percent');

        $this->assertSame(0, WorkshopSectionProductivityAdjustment::query()->count());
    }

    public function testMoreThanTwoDecimalsIsRejected(): void
    {
        $this->actingAs($this->director)
            ->post('/sections/adjustments', ['values' => [
                ['sectionId' => $this->section()->id, 'percent' => 1.255]
            ]])
            ->assertSessionHasErrors('values.0.percent');
    }

    public function testNonWorkingSectionRejectsWholeRequest(): void
    {
        $working = (new DepartmentMap())->workingSections()->pluck('id');
        $idle = WorkshopSection::query()->whereNotIn('id', $working)->firstOrFail();

        $this->actingAs($this->director)
            ->post('/sections/adjustments', ['values' => [
                ['sectionId' => $this->section()->id, 'percent' => 10],
                ['sectionId' => $idle->id, 'percent' => 10]
            ]])
            ->assertSessionHasErrors('values');

        // Проверка идёт до записи: первая строка тоже не записана.
        $this->assertSame(0, WorkshopSectionProductivityAdjustment::query()->count());
    }

    private function section(): WorkshopSection
    {
        return (new DepartmentMap())->workingSections()->first();
    }
}
