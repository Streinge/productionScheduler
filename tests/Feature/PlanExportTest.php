<?php

namespace Tests\Feature;

use App\Models\ProductionPlan;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PlanExportTest extends TestCase
{
    use RefreshDatabase;

    private WorkshopSection $section;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([RoleSeeder::class, WorkshopSeeder::class]);

        $this->section = app(DepartmentMap::class)->resolve('Цех ЧТЗ');
    }

    public function testPlannerDownloadsPdfAndXlsx(): void
    {
        $this->currentPlan();
        $planner = User::factory()->planner()->create();

        $pdf = $this->actingAs($planner)->get("/plan/export/{$this->section->id}/pdf");
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->streamedContent());
        $this->assertStringContainsString('attachment', $pdf->headers->get('Content-Disposition'));

        $xlsx = $this->actingAs($planner)->get("/plan/export/{$this->section->id}/xlsx");
        $xlsx->assertOk();
        $this->assertStringStartsWith('PK', $xlsx->streamedContent());
    }

    public function testManagerMayNotDownload(): void
    {
        $this->currentPlan();

        $this->actingAs(User::factory()->manager()->create())
            ->get("/plan/export/{$this->section->id}/pdf")
            ->assertForbidden();
    }

    public function testDistributionIsNotExported(): void
    {
        $this->currentPlan();

        $this->actingAs(User::factory()->planner()->create())
            ->get('/plan/export/' . app(DepartmentMap::class)->distributionSection()->id . '/pdf')
            ->assertNotFound();
    }

    public function testUnknownFormatIsNotFound(): void
    {
        $this->currentPlan();

        $this->actingAs(User::factory()->planner()->create())
            ->get("/plan/export/{$this->section->id}/docx")
            ->assertNotFound();
    }

    public function testWithoutCurrentPlanThereIsNothingToExport(): void
    {
        $this->actingAs(User::factory()->planner()->create())
            ->get("/plan/export/{$this->section->id}/pdf")
            ->assertNotFound();
    }

    private function currentPlan(): ProductionPlan
    {
        return ProductionPlan::factory()->create([
            'contents_plan' => [],
            'is_current' => true,
            'approved_at' => now(),
        ]);
    }
}
