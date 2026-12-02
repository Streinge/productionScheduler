<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Enums\NomenclatureKind;
use App\Enums\OrderType;
use App\Enums\RoleCode;
use App\Models\Nomenclature;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\ServiceSku;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProductionOrderImporterTest extends TestCase
{
    use RefreshDatabase;

    private const RESPONSIBLE_GUID = '9a1f0c3d5e6b4a7c8d9e0f1a2b3c4d5e';

    private const SPECIFICATION_GUID = '1b2c3d4e5f60718293a4b5c6d7e8f900';

    private const NO_RULES_DEPARTMENT = 'Резерв';

    protected function setUp(): void
    {
        parent::setUp();

        config(['plan.logo_section_enabled' => true]);

        $this->seed(WorkshopSeeder::class);
    }

    public function testCleanOrderIsStoredWithItemsAndWorks(): void
    {
        $order = $this->makeOrder(
            department: DepartmentMap::LOGO_DEPARTMENT,
            items: [
                $this->makeItem(name: 'Китель парадный «Кадет» р.44/164', quantity: 12.0, sewingCost: 630.0),
                $this->makeItem(name: 'Китель парадный «Кадет» р.50/170', quantity: 5.0, sewingCost: 660.0)
            ],
            additionalWorks: [
                $this->makeItem(
                    name: 'Вышивка',
                    sku: 'ВЫШ001',
                    quantity: 170.0,
                    sewingCost: 2.0,
                    specificationName: 'Герб на груди',
                    stitches: 3589
                )
            ]
        );

        $stored = $this->importer()->importNew($order);

        $this->assertSame('И0000000348', $stored->order_number);
        $this->assertSame(2026, $stored->order_year);
        $this->assertSame('ООО «Ромашка»', $stored->counterparty);
        $this->assertSame('2026-10-15', $stored->desired_ready_at->format('Y-m-d'));
        $this->assertSame('Участок вышивки', $stored->workshopSection->name);
        $this->assertSame('Цех Ленинский', $stored->workshopSection->workshop->name);
        $this->assertSame(0, $stored->manualReviews()->count());
        // Заказ вышивки: позиции — вышивка (по ней стежки) и то, на чём вышивают.
        $this->assertSame(3, $stored->items()->count());
        $this->assertSame(187, $stored->items()->sum('quantity'));
        $this->assertSame(170.0 * 3589, $stored->work_amount);
        $this->assertSame(1, $stored->additionalWorks()->count());
        $this->assertSame(170, $stored->additionalWorks()->sum('quantity'));
    }

    public function testPriceFromOneCBecomesActualCost(): void
    {
        $order = $this->makeOrder(items: [$this->makeItem(sewingCost: 630.0)]);

        $stored = $this->importer()->importNew($order);
        $product = $stored->items()->first()->product;

        $this->assertSame(630.0, $product->actualSewingCost()->first()->sewing_cost);
        $this->assertSame('Из 1С', $product->actualSewingCost()->first()->source->label());
    }

    public function testNewPriceReplacesTheActualOne(): void
    {
        $item = $this->makeItem(sewingCost: 630.0);
        $this->importer()->importNew($this->makeOrder(items: [$item]));

        $dearer = $this->makeItem(sewingCost: 660.0);
        $second = $this->importer()->importNew(
            $this->makeOrder(number: 'И0000000349', items: [$dearer])
        );

        $product = $second->items()->first()->product;

        $this->assertSame(2, $product->sewingCosts()->count());
        $this->assertSame(660.0, $product->actualSewingCost()->first()->sewing_cost);
    }

    public function testServiceIsStoredAsServiceKind(): void
    {
        $order = $this->makeOrder(
            department: self::NO_RULES_DEPARTMENT,
            items: [$this->makeItem()],
            additionalWorks: [$this->makeItem(name: 'Нанесение логотипа', sku: 'ЛОГ001', sewingCost: 8.06, isService: true)]
        );

        $this->importer()->importNew($order);

        $this->assertSame(
            NomenclatureKind::Service,
            Nomenclature::where('name', 'Нанесение логотипа')->first()->kind
        );
        $this->assertSame(
            NomenclatureKind::Product,
            Nomenclature::where('sku', 'КУР319')->first()->kind
        );
    }

    public function testDifferentSpecificationsMakeDifferentWorks(): void
    {
        $order = $this->makeOrder(
            department: self::NO_RULES_DEPARTMENT,
            items: [$this->makeItem()],
            additionalWorks: [
                $this->makeItem(
                    name: 'Нанесение логотипа',
                    sku: 'ЛОГ001',
                    quantity: 12.0,
                    sewingCost: 8.06,
                    specificationName: 'Молния 3х4 белый'
                ),
                $this->makeItem(
                    name: 'Нанесение логотипа',
                    sku: 'ЛОГ001',
                    quantity: 12.0,
                    sewingCost: 8.06,
                    specificationName: 'Звезда 5х5 красная'
                )
            ]
        );

        $stored = $this->importer()->importNew($order);
        $names = $stored->additionalWorks()->with('product.nomenclature')->get()
            ->map(fn ($work) => $work->product->nomenclature->name)
            ->sort()
            ->values()
            ->all();

        $this->assertSame(2, $stored->additionalWorks()->count());
        $this->assertSame(
            ['Нанесение логотипа Звезда 5х5 красная', 'Нанесение логотипа Молния 3х4 белый'],
            $names
        );
    }

    public function testSpecificationWithoutNameLeavesItsIdInTheName(): void
    {
        $order = $this->makeOrder(
            department: self::NO_RULES_DEPARTMENT,
            items: [$this->makeItem()],
            additionalWorks: [
                $this->makeItem(
                    name: 'Вышивка',
                    sku: 'ВЫШ001',
                    sewingCost: 2.0,
                    specificationGuid: self::SPECIFICATION_GUID
                )
            ]
        );

        $this->importer()->importNew($order);

        $this->assertSame(
            1,
            Nomenclature::where('name', 'Вышивка ' . self::SPECIFICATION_GUID)->count()
        );
    }

    public function testWorkWithoutSpecificationKeepsItsName(): void
    {
        $order = $this->makeOrder(
            department: self::NO_RULES_DEPARTMENT,
            items: [$this->makeItem()],
            additionalWorks: [$this->makeItem(name: 'Вышивка', sku: 'ВЫШ001', sewingCost: 2.0)]
        );

        $this->importer()->importNew($order);

        $this->assertSame(1, Nomenclature::where('name', 'Вышивка')->count());
    }

    public function testSpecificationIsNotAddedToProductNames(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(specificationName: 'Молния 3х4 белый')
        ]);

        $this->importer()->importNew($order);

        $this->assertSame(
            1,
            Nomenclature::where('name', 'Китель парадный «Кадет» р.44/164')->count()
        );
    }

    public function testTheSameWorkWithTheSameSpecificationIsSummed(): void
    {
        $order = $this->makeOrder(
            department: self::NO_RULES_DEPARTMENT,
            items: [$this->makeItem()],
            additionalWorks: [
                $this->makeItem(name: 'Нанесение логотипа', sku: 'ЛОГ001', quantity: 12.0, sewingCost: 8.06),
                $this->makeItem(name: 'Нанесение логотипа', sku: 'ЛОГ001', quantity: 12.0, sewingCost: 8.06)
            ]
        );

        $stored = $this->importer()->importNew($order);

        $this->assertSame(1, $stored->additionalWorks()->count());
        $this->assertSame(24, $stored->additionalWorks()->sum('quantity'));
    }

    public function testOrderWithProblemIsStoredWithoutItems(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(quantity: 12.5)
        ]);

        $stored = $this->importer()->importNew($order);
        $reasons = $stored->manualReviews()->pluck('reason')->all();

        $this->assertSame(0, $stored->items()->count());
        $this->assertSame(0, Nomenclature::query()->count());
        $this->assertEquals([ManualReviewReason::FractionalQuantity], $reasons);
    }

    public function testOrderWaitingForReviewKeepsProductNameWithoutSize(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(name: 'Китель парадный «Кадет» р.44/164', quantity: 12.5),
            $this->makeItem(name: 'Галстук Кадет', sku: 'ГАЛ009', quantity: 12.0)
        ]);

        $stored = $this->importer()->importNew($order);

        $this->assertSame(0, $stored->items()->count());
        $this->assertSame('Китель парадный «Кадет»', $stored->product_name);
    }

    public function testOrderWithoutProductsHasNoProductName(): void
    {
        $order = $this->makeOrder(
            department: self::NO_RULES_DEPARTMENT,
            additionalWorks: [$this->makeItem(name: 'Вышивка', sku: 'ВЫШ001', sewingCost: 2.0)]
        );

        $this->assertNull($this->importer()->importNew($order)->product_name);
    }

    public function testChangedOrderGetsNewProductName(): void
    {
        $stored = $this->importer()->importNew($this->makeOrder(items: [$this->makeItem()]));

        $updated = $this->importer()->importChanged(
            $this->makeOrder(items: [$this->makeItem(name: 'Брюки парадные «Кадет» р.44/164', sku: 'БР100')]),
            $stored->load('items.product.nomenclature', 'additionalWorks.product.nomenclature')
        );

        $this->assertSame('Брюки парадные «Кадет»', $updated->product_name);
    }

    public function testOrderWaitingOnlyForOneTimeCostIsStoredWithItems(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(name: 'Услуги по пошиву', sku: 'УСЛ001', quantity: 1.0, sewingCost: null, isService: true)
        ]);

        $stored = $this->importer()->importNew($order);
        $reasons = $stored->manualReviews()->pluck('reason')->all();

        $this->assertSame(1, $stored->items()->count());
        $this->assertEqualsCanonicalizing(
            [ManualReviewReason::MissingPrice, ManualReviewReason::SewingWithExtraWorks],
            $reasons
        );
    }

    public function testServiceWithoutSkuGetsItsOwnSku(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(name: 'Услуги по пошиву', sku: null, quantity: 1.0, sewingCost: null, isService: true)
        ]);

        $stored = $this->importer()->importNew($order);
        $reasons = $stored->manualReviews()->pluck('reason')->all();
        $sku = $stored->items()->first()->product->nomenclature->sku;

        $this->assertSame(1, $stored->items()->count());
        $this->assertStringStartsWith(ServiceSku::PREFIX, $sku);
        $this->assertContainsEquals(ManualReviewReason::ServiceWithoutSku, $reasons);
    }

    public function testUnpricedServiceKeepsOneSkuAcrossImports(): void
    {
        $service = fn (string $number) => $this->makeOrder(number: $number, items: [
            $this->makeItem(name: 'Услуги по пошиву', sku: null, quantity: 1.0, sewingCost: null, isService: true)
        ]);

        $first = $this->importer()->importNew($service('И0000000348'));
        $second = $this->importer()->importNew($service('И0000000349'));

        $this->assertSame(
            $first->items()->first()->product_id,
            $second->items()->first()->product_id
        );
        $this->assertSame(1, Nomenclature::where('name', 'Услуги по пошиву')->count());
    }

    public function testServiceWithPriceFromOneCReusesSkuOfTheSamePrice(): void
    {
        $service = fn (string $number, float $cost) => $this->makeOrder(number: $number, items: [
            $this->makeItem(name: 'Услуга по доработке', sku: null, sewingCost: $cost, isService: true)
        ], department: self::NO_RULES_DEPARTMENT);

        $first = $this->importer()->importNew($service('И0000000348', 150.0));
        $same = $this->importer()->importNew($service('И0000000349', 150.0));
        $other = $this->importer()->importNew($service('И0000000350', 200.0));

        $this->assertSame(0, $first->manualReviews()->count());
        $this->assertSame($first->items()->first()->product_id, $same->items()->first()->product_id);
        $this->assertNotSame($first->items()->first()->product_id, $other->items()->first()->product_id);
        $this->assertSame(150.0, $first->items()->first()->product->actualSewingCost->sewing_cost);
    }

    public function testOneTimeCostKeepsItsReasonsClosedOnUpdate(): void
    {
        $source = $this->makeOrder(items: [
            $this->makeItem(name: 'Услуги по пошиву', sku: 'УСЛ001', quantity: 1.0, sewingCost: null, isService: true)
        ]);

        $stored = $this->importer()->importNew($source);
        $stored->manualReviews()->delete();
        $stored->one_time_sewing_cost = 450.0;
        $stored->one_time_quantity = 30;
        $stored->save();

        $updated = $this->importer()->importChanged(
            $source,
            $stored->load('items.product.nomenclature', 'additionalWorks.product.nomenclature'),
            forcedByHead: true
        );

        $this->assertSame(0, $updated->manualReviews()->count());
        $this->assertSame(1, $updated->items()->count());
        $this->assertSame(450.0, $updated->one_time_sewing_cost);
    }

    public function testSewingOrderGetsInternalEmbroideryAndLogoOrders(): void
    {
        $parent = $this->importer()->importNew($this->sewingOrderWithWorks());

        $embroidery = ProductionOrder::where('order_number', 'И0000000348выш')->firstOrFail();
        $logo = ProductionOrder::where('order_number', 'И0000000348лог')->firstOrFail();

        $this->assertSame(0, $parent->manualReviews()->count());
        $this->assertSame($parent->id, $embroidery->parent_order_id);
        $this->assertSame('Участок вышивки', $embroidery->workshopSection->name);
        $this->assertSame(3589.0 * 12, $embroidery->work_amount);
        $this->assertSame(1, $embroidery->items()->count());
        $this->assertSame('Участок нанесения логотипов', $logo->workshopSection->name);
        $this->assertSame((30.0 + 20.0) * 12, $logo->work_amount);
        $this->assertSame(2, $logo->items()->count());
        $this->assertSame($parent->counterparty, $logo->counterparty);
        $this->assertSame(2026, $logo->order_year);
    }

    public function testParentWaitingForReviewHasNoInternalOrders(): void
    {
        $this->importer()->importNew($this->sewingOrderWithWorks(quantity: 12.5));

        $this->assertSame(0, ProductionOrder::whereNotNull('parent_order_id')->count());
    }

    public function testInternalOrderIsRemovedWhenItsWorksAreGone(): void
    {
        $parent = $this->importer()->importNew($this->sewingOrderWithWorks());

        $this->importer()->importChanged(
            $this->makeOrder(department: 'Цех ЧТЗ', items: [$this->makeItem(quantity: 12.0)]),
            $parent->load('items.product.nomenclature', 'additionalWorks.product.nomenclature')
        );

        $this->assertSame(0, ProductionOrder::whereNotNull('parent_order_id')->count());
    }

    public function testMovedInternalOrderKeepsItsSectionOnUpdate(): void
    {
        $parent = $this->importer()->importNew($this->sewingOrderWithWorks());

        $logo = ProductionOrder::where('order_number', 'И0000000348лог')->firstOrFail();
        $embroiderySection = WorkshopSection::query()->where('name', 'Участок вышивки')->firstOrFail();
        $logo->workshop_section_id = $embroiderySection->id;
        $logo->save();

        $this->importer()->importChanged(
            $this->sewingOrderWithWorks(quantity: 20.0),
            $parent->load('items.product.nomenclature', 'additionalWorks.product.nomenclature')
        );

        $logo->refresh();

        $this->assertSame($embroiderySection->id, $logo->workshop_section_id);
        $this->assertSame((30.0 + 20.0) * 20, $logo->work_amount);
    }

    public function testLogoDepartmentOrderHasNoInternalOrders(): void
    {
        $order = $this->sewingOrderWithWorks(department: DepartmentMap::LOGO_DEPARTMENT);

        $this->importer()->importNew($order);

        $this->assertSame(0, ProductionOrder::whereNotNull('parent_order_id')->count());
    }

    private function sewingOrderWithWorks(float $quantity = 12.0, string $department = 'Цех ЧТЗ'): SourceOrder
    {
        $work = fn (string $name, string $specification, ?float $cost, ?int $stitches) => new SourceOrderItem(
            nomenclatureName: $name,
            sku: null,
            characteristicName: null,
            quantity: $quantity,
            sewingCost: $cost,
            isService: true,
            specificationName: $specification,
            stitches: $stitches
        );

        return $this->makeOrder(
            department: $department,
            items: [$this->makeItem(name: 'Костюм рабочий', sku: 'КОС001', quantity: $quantity)],
            additionalWorks: [
                $work('Вышивка', 'Герб на груди', 2.0, 3589),
                $work('Нанесение логотипа', 'на спину', 30.0, null),
                $work('Нанесение логотипа', 'на рукав', 20.0, null)
            ]
        );
    }

    #[DataProvider('provideOrderTypes')]
    public function testOrderTypeIsSetOnImport(string $department, array $works, ?OrderType $expected): void
    {
        $work = fn (string $name) => new SourceOrderItem(
            nomenclatureName: $name,
            sku: null,
            characteristicName: null,
            quantity: 12.0,
            sewingCost: 30.0,
            isService: true,
            specificationName: 'Спецификация',
            stitches: 3589
        );

        $stored = $this->importer()->importNew($this->makeOrder(
            department: $department,
            items: [$this->makeItem()],
            additionalWorks: array_map($work, $works)
        ));

        $this->assertSame($expected, $stored->order_type);
    }

    public static function provideOrderTypes(): array
    {
        $logo = DepartmentMap::LOGO_DEPARTMENT;

        return [
            'пошивной цех — спецодежда' => ['Цех ЧТЗ', [], OrderType::Workwear],
            'нераспознанное подразделение — тоже пошив' => ['Резерв', [], OrderType::Workwear],
            'вышивка' => [$logo, ['Вышивка'], OrderType::Embroidery],
            'логотип' => [$logo, ['Нанесение логотипа'], OrderType::Logo],
            'не распознано — не определён' => [$logo, [], null],
        ];
    }

    public function testInternalOrdersGetTheirTypes(): void
    {
        $this->importer()->importNew($this->sewingOrderWithWorks());

        $this->assertSame(
            OrderType::Embroidery,
            ProductionOrder::where('order_number', 'И0000000348выш')->value('order_type')
        );
        $this->assertSame(
            OrderType::Logo,
            ProductionOrder::where('order_number', 'И0000000348лог')->value('order_type')
        );
    }

    public function testUnknownDepartmentGoesToDistribution(): void
    {
        $order = $this->makeOrder(
            department: 'Магазин на Кировке',
            items: [$this->makeItem()]
        );

        $stored = $this->importer()->importNew($order);

        $this->assertSame('Распределение', $stored->workshopSection->name);
    }

    public function testLogoOrderWithoutTablePartsGoesToDistribution(): void
    {
        $order = $this->makeOrder(department: DepartmentMap::LOGO_DEPARTMENT);

        $stored = $this->importer()->importNew($order);

        $this->assertSame('Распределение', $stored->workshopSection->name);
        $this->assertSame(
            ManualReviewReason::EmptyTableParts,
            $stored->manualReviews()->first()->reason
        );
    }

    public function testManagerIsFoundByOneCBinding(): void
    {
        $user = User::factory()->create();
        $user->user_binding_user_1c = self::RESPONSIBLE_GUID;
        $user->save();

        $stored = $this->importer()->importNew($this->makeOrder(items: [$this->makeItem()]));

        $this->assertSame($user->id, $stored->manager_id);
    }

    /** Решение пользователя 2026-09-27: ответственного, которого в ПП нет, импорт заводит сам. */
    public function testUnknownResponsibleBecomesAManager(): void
    {
        $this->seed(RoleSeeder::class);

        $stored = $this->importer()->importNew(
            $this->makeOrder(items: [$this->makeItem()], responsibleName: 'Лазурина Т.В.')
        );

        $manager = $stored->manager;
        $this->assertNotNull($manager);
        $this->assertSame('Лазурина Т.В.', $manager->name);
        $this->assertSame('lazurina', $manager->login);
        $this->assertSame(self::RESPONSIBLE_GUID, $manager->user_binding_user_1c);
        $this->assertSame(RoleCode::Manager, $manager->role->code);
        $this->assertNull($manager->email);

        // Второй заказ того же ответственного — тот же пользователь.
        $again = $this->importer()->importNew($this->makeOrder(
            number: 'И0000000349',
            items: [$this->makeItem()],
            responsibleName: 'Лазурина Т.В.'
        ));

        $this->assertSame($manager->id, $again->manager_id);
        $this->assertSame(1, User::where('user_binding_user_1c', self::RESPONSIBLE_GUID)->count());
    }

    public function testNobodyInOneCLeavesManagerEmpty(): void
    {
        $stored = $this->importer()->importNew(
            $this->makeOrder(items: [$this->makeItem()], responsibleName: '<Не указан>')
        );

        $this->assertNull($stored->manager_id);
        $this->assertSame(0, User::query()->count());
    }

    public function testNothingIsStoredWhenOrderNumberIsAlreadyTaken(): void
    {
        $this->importer()->importNew($this->makeOrder(items: [$this->makeItem()]));

        $duplicate = $this->makeOrder(items: [
            $this->makeItem(name: 'Шапка флисовая', sku: 'ШАП001')
        ]);

        try {
            $this->importer()->importNew($duplicate);
            $this->fail('Повторный номер заказа должен отбиваться базой');
        } catch (UniqueConstraintViolationException) {
            $this->assertSame(1, ProductionOrder::query()->count());
            $this->assertSame(0, Nomenclature::where('name', 'Шапка флисовая')->count());
        }
    }

    public function testUpdateRewritesItemsAndSection(): void
    {
        $stored = $this->importer()->importNew($this->makeOrder(items: [$this->makeItem()]));

        $moved = WorkshopSection::query()->where('name', 'Участок вышивки')->first();
        $stored->workshop_section_id = $moved->id;
        $stored->save();

        $updated = $this->importer()->importChanged(
            $this->makeOrder(department: 'Цех АМЗ', items: [$this->makeItem(quantity: 30.0)]),
            $stored->load('items.product.nomenclature', 'additionalWorks.product.nomenclature')
        );

        $this->assertSame(30, $updated->items()->sum('quantity'));
        $this->assertSame('Поток пошива спецодежды', $updated->workshopSection->name);
    }

    public function testUpdateRecountsReviewReasons(): void
    {
        $stored = $this->importer()->importNew($this->makeOrder(items: [
            $this->makeItem(name: 'Шапка флисовая', sku: 'ШАП001', sewingCost: null)
        ]));

        $this->assertSame(1, $stored->manualReviews()->count());

        $updated = $this->importer()->importChanged(
            $this->makeOrder(items: [
                $this->makeItem(name: 'Шапка флисовая', sku: 'ШАП001', sewingCost: 450.0)
            ]),
            $stored->load('items.product.nomenclature', 'additionalWorks.product.nomenclature')
        );

        $this->assertSame(0, $updated->manualReviews()->count());
        $this->assertSame(1, $updated->items()->count());
    }

    /** Этап 4: заказ из плана, изменённый в 1С, помечается и ждёт НПР. */
    public function testOrderInPlanIsMarkedInsteadOfUpdated(): void
    {
        $stored = $this->importer()->importNew($this->makeOrder(items: [$this->makeItem()]));
        $this->startSewing($stored);

        $result = $this->importer()->importChanged(
            $this->makeOrder(items: [$this->makeItem(quantity: 30.0)]),
            $stored->load('items.product.nomenclature', 'additionalWorks.product.nomenclature')
        );

        $this->assertSame(12, $result->items()->sum('quantity'));
        $this->assertSame(0, $result->manualReviews()->count());
        $this->assertNotNull($result->onec_changed_at);
        $this->assertStringContainsString('количество 12 → 30', $result->onec_changes);
    }

    public function testHeadCanForceTheUpdateOfAnOrderInPlan(): void
    {
        $stored = $this->importer()->importNew($this->makeOrder(items: [$this->makeItem()]));
        $this->startSewing($stored);

        $result = $this->importer()->importChanged(
            $this->makeOrder(items: [$this->makeItem(quantity: 30.0)]),
            $stored->load('items.product.nomenclature', 'additionalWorks.product.nomenclature'),
            forcedByHead: true
        );

        $this->assertSame(30, $result->items()->sum('quantity'));
        $this->assertSame(0, $result->manualReviews()->count());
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

    private function importer(): ProductionOrderImporter
    {
        return app(ProductionOrderImporter::class);
    }

    /**
     * @param  SourceOrderItem[]  $items
     * @param  SourceOrderItem[]  $additionalWorks
     */
    private function makeOrder(
        string $number = 'И0000000348',
        string $department = 'Цех Ленинский',
        array $items = [],
        array $additionalWorks = [],
        string $responsibleName = 'Петров'
    ): SourceOrder {
        return new SourceOrder(
            orderNumber: $number,
            orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-09-01 10:15:00'),
            department: $department,
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: CarbonImmutable::parse('2026-10-15'),
            approvedBySalesHead: true, approvedBySalesHeadAt: CarbonImmutable::parse('2026-09-02'),
            responsibleGuid: self::RESPONSIBLE_GUID,
            responsibleName: $responsibleName,
            items: $items,
            additionalWorks: $additionalWorks
        );
    }

    private function makeItem(
        string $name = 'Китель парадный «Кадет» р.44/164',
        ?string $sku = 'КУР319',
        float $quantity = 12.0,
        ?float $sewingCost = 630.0,
        ?string $specificationName = null,
        ?string $specificationGuid = null,
        bool $isService = false,
        ?int $stitches = null
    ): SourceOrderItem {
        return new SourceOrderItem(
            nomenclatureName: $name,
            sku: $sku,
            characteristicName: 'тёмно-синий/красный',
            quantity: $quantity,
            sewingCost: $sewingCost,
            isService: $isService,
            specificationName: $specificationName,
            specificationGuid: $specificationGuid,
            stitches: $stitches
        );
    }
}
