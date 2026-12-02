<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Enums\RoleCode;
use App\Models\Nomenclature;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderManualReview;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

class ImportOrdersTest extends TestCase
{
    use RefreshDatabase;

    private FakeOrderSource $source;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);

        $this->source = new FakeOrderSource();
        $this->app->instance(ProductionOrderSource::class, $this->source);
    }

    public function testWindowIsRequired(): void
    {
        $this->artisan('orders:import')
            ->expectsOutputToContain('Окно обязательно')
            ->assertExitCode(1);

        $this->artisan('orders:import', ['--from' => '2025-04-01'])
            ->expectsOutputToContain('Окно обязательно')
            ->assertExitCode(1);
    }

    public function testUnapprovedOrderIsNotImportedEvenWithApprovalDate(): void
    {
        $this->source->orders = collect([new SourceOrder(...array_replace(get_object_vars($this->makeOrder()), [
            'approvedBySalesHead' => false,
            'approvedBySalesHeadAt' => CarbonImmutable::parse('2026-09-01'),
        ]))]);

        app(\App\Support\Import\OrderImport::class)->run(CarbonImmutable::parse('2026-01-01'), CarbonImmutable::parse('2027-01-01'));
        $this->assertDatabaseCount('production_orders', 0);
    }

    public function testApprovalRemovalAndRestorationAreSyncedForExistingOrders(): void
    {
        $source = $this->makeOrder();
        $stored = app(\App\Support\Import\ProductionOrderImporter::class)->importNew($source);
        $internal = ProductionOrder::factory()->create([
            'parent_order_id' => $stored->id,
            'workshop_section_id' => $stored->workshop_section_id,
        ]);
        $this->source = new class extends FakeOrderSource {
            public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection
            {
                return collect();
            }
        };
        $this->app->instance(ProductionOrderSource::class, $this->source);
        $this->source->orders = collect([new SourceOrder(...array_replace(get_object_vars($source), [
            'approvedBySalesHead' => false,
        ]))]);
        $import = app(\App\Support\Import\OrderImport::class);
        $from = CarbonImmutable::parse('2027-01-01');
        $to = $from->addDay();
        $import->run($from, $to, includeExisting: true);

        $this->assertFalse($stored->fresh()->approved_by_sales_head);
        $this->assertFalse($internal->fresh()->approved_by_sales_head);
        $this->assertSame(0, ProductionOrder::query()->inWork()->count());
        $this->assertFalse($stored->fresh()->isArchived());

        $this->source->orders = collect([$source]);
        $import->run($from, $to, includeExisting: true);
        $this->assertTrue($stored->fresh()->approved_by_sales_head);
        $this->assertTrue(ProductionOrder::query()->inWork()->whereKey($stored->id)->exists());
    }

    public function testWrongDateFormatIsRejected(): void
    {
        $this->artisan('orders:import', ['--from' => '01.04.2025', '--to' => '2025-05-01'])
            ->expectsOutputToContain('формате ГГГГ-ММ-ДД')
            ->assertExitCode(1);
    }

    public function testWindowMustGoForward(): void
    {
        $this->artisan('orders:import', ['--from' => '2025-05-01', '--to' => '2025-04-01'])
            ->expectsOutputToContain('раньше конца')
            ->assertExitCode(1);
    }

    public function testWindowIsPassedToTheSource(): void
    {
        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01'])
            ->assertExitCode(0);

        $this->assertSame('2025-04-01', $this->source->from->format('Y-m-d'));
        $this->assertSame('2025-05-01', $this->source->to->format('Y-m-d'));
    }

    public function testPlannerLoginImportsOrdersSinceTheSetting(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-10-03 09:00:00'));
        config(['import.orders_since' => '2026-07-03']);
        $this->source->orders = collect([$this->makeOrder()]);

        $this->login(User::factory()->planner());

        $this->assertSame('2026-07-03', $this->source->from->format('Y-m-d'));
        $this->assertSame('2026-10-04', $this->source->to->format('Y-m-d'), 'Сегодняшние заказы входят в окно');
        $this->assertSame(1, ProductionOrder::query()->count());
    }

    public function testDirectorLoginImportsOrdersToo(): void
    {
        config(['import.orders_since' => '2026-07-03']);
        $this->source->orders = collect([$this->makeOrder()]);

        $this->login(User::factory()->role(RoleCode::Director));

        $this->assertSame(1, ProductionOrder::query()->count());
    }

    public function testLoginCanLimitImportToOneHistoricalMonth(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-08 09:00:00'));
        config(['import.orders_since' => '2026-06-01', 'import.orders_until' => '2026-07-01']);

        $this->login(User::factory()->role(RoleCode::Director));

        $this->assertSame('2026-06-01', $this->source->from->format('Y-m-d'));
        $this->assertSame('2026-07-01', $this->source->to->format('Y-m-d'));
    }

    public function testImportUpperLimitDoesNotIncludeFutureOrders(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-15 09:00:00'));
        config(['import.orders_since' => '2026-06-01', 'import.orders_until' => '2026-07-01']);

        app(\App\Support\Import\OrderImport::class)->sinceSetting();

        $this->assertSame('2026-06-16', $this->source->to->format('Y-m-d'));
    }

    public function testReversedImportSettingWindowIsRejected(): void
    {
        config(['import.orders_since' => '2026-07-01', 'import.orders_until' => '2026-06-01']);
        $this->expectException(\InvalidArgumentException::class);
        app(\App\Support\Import\OrderImport::class)->sinceSetting();
    }

    public function testManagerLoginImportsNothing(): void
    {
        config(['import.orders_since' => '2026-07-03']);
        $this->source->orders = collect([$this->makeOrder()]);

        $this->login(User::factory()->manager());

        $this->assertNull($this->source->from);
        $this->assertSame(0, ProductionOrder::query()->count());
    }

    public function testEmptySettingImportsNothing(): void
    {
        config(['import.orders_since' => '']);
        $this->source->orders = collect([$this->makeOrder()]);

        $this->login(User::factory()->planner());

        $this->assertNull($this->source->from);
    }

    public function testFailingImportDoesNotBreakTheLogin(): void
    {
        config(['import.orders_since' => '2026-07-03']);
        $this->app->instance(ProductionOrderSource::class, new class extends FakeOrderSource
        {
            public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection
            {
                throw new \RuntimeException('1С недоступна');
            }
        });

        $this->login(User::factory()->planner())->assertRedirect();

        $this->assertAuthenticated();
    }

    public function testNewOrdersAreStored(): void
    {
        $this->source->orders = collect([
            $this->makeOrder(number: 'И0000000348'),
            $this->makeOrder(number: 'И0000000349')
        ]);

        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01'])
            ->expectsOutputToContain('Получено заказов из 1С: 2')
            ->expectsOutputToContain('Создано заказов: 2')
            ->assertExitCode(0);

        $this->assertSame(2, ProductionOrder::query()->count());
    }

    public function testManualReloadRefreshesAnExistingOrderOutsideTheImportWindow(): void
    {
        $sourceOrder = $this->makeOrder();
        $stored = app(\App\Support\Import\ProductionOrderImporter::class)->importNew($sourceOrder);
        $stored->counterparty = 'Старые данные';
        $stored->save();
        $source = new class extends FakeOrderSource {
            public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection
            {
                return collect();
            }
        };
        $source->orders = collect([$sourceOrder]);
        $this->app->instance(ProductionOrderSource::class, $source);
        config(['import.orders_since' => '2026-06-01', 'import.orders_until' => '2026-07-01']);

        $result = app(\App\Support\Import\OrderImport::class)->sinceSetting(includeExisting: true);

        $this->assertSame(1, $result['updated']);
        $this->assertSame($sourceOrder->counterparty, $stored->fresh()->counterparty);
    }

    public function testManualReloadWorksWhenLoginImportIsDisabled(): void
    {
        $sourceOrder = $this->makeOrder();
        app(\App\Support\Import\ProductionOrderImporter::class)->importNew($sourceOrder);
        $this->source->orders = collect([$sourceOrder]);
        config(['import.orders_since' => '']);

        $result = app(\App\Support\Import\OrderImport::class)->sinceSetting(includeExisting: true);

        $this->assertSame(1, $result['updated']);
    }

    public function testUnchangedOrderIsLeftAlone(): void
    {
        $this->source->orders = collect([$this->makeOrder()]);

        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01']);

        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01'])
            ->expectsOutputToContain('Без изменений: 1')
            ->assertExitCode(0);

        $this->assertSame(1, ProductionOrder::query()->count());
    }

    public function testChangedOrderIsUpdated(): void
    {
        $this->source->orders = collect([$this->makeOrder()]);
        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01']);

        $this->source->orders = collect([
            $this->makeOrder(items: [$this->makeItem(quantity: 30.0)])
        ]);

        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01'])
            ->expectsOutputToContain('Обновлено заказов: 1')
            ->assertExitCode(0);

        $order = ProductionOrder::query()->first();

        $this->assertSame(1, ProductionOrder::query()->count());
        $this->assertSame(30, $order->items()->sum('quantity'));
    }

    public function testOrderInPlanWaitsForTheHeadDecision(): void
    {
        $this->source->orders = collect([$this->makeOrder()]);
        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01']);

        $order = ProductionOrder::query()->first();
        $this->startSewing($order);

        $this->source->orders = collect([
            $this->makeOrder(items: [$this->makeItem(quantity: 30.0)])
        ]);

        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01'])
            ->expectsOutputToContain('Изменены в 1С, ждут НПР (стоят в плане): 1')
            ->assertExitCode(0);

        $this->assertSame(12, $order->items()->sum('quantity'));
        $this->assertNotNull($order->fresh()->onec_changed_at);
    }

    private function startSewing(ProductionOrder $order): void
    {
        $plan = new ProductionPlan([
            'plan_title' => 'План для теста',
            'contents_plan' => [
                (string) $order->id => [
                    'productionOrderId' => $order->id,
                    'sewingStartAt' => now()->subDay()->toIso8601String()
                ]
            ]
        ]);

        $plan->user_id = User::factory()->create()->id;
        $plan->is_current = true;
        $plan->save();
    }

    public function testArchivedOrderIsNotBroughtBack(): void
    {
        $this->source->orders = collect([$this->makeOrder()]);
        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01']);

        $order = ProductionOrder::query()->first();
        $order->archived_at = now();
        $order->archived_by_id = User::factory()->create()->id;
        $order->save();

        $this->source->orders = collect([
            $this->makeOrder(items: [$this->makeItem(quantity: 30.0)])
        ]);

        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01'])
            ->expectsOutputToContain('Архивных пропущено: 1')
            ->assertExitCode(0);

        $this->assertSame(12, $order->items()->sum('quantity'));
        $this->assertNotNull($order->fresh()->archived_at);
        $this->assertSame(1, ProductionOrder::query()->count());
    }

    public function testOrderForReviewIsStoredWithItsReasons(): void
    {
        $this->source->orders = collect([
            $this->makeOrder(items: [$this->makeItem(name: 'Услуги по пошиву', sku: null, sewingCost: null)])
        ]);

        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01'])
            ->assertExitCode(0);

        $this->assertSame(1, ProductionOrder::query()->count());
        $this->assertSame(3, ProductionOrderManualReview::query()->count());
    }

    public function testOrdersForReviewAreCountedInTheSummary(): void
    {
        $this->source->orders = collect([
            $this->makeOrder(items: [$this->makeItem(name: 'Услуги по пошиву', sku: null, sewingCost: null)])
        ]);

        $this->artisan('orders:import', ['--from' => '2025-04-01', '--to' => '2025-05-01'])
            ->expectsOutputToContain('Из них ушли на разбор НПР: 1')
            ->assertExitCode(0);
    }

    public function testDryRunStoresNothing(): void
    {
        $this->source->orders = collect([$this->makeOrder()]);

        $this->artisan('orders:import', [
            '--from' => '2025-04-01',
            '--to' => '2025-05-01',
            '--dry-run' => true
        ])
            ->expectsOutputToContain('ничего не записано')
            ->assertExitCode(0);

        $this->assertSame(0, ProductionOrder::query()->count());
        $this->assertSame(0, Nomenclature::query()->count());
    }

    /**
     * @param  SourceOrderItem[]  $items
     */
    private function login(\Illuminate\Database\Eloquent\Factories\Factory $user)
    {
        $this->withoutVite();
        $this->withoutDefer();
        $this->seed(RoleSeeder::class);

        $user = $user->create(['password' => Hash::make('secret-pass')]);

        $response = $this->post('/login', ['login' => $user->login, 'password' => 'secret-pass']);

        // Вход НПР и директора ведёт на экран загрузки, а тот сам зовёт
        // загрузку заказов (решение 2026-10-05) — здесь это делает тест.
        if ($response->isRedirect(route('orders.loading'))) {
            $this->postJson('/orders/load')->assertOk();
        }

        return $response;
    }

    private function makeOrder(string $number = 'И0000000348', array $items = []): SourceOrder
    {
        return new SourceOrder(
            orderNumber: $number,
            orderYear: 2025,
            documentAt: CarbonImmutable::parse('2025-04-10 10:15:00'),
            department: 'Цех Ленинский',
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: CarbonImmutable::parse('2025-05-15'),
            approvedBySalesHead: true, approvedBySalesHeadAt: null,
            responsibleGuid: null,
            responsibleName: null,
            items: $items === [] ? [$this->makeItem()] : $items,
            additionalWorks: []
        );
    }

    private function makeItem(
        string $name = 'Китель парадный «Кадет» р.44/164',
        ?string $sku = 'КУР319',
        ?float $sewingCost = 630.0,
        float $quantity = 12.0
    ): SourceOrderItem {
        return new SourceOrderItem(
            nomenclatureName: $name,
            sku: $sku,
            characteristicName: 'тёмно-синий/красный',
            quantity: $quantity,
            sewingCost: $sewingCost
        );
    }
}
