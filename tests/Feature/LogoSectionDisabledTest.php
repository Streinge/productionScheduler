<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Enums\OrderType;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Support\DepartmentMap;
use App\Support\Import\ManualReviewFinding;
use App\Support\Import\ManualReviewScanner;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use App\Support\Import\SewingExtraWorks;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

class LogoSectionDisabledTest extends TestCase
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

    public function testLogoSectionIsOffByDefault(): void
    {
        $this->assertFalse(DepartmentMap::logoEnabled());
    }

    public function testWorkingSectionsHaveNoLogosWhileOff(): void
    {
        $names = (new DepartmentMap())->workingSections()->pluck('name');

        $this->assertNotContains('Участок нанесения логотипов', $names->all());
        $this->assertContains('Участок вышивки', $names->all());
    }

    public function testWorkingSectionsGetLogosBackWhenOn(): void
    {
        config(['plan.logo_section_enabled' => true]);

        $names = (new DepartmentMap())->workingSections()->pluck('name');

        $this->assertContains('Участок нанесения логотипов', $names->all());
    }

    public function testOnlyLogoDepartmentOrdersWithoutEmbroideryAreForgotten(): void
    {
        $departments = new DepartmentMap();
        $logo = DepartmentMap::LOGO_DEPARTMENT;

        $this->assertTrue($departments->isForgotten($logo, ['Нанесение логотипа']));
        $this->assertTrue($departments->isForgotten($logo, ['Термоэтикетка маркировка']));
        $this->assertTrue($departments->isForgotten($logo, ['Шелкотрансфер']));
        $this->assertTrue($departments->isForgotten($logo, []));
        $this->assertFalse($departments->isForgotten($logo, ['Вышивка', 'Нанесение логотипа']));
        $this->assertFalse($departments->isForgotten($logo, ['Шеврон на велкро']));
        $this->assertFalse($departments->isForgotten('Цех ЧТЗ', ['Нанесение логотипа']));

        config(['plan.logo_section_enabled' => true]);

        $this->assertFalse($departments->isForgotten($logo, ['Нанесение логотипа']));
    }

    public function testImportForgetsLogoOrders(): void
    {
        $this->source->orders = collect([
            $this->makeOrder('И0000000941', DepartmentMap::LOGO_DEPARTMENT, additionalWorks: [
                $this->makeWork('Нанесение логотипа', 'на спину', cost: 30.0)
            ]),
            $this->makeOrder('И0000000942', DepartmentMap::LOGO_DEPARTMENT, items: [
                $this->makeItem('Термоэтикетка маркировка', sku: null)
            ]),
            $this->makeOrder('И0000000943', DepartmentMap::LOGO_DEPARTMENT, additionalWorks: [
                $this->makeWork('Вышивка', 'Герб', stitches: 5000)
            ])
        ]);

        $this->artisan('orders:import', ['--from' => '2026-09-01', '--to' => '2026-10-01'])
            ->expectsOutputToContain('Заказов логотипов пропущено (участок выключен): 2')
            ->assertExitCode(0);

        $this->assertSame(['И0000000943'], ProductionOrder::query()->pluck('order_number')->all());
    }

    public function testRefreshByNumberForgetsLogoOrderToo(): void
    {
        $this->source->orders = collect([
            $this->makeOrder('И0000000941', DepartmentMap::LOGO_DEPARTMENT, additionalWorks: [
                $this->makeWork('Нанесение логотипа', 'на спину', cost: 30.0)
            ])
        ]);

        $this->artisan('orders:refresh', ['orders' => ['И0000000941/2026']])
            ->expectsOutputToContain('участок логотипов выключен')
            ->assertExitCode(0);

        $this->assertSame(0, ProductionOrder::query()->count());
    }

    public function testEmbroideryWithLogoIsPlannedAsEmbroideryOnly(): void
    {
        $order = $this->makeOrder('И0000000943', DepartmentMap::LOGO_DEPARTMENT,
            items: [$this->makeItem('Шеврон на велкро', sku: 'ШЕВ001')],
            additionalWorks: [
                $this->makeWork('Вышивка', 'Герб', stitches: 5000),
                $this->makeWork('Нанесение логотипа', 'на спину', cost: null)
            ]
        );

        $this->assertSame([], $this->reasons($order));

        $stored = app(ProductionOrderImporter::class)->importNew($order);

        $this->assertSame('Участок вышивки', $stored->workshopSection->name);
        $this->assertSame(OrderType::Embroidery, $stored->order_type);
    }

    public function testLabelWithoutSpecificationDoesNotStopEmbroidery(): void
    {
        $order = $this->makeOrder('И0000000943', DepartmentMap::LOGO_DEPARTMENT,
            items: [$this->makeItem('Этикетка большая', sku: 'ЭТИ001')],
            additionalWorks: [$this->makeWork('Вышивка', 'Герб', stitches: 5000)]
        );

        $this->assertNotContains(ManualReviewReason::LogoWorkUnclear, $this->reasons($order));
    }

    public function testSewingOrderWithLogoWorkGetsNoLogoOrderAndNoReview(): void
    {
        $order = $this->makeOrder('И0000000348', 'Цех ЧТЗ',
            items: [$this->makeItem('Костюм рабочий', sku: 'КОС001')],
            additionalWorks: [
                $this->makeWork('Вышивка', 'Герб на груди', stitches: 3589),
                $this->makeWork('Нанесение логотипа', 'на спину', cost: null)
            ]
        );

        $parent = app(ProductionOrderImporter::class)->importNew($order);

        $this->assertSame(0, $parent->manualReviews()->count());
        $this->assertSame(
            ['И0000000348выш'],
            ProductionOrder::query()->whereNotNull('parent_order_id')->pluck('order_number')->all()
        );
    }

    public function testProductWithLogoInNameIsImportedForSewing(): void
    {
        $item = $this->makeItem('Свитшот с лого', sku: 'TEST001');
        $order = $this->makeOrder('TEST001', 'Цех АМЗ', items: [$item]);

        $this->assertFalse(SewingExtraWorks::isAsideFromSewing($item));
        $this->assertSame([], $this->reasons($order));
        $stored = app(ProductionOrderImporter::class)->importNew($order);
        $this->assertSame(1, $stored->items()->count());
        $this->assertSame(12, $stored->items()->sum('quantity'));
        $this->assertSame(100.0, (float) $stored->items()->first()->product->actualSewingCost->sewing_cost);
        $this->assertSame(0, $stored->manualReviews()->count());
        $this->assertSame(0, $stored->internalOrders()->count());
    }

    public function testRereadingProductClearsPreviousNoProductsReason(): void
    {
        $importer = app(ProductionOrderImporter::class);
        $stored = $importer->importNew($this->makeOrder('TEST001', 'Цех АМЗ',
            items: [$this->makeWork('Свитшот с лого', 'Тест', cost: 100.0)]));
        $this->assertSame(0, $stored->items()->count());
        $this->assertTrue($stored->manualReviews()->where('reason', ManualReviewReason::NoProducts)->exists());

        $updated = $importer->importChanged($this->makeOrder('TEST001', 'Цех АМЗ',
            items: [$this->makeItem('Свитшот с лого', sku: 'TEST001')]), $stored->fresh());
        $this->assertSame(12, $updated->items()->sum('quantity'));
        $this->assertSame(0, $updated->manualReviews()->count());
    }

    public function testLogoServiceInProductsIsStillExcluded(): void
    {
        $product = $this->makeItem('Свитшот с лого', sku: 'TEST001');
        $service = $this->makeWork('Нанесение логотипа', 'На грудь', cost: null);
        $order = $this->makeOrder('TEST001', 'Цех АМЗ', items: [$product, $service]);
        $this->assertTrue(SewingExtraWorks::isAsideFromSewing($service));
        $this->assertSame([[$product, false]], SewingExtraWorks::orderLines($order));
        $this->assertSame([], $this->reasons($order));
    }

    public function testProductWithLogoStillRequiresSkuAndIntegerQuantity(): void
    {
        $item = new SourceOrderItem('Свитшот с лого', null, null, 1.5, 100.0);
        $order = $this->makeOrder('TEST001', 'Цех АМЗ', items: [$item]);
        $reasons = $this->reasons($order);
        $this->assertNotContains(ManualReviewReason::NoProducts, $reasons);
        $this->assertContains(ManualReviewReason::MissingSku, $reasons);
        $this->assertContains(ManualReviewReason::FractionalQuantity, $reasons);
    }

    public function testLogoAdditionalWorkWithoutServiceFlagIsStillIgnored(): void
    {
        $work = $this->makeItem('Нанесение логотипа', sku: null);
        $order = $this->makeOrder('TEST001', 'Цех ЧТЗ',
            items: [$this->makeItem('Костюм', sku: 'TEST001')], additionalWorks: [$work]);
        $this->assertTrue(SewingExtraWorks::isIgnored($work));
        $this->assertSame([], $this->reasons($order));
    }

    public function testSilkTransferWithoutSkuOrServiceFlagDoesNotBlockSewing(): void
    {
        $product = $this->makeItem('Костюм тестовый', sku: 'TEST752/1 (TEST79a/10)');
        $work = new SourceOrderItem('Шелкотрансфер', null, null, 12, null, false);
        $order = $this->makeOrder('TEST1363', 'Цех Ленинский', items: [$product], additionalWorks: [$work]);

        $this->assertSame(SewingExtraWorks::LOGO, SewingExtraWorks::kind($work));
        $this->assertSame([], $this->reasons($order));
        $stored = app(ProductionOrderImporter::class)->importNew($order);
        $this->assertSame(12, $stored->items()->sum('quantity'));
        $this->assertSame('TEST752/1 (TEST79a/10)', $stored->items()->first()->product->nomenclature->sku);
        $this->assertSame(0, $stored->internalOrders()->count());
        $this->assertSame(0, $stored->manualReviews()->count());
    }

    public function testEnabledSilkTransferUsesLogoValidationAndRouting(): void
    {
        config(['plan.logo_section_enabled' => true]);
        $work = $this->makeWork('Шелкотрансфер', 'На спину', cost: 30);
        $this->assertSame(SewingExtraWorks::LOGO, SewingExtraWorks::kind($work));
        $this->assertFalse(SewingExtraWorks::isIgnored($work));
        $this->assertNull(SewingExtraWorks::problem($work));
        $section = (new DepartmentMap())->resolve(DepartmentMap::LOGO_DEPARTMENT, ['Шелкотрансфер']);
        $this->assertSame('Участок нанесения логотипов', $section->name);
        $order = $this->makeOrder('TEST1363', DepartmentMap::LOGO_DEPARTMENT, additionalWorks: [$work]);
        $this->assertNotContains(ManualReviewReason::LogoWorkUnclear, $this->reasons($order));
        $this->assertSame(360.0, SewingExtraWorks::amount([$work], SewingExtraWorks::LOGO));
    }

    public function testLogoSectionCannotBeExported(): void
    {
        $logo = (new DepartmentMap())->sectionOf(DepartmentMap::LOGO_TARGET);

        $this->actingAs(User::factory()->planner()->create())
            ->get("/plan/export/{$logo->id}/xlsx")
            ->assertNotFound();
    }

    /**
     * @return ManualReviewReason[]
     */
    private function reasons(SourceOrder $order): array
    {
        return array_map(
            fn (ManualReviewFinding $finding) => $finding->reason,
            (new ManualReviewScanner())->scan($order)
        );
    }

    private function makeOrder(
        string $number,
        string $department,
        array $items = [],
        array $additionalWorks = []
    ): SourceOrder {
        return new SourceOrder(
            orderNumber: $number,
            orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-09-01 10:15:00'),
            department: $department,
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: CarbonImmutable::parse('2026-10-15'),
            approvedBySalesHead: true, approvedBySalesHeadAt: CarbonImmutable::parse('2026-09-02'),
            responsibleGuid: null,
            responsibleName: null,
            items: $items,
            additionalWorks: $additionalWorks
        );
    }

    private function makeItem(string $name, ?string $sku): SourceOrderItem
    {
        return new SourceOrderItem(
            nomenclatureName: $name,
            sku: $sku,
            characteristicName: 'синий',
            quantity: 12.0,
            sewingCost: 100.0
        );
    }

    private function makeWork(string $name, string $specification, ?float $cost = 2.0, ?int $stitches = null): SourceOrderItem
    {
        return new SourceOrderItem(
            nomenclatureName: $name,
            sku: null,
            characteristicName: null,
            quantity: 12.0,
            sewingCost: $cost,
            isService: true,
            specificationName: $specification,
            stitches: $stitches
        );
    }
}
