<?php

namespace Tests\Feature;

use App\Enums\OrderType;
use App\Enums\ProductivityOperation;
use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionPlan;
use App\Models\ProductSewingCost;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Models\WorkshopSectionAverageProductivity;
use App\Support\DepartmentMap;
use App\Support\Planning\MoveRules;
use App\Support\Planning\PlanningLock;
use App\Support\Planning\ProductionPlanBuilder;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MoveRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(WorkshopSeeder::class);
    }

    #[DataProvider('provideMoves')]
    public function testMoveIsAllowedOnlyByOrderType(
        ?OrderType $type,
        array $from,
        array $to,
        ?string $refusal
    ): void {
        $order = ProductionOrder::factory()->for($this->section($from))->create(['order_type' => $type]);

        $this->assertSame($refusal, app(MoveRules::class)->refusal($order, $this->section($to)->id));
    }

    public static function provideMoves(): array
    {
        $embroidery = DepartmentMap::EMBROIDERY_TARGET;
        $logo = DepartmentMap::LOGO_TARGET;
        $chtz = ['Цех ЧТЗ', 'Основной цех'];
        $amz = ['Цех АМЗ', 'Поток пошива спецодежды'];
        $distribution = DepartmentMap::FALLBACK;

        return [
            'пошив между пошивными — можно' => [OrderType::Workwear, $chtz, $amz, null],
            'из «Распределения» на пошив — можно' => [OrderType::Workwear, $distribution, $chtz, null],
            'пошив на вышивку — нельзя' => [OrderType::Workwear, $chtz, $embroidery, MoveRules::SEWING_TO_EMBROIDERY],
            'пошив на логотипы — нельзя' => [OrderType::Workwear, $chtz, $logo, MoveRules::SEWING_TO_EMBROIDERY],
            'из «Распределения» на вышивку — нельзя' => [
                OrderType::Workwear, $distribution, $embroidery, MoveRules::SEWING_TO_EMBROIDERY
            ],
            'без типа на логотипы — нельзя' => [null, $distribution, $logo, MoveRules::SEWING_TO_EMBROIDERY],
            'вышивка в своей очереди — можно' => [OrderType::Embroidery, $embroidery, $embroidery, null],
            'вышивка на логотипы — нельзя' => [OrderType::Embroidery, $embroidery, $logo, MoveRules::EMBROIDERY_ONLY],
            'вышивка на пошив — нельзя' => [OrderType::Embroidery, $embroidery, $chtz, MoveRules::EMBROIDERY_TO_SEWING],
            'вышивка в «Распределение» — нельзя' => [
                OrderType::Embroidery, $embroidery, $distribution, MoveRules::EMBROIDERY_TO_SEWING
            ],
            'логотип в своей очереди — можно' => [OrderType::Logo, $logo, $logo, null],
            'логотип на вышивку — нельзя' => [OrderType::Logo, $logo, $embroidery, MoveRules::LOGO_ONLY],
            'логотип на пошив — нельзя' => [OrderType::Logo, $logo, $amz, MoveRules::EMBROIDERY_TO_SEWING],
        ];
    }

    public function testRefusedMoveIsReportedByThePreview(): void
    {
        $this->setProductivity();

        $order = $this->plannedOrder($this->section(['Цех ЧТЗ', 'Основной цех']));
        $planner = User::factory()->planner()->create();
        $plan = $this->currentPlan($planner);

        $this->actingAs($planner);
        app(PlanningLock::class)->start($planner);

        $this->postJson('/plan/preview', [
            'basePlanId' => $plan->id,
            'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $this->section(DepartmentMap::LOGO_TARGET)->id]
            ]
        ])
            ->assertStatus(422)
            ->assertJsonPath('message', MoveRules::SEWING_TO_EMBROIDERY);
    }

    public function testZeroProductivityBlocksPreviewSaveAndVariantEvenInSeamstressMode(): void
    {
        $this->setProductivity();
        $from = $this->section(['Цех ЧТЗ', 'Основной цех']);
        $target = $this->section(['Цех Ленинский', 'Участок пошива парадной формы']);
        $order = $this->plannedOrder($from);
        $planner = User::factory()->planner()->create();
        $plan = $this->currentPlan($planner);
        app(\App\Support\Planning\ProductivityModeSetting::class)->set(\App\Enums\ProductivityMode::Seamstresses, $planner);
        app(\App\Support\Planning\SectionProductivity::class)->set($target, ProductivityOperation::Sewing, 0);
        $this->actingAs($planner);
        app(PlanningLock::class)->start($planner);

        foreach (['/plan/preview', '/plan/save', '/plan/variant'] as $url) {
            $this->postJson($url, ['basePlanId' => $plan->id, 'moves' => [
                ['productionOrderId' => $order->id, 'workshopSectionId' => $target->id]
            ]])->assertUnprocessable()->assertJsonPath('message', MoveRules::CLOSED_SECTION);
        }

        $this->assertSame($from->id, $order->fresh()->workshop_section_id);
        $this->get('/basePlan')->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
            ->where('typedSections.closed', [$target->id]));
        app(\App\Support\Planning\SectionProductivity::class)->set($target, ProductivityOperation::Sewing, 10000);
        $this->assertNull(app(MoveRules::class)->refusal($order, $target->id));
    }

    private function plannedOrder(WorkshopSection $section): ProductionOrder
    {
        $order = ProductionOrder::factory()->for($section)->create();
        $product = Product::factory()->create(['nomenclature_id' => Nomenclature::factory()->create()->id]);

        ProductSewingCost::factory()->actual()->create(['product_id' => $product->id, 'sewing_cost' => 1000.0]);
        ProductionOrderItem::factory()->create([
            'production_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => 10
        ]);

        return $order;
    }

    private function currentPlan(User $author): ProductionPlan
    {
        $plan = new ProductionPlan([
            'plan_title' => 'Действующий',
            'contents_plan' => app(ProductionPlanBuilder::class)->build(ProductionOrder::all())
        ]);

        $plan->user_id = $author->id;
        $plan->is_current = true;
        $plan->save();

        return $plan;
    }

    private function setProductivity(): void
    {
        $departments = new DepartmentMap();
        $sewingSections = $departments->sewingSections()->keyBy('id');

        foreach ($departments->workingSections() as $section) {
            $operations = $sewingSections->has($section->id)
                ? ProductivityOperation::cases()
                : [ProductivityOperation::Sewing];

            foreach ($operations as $operation) {
                WorkshopSectionAverageProductivity::factory()
                    ->for($section)
                    ->actual()
                    ->operation($operation)
                    ->create([
                        'productivity' => $operation === ProductivityOperation::Sewing ? 10000 : 10
                    ]);
            }
        }
    }

    /**
     * @param  array{0: string, 1: string}  $target
     */
    private function section(array $target): WorkshopSection
    {
        return (new DepartmentMap())->sectionOf($target);
    }
}
