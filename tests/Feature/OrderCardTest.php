<?php

namespace Tests\Feature;

use App\Enums\RoleCode;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\Product;
use App\Models\User;
use App\Support\Import\OrderCardReader;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

class OrderCardTest extends TestCase
{
    use RefreshDatabase;

    private FakeOrderSource $source;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(WorkshopSeeder::class);
        $this->source = new FakeOrderSource();
        $this->app->bind(OrderCardReader::class, fn () => new OrderCardReader($this->source));
    }

    public function testOnlyPlannerAndDirectorCanReadCards(): void
    {
        $query = ['number' => 'Д720', 'year' => 2026];
        $this->postJson('/orders/card', $query)->assertUnauthorized();
        $this->actingAs(User::factory()->manager()->create())->postJson('/orders/card', $query)->assertForbidden();
        $this->actingAs(User::factory()->role(RoleCode::SalesHead)->create())->postJson('/orders/card', $query)->assertForbidden();
        $this->actingAs(User::factory()->planner()->create())->postJson('/orders/card', $query)->assertOk();
        $this->actingAs(User::factory()->role(RoleCode::Director)->create())->postJson('/orders/card', $query)->assertOk();
    }

    public function testCardShowsSourceDepartmentAndRawFieldsWithoutImportingOrCalculatingDuration(): void
    {
        $this->source->orders = collect([$this->order()]);
        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/card', ['number' => ' д 720 ', 'year' => 2026])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('orders.0.number', 'Д0000000720')
            ->assertJsonPath('orders.0.department', 'Цех ЧТЗ')
            ->assertJsonPath('orders.0.executed', true)
            ->assertJsonPath('orders.0.counterparty', 'Тестовый контрагент')
            ->assertJsonPath('orders.0.manager', 'Тестовый менеджер')
            ->assertJsonPath('orders.0.items.0.characteristic', 'синий')
            ->assertJsonPath('orders.0.items.0.sewingCost', 120)
            ->assertJsonPath('orders.0.items.0.calculatedCost', 120)
            ->assertJsonPath('orders.0.items.0.costSource', 'oneC')
            ->assertJsonPath('orders.0.sewingUnitCost', 120)
            ->assertJsonPath('orders.0.additionalWorks.0.stitches', 3500)
            ->assertJsonMissingPath('orders.0.sewingEndAt');

        $this->assertContains(['Д0000000720', 2026], $this->source->keys);
        $this->assertSame(0, ProductionOrder::count());
        $this->assertSame(0, Product::count());
        $this->assertSame(0, ProductionPlan::count());
    }

    public function testEveryRequestReadsTheCurrentDepartmentAgain(): void
    {
        $this->actingAs(User::factory()->planner()->create());
        $this->source->orders = collect([$this->order()]);
        $this->postJson('/orders/card', ['number' => 'Д720', 'year' => 2026])->assertJsonPath('orders.0.department', 'Цех ЧТЗ');
        $this->source->orders = collect([$this->order()->withDepartment('Цех Ленинский')]);
        $this->postJson('/orders/card', ['number' => 'Д720', 'year' => 2026])->assertJsonPath('orders.0.department', 'Цех Ленинский');
    }

    public function testUnapprovedOrderIsStillAvailableInReadOnlyCard(): void
    {
        $this->source->orders = collect([new SourceOrder(...array_replace(get_object_vars($this->order()), [
            'approvedBySalesHead' => false,
        ]))]);
        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/card', ['number' => 'Д720', 'year' => 2026])
            ->assertOk()->assertJsonCount(1, 'orders');
        $this->assertDatabaseCount('production_orders', 0);
    }

    public function testCardShowsFilePriceAndItsSourceWithoutReplacingRawOneCPrice(): void
    {
        \App\Models\TrueSewingCostCommon::create(['sku' => 'КУР100', 'sewing_cost' => 450, 'is_actual' => true]);
        $this->source->orders = collect([new SourceOrder(...array_replace(get_object_vars($this->order()), [
            'items' => [new SourceOrderItem('Тестовое изделие', 'КУР100', 'синий', 10, null)]
        ]))]);
        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/card', ['number' => 'Д720', 'year' => 2026])->assertOk()
            ->assertJsonPath('orders.0.items.0.sewingCost', null)
            ->assertJsonPath('orders.0.items.0.calculatedCost', 450)
            ->assertJsonPath('orders.0.items.0.costSource', 'file')
            ->assertJsonPath('orders.0.items.0.costSourceLabel', 'Из общего файла расценок')
            ->assertJsonPath('orders.0.sewingUnitCost', 450);
        $this->assertSame(0, Product::count());
    }

    public function testAmzFlowCardShowsAmzFileAsTheCalculationSource(): void
    {
        \App\Models\TrueSewingCostAmz::create(['sku' => 'КУР100', 'sewing_cost' => 350, 'is_actual' => true]);
        $this->source->orders = collect([$this->order()->withDepartment('Цех АМЗ')]);
        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/card', ['number' => 'Д720', 'year' => 2026])->assertOk()
            ->assertJsonPath('orders.0.items.0.sewingCost', 120)
            ->assertJsonPath('orders.0.items.0.calculatedCost', 350)
            ->assertJsonPath('orders.0.items.0.costSourceLabel', 'Из файла расценок АМЗ')
            ->assertJsonPath('orders.0.sewingUnitCost', 350);
    }

    public function testUnitCostUsesMinimumAcrossSizesWithoutMultiplyingByQuantity(): void
    {
        $this->source->orders = collect([new SourceOrder(...array_replace(get_object_vars($this->order()), [
            'items' => [
                new SourceOrderItem('Тестовое изделие', 'КУР100', 'размер 48', 10, 180),
                new SourceOrderItem('Тестовое изделие', 'КУР100', 'размер 50', 30, 120),
                new SourceOrderItem('Тестовое изделие', 'КУР100', 'размер 52', 5, 150),
            ]
        ]))]);
        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/card', ['number' => 'Д720', 'year' => 2026])->assertOk()
            ->assertJsonPath('orders.0.sewingUnitCost', 120)
            ->assertJsonPath('orders.0.items.0.sewingCost', 180)
            ->assertJsonPath('orders.0.items.1.sewingCost', 120)
            ->assertJsonMissingPath('orders.0.sewingTotal');
    }

    public function testNumberAndYearAreBothRequiredAndUnknownOrderIsEmpty(): void
    {
        $this->actingAs(User::factory()->planner()->create());
        $this->postJson('/orders/card', [])->assertUnprocessable()->assertJsonValidationErrors(['number', 'year']);
        $this->postJson('/orders/card', ['number' => 'Д720', 'year' => 99])->assertUnprocessable();
        $this->postJson('/orders/card', ['number' => 'Д720', 'year' => 2025])->assertOk()->assertJsonCount(0, 'orders');
        $this->assertContains(['Д0000000720', 2025], $this->source->keys);
    }

    public function testDuplicateDocumentsAreAllShown(): void
    {
        $this->source->orders = collect([$this->order(), $this->order()->withDepartment('Цех Ленинский')]);
        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/card', ['number' => 'Д720', 'year' => 2026])->assertOk()->assertJsonCount(2, 'orders');
    }

    public function testUnavailableOneCDoesNotReturnOldDataOrSqlDetails(): void
    {
        $this->source = new class extends FakeOrderSource {
            public function ordersByKeys(array $keys): \Illuminate\Support\Collection
            {
                throw new \RuntimeException('SQL internal details');
            }
        };
        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/card', ['number' => 'Д720', 'year' => 2026])
            ->assertStatus(503)->assertJsonMissingPath('orders')->assertDontSee('SQL internal details');
    }

    private function order(): SourceOrder
    {
        return new SourceOrder(
            orderNumber: 'Д0000000720', orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-06-10 12:00:00'), department: 'Цех ЧТЗ',
            counterparty: 'Тестовый контрагент', desiredReadyAt: CarbonImmutable::parse('2026-06-30'),
            approvedBySalesHead: true, approvedBySalesHeadAt: CarbonImmutable::parse('2026-06-11'), responsibleGuid: null,
            responsibleName: 'Тестовый менеджер',
            items: [new SourceOrderItem('Тестовое изделие', 'КУР100', 'синий', 10, 120)],
            additionalWorks: [new SourceOrderItem('Вышивка', null, null, 10, null, true,
                specificationName: 'Тестовая вышивка', stitches: 3500)],
            isExecuted: true
        );
    }
}
