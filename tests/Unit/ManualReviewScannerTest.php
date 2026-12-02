<?php

namespace Tests\Unit;

use App\Enums\ManualReviewReason;
use App\Support\DepartmentMap;
use App\Support\Import\ManualReviewScanner;
use App\Support\Import\SourceOrder;
use App\Support\Import\SourceOrderItem;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ManualReviewScannerTest extends TestCase
{
    private const NO_RULES_DEPARTMENT = 'Резерв';

    protected function setUp(): void
    {
        parent::setUp();

        config(['plan.logo_section_enabled' => true]);
    }

    public function testCleanOrderHasNoFindings(): void
    {
        $order = $this->makeOrder(items: [$this->makeItem()]);

        $this->assertSame([], $this->scan($order));
    }

    public function testMissingSkuInAdditionalWorkNamesTheWorkInsteadOfProducts(): void
    {
        $order = $this->makeOrder(
            items: [$this->makeItem(sku: 'TEST752/1 (TEST79a/10)')],
            additionalWorks: [$this->makeItem(name: 'Дополнительная обработка', sku: null)]
        );
        $findings = $this->scan($order);
        $reasons = array_map(fn ($finding) => $finding->reason, $findings);
        $this->assertNotContains(ManualReviewReason::MissingSku, $reasons);
        $this->assertContains(ManualReviewReason::AdditionalWorkMissingSku, $reasons);
        $finding = array_values(array_filter($findings, fn ($row) => $row->reason === ManualReviewReason::AdditionalWorkMissingSku))[0];
        $this->assertSame('Дополнительная обработка', $finding->details);
        $this->assertSame('У дополнительной работы нет артикула', $finding->reason->label());
    }

    public function testMissingSkusInBothTablesHaveSeparateReasons(): void
    {
        $findings = $this->scan($this->makeOrder(
            items: [$this->makeItem(name: 'Костюм', sku: null)],
            additionalWorks: [$this->makeItem(name: 'Дополнительная обработка', sku: null)]
        ));
        $details = [];
        foreach ($findings as $finding) {
            $details[$finding->reason->value] = $finding->details;
        }
        $this->assertSame('Костюм', $details['missingSku']);
        $this->assertSame('Дополнительная обработка', $details['additionalWorkMissingSku']);
    }

    public function testOrderWithoutBothTablePartsIsSentToReview(): void
    {
        $findings = $this->scan($this->makeOrder());

        $this->assertCount(1, $findings);
        $this->assertSame(ManualReviewReason::EmptyTableParts, $findings[0]->reason);
        $this->assertNull($findings[0]->details);
    }

    public function testOrderWithoutProductsIsSentToReview(): void
    {
        $order = $this->makeOrder(additionalWorks: [
            $this->makeItem(name: 'Вышивка', sku: 'ВЫШ001')
        ], department: self::NO_RULES_DEPARTMENT);

        $findings = $this->scan($order);

        $this->assertCount(1, $findings);
        $this->assertSame(ManualReviewReason::NoProducts, $findings[0]->reason);
        $this->assertSame('Вышивка', $findings[0]->details);
    }

    public function testFractionalQuantityIsReported(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(name: 'Китель парадный «Кадет»', quantity: 3.5)
        ]);

        $findings = $this->scan($order);

        $this->assertSame(ManualReviewReason::FractionalQuantity, $findings[0]->reason);
        $this->assertStringContainsString('Китель парадный «Кадет»', $findings[0]->details);
        $this->assertStringContainsString('3.5', $findings[0]->details);
    }

    public function testProductWithoutSkuIsReportedAsMissingSku(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(name: 'Шапка флисовая', sku: null)
        ]);

        $findings = $this->scan($order);

        $this->assertCount(1, $findings);
        $this->assertSame(ManualReviewReason::MissingSku, $findings[0]->reason);
        $this->assertSame('Шапка флисовая', $findings[0]->details);
    }

    public function testServiceWithoutSkuIsReportedSeparately(): void
    {
        $order = $this->makeOrder(
            items: [$this->makeItem(name: 'Китель парадный «Кадет»')],
            additionalWorks: [$this->makeItem(name: 'Нанесение логотипа', sku: null, sewingCost: null, isService: true)],
            department: self::NO_RULES_DEPARTMENT
        );

        $findings = $this->scan($order);

        $this->assertCount(1, $findings);
        $this->assertSame(ManualReviewReason::ServiceWithoutSku, $findings[0]->reason);
        $this->assertSame('Нанесение логотипа', $findings[0]->details);
    }

    public function testProductWithoutPriceIsReported(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(name: 'Костюм «Кадет» р.48/164', sewingCost: null)
        ]);

        $findings = $this->scan($order);

        $this->assertSame(ManualReviewReason::MissingPrice, $findings[0]->reason);
        $this->assertSame('Костюм «Кадет» р.48/164', $findings[0]->details);
    }

    public function testServiceWithoutSkuButWithPriceIsFine(): void
    {
        $order = $this->makeOrder(
            items: [$this->makeItem()],
            additionalWorks: [$this->makeItem(name: 'Нанесение логотипа', sku: null, sewingCost: 8.06, isService: true)],
            department: self::NO_RULES_DEPARTMENT
        );

        $this->assertSame([], $this->scan($order));
    }

    public function testAdditionalWorkWithoutPriceIsNotReported(): void
    {
        $order = $this->makeOrder(
            items: [$this->makeItem()],
            additionalWorks: [$this->makeItem(name: 'Вышивка', sku: 'ВЫШ001', sewingCost: null)],
            department: self::NO_RULES_DEPARTMENT
        );

        $this->assertSame([], $this->scan($order));
    }

    public function testSeveralProblemsAreReportedAtOnce(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(name: 'Шапка флисовая', sku: null, quantity: 3.5, sewingCost: null)
        ]);

        $reasons = array_map(fn ($finding) => $finding->reason, $this->scan($order));

        $this->assertSame(
            [
                ManualReviewReason::FractionalQuantity,
                ManualReviewReason::MissingSku,
                ManualReviewReason::MissingPrice
            ],
            $reasons
        );
    }

    public function testSameNameIsNotRepeatedInDetails(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(name: 'Услуги по пошиву', sku: null),
            $this->makeItem(name: 'Услуги по пошиву', sku: null)
        ]);

        $findings = $this->scan($order);

        $this->assertSame('Услуги по пошиву', $findings[0]->details);
    }

    /**
     * @return \App\Support\Import\ManualReviewFinding[]
     */
    #[DataProvider('provideClearLogoOrders')]
    public function testClearLogoOrderHasNoFindings(array $items, array $works): void
    {
        $order = $this->makeOrder($items, $works, DepartmentMap::LOGO_DEPARTMENT);

        $this->assertSame([], $this->scan($order));
    }

    public static function provideClearLogoOrders(): array
    {
        return [
            'вышивка на шевроне' => [
                [self::product('Шеврон ООО ЧОП «Волк-Н»')],
                [self::work('Вышивка', 'Волк на рукав', stitches: 4643)]
            ],
            'вышивка на изделии' => [
                [self::product('Фартук поварской')],
                [self::work('Услуга вышивки', 'Логотип кафе', stitches: 3589)]
            ],
            'логотип на изделии' => [
                [self::product('Костюм рабочий')],
                [self::work('Нанесение логотипа', 'Молния 3х4 белый')]
            ],
            'вышивка в обеих частях' => [
                [self::work('Вышивка', 'МЧС России', stitches: 3749)],
                [self::work('Вышивка', 'МЧС России', stitches: 3749)]
            ],
            'шеврон со стежками и разные вышивки' => [
                [self::product('Шеврон «Ароматный мир»', 'С рамкой', stitches: 6540), self::work('Вышивка', 'Рамка', stitches: 1897)],
                [self::work('Вышивка', 'Без рамки', stitches: 4643)]
            ],
            'только доп. работы' => [
                [],
                [self::work('Вышивка', 'Термирра', stitches: 3139)]
            ],
            'этикетка со спецификацией' => [
                [self::product('Термоэтикетка маркировка', 'Этикетка 3х5')],
                []
            ],
        ];
    }

    #[DataProvider('provideUnclearLogoOrders')]
    public function testUnclearLogoOrderGoesToReview(array $items, array $works, string $details): void
    {
        $order = $this->makeOrder($items, $works, DepartmentMap::LOGO_DEPARTMENT);

        $findings = $this->scan($order);

        $this->assertCount(1, $findings);
        $this->assertSame(ManualReviewReason::LogoWorkUnclear, $findings[0]->reason);
        $this->assertSame($details, $findings[0]->details);
    }

    public static function provideUnclearLogoOrders(): array
    {
        return [
            'вышивка без спецификации' => [
                [self::product('Шеврон')],
                [self::work('Вышивка')],
                'Вышивка — нет спецификации'
            ],
            'логотип без спецификации' => [
                [self::product('Костюм рабочий')],
                [self::work('Нанесение логотипа')],
                'Нанесение логотипа — нет спецификации'
            ],
            'этикетка без спецификации' => [
                [self::product('Этикетка большая')],
                [],
                'Этикетка большая — нет спецификации'
            ],
            'непонятная доп. работа' => [
                [self::product('Костюм рабочий')],
                [self::work('Нанесение логотипа', 'Молния'), self::work('Услуги по пошиву', 'Подшив')],
                'Услуги по пошиву — непонятная работа'
            ],
            'шеврон без работы вышивки' => [
                [self::product('Шеврон на велкро')],
                [],
                'нет вышивки или логотипа со спецификацией'
            ],
            'изделие без работ' => [
                [self::product('Костюм рабочий')],
                [],
                'нет вышивки или логотипа со спецификацией'
            ],
            'шеврон с логотипом' => [
                [self::product('Шеврон')],
                [self::work('Нанесение логотипа', 'Молния')],
                'шеврон с логотипом — у логотипов шевронов не бывает'
            ],
            'вышивка и логотип сразу' => [
                [self::product('Костюм рабочий')],
                [self::work('Вышивка', 'Герб', stitches: 3589), self::work('Нанесение логотипа', 'Молния')],
                'в одном заказе и вышивка, и логотип'
            ],
            'вышивка в «Продукции» без стежков' => [
                [self::work('Вышивка', 'Герб')],
                [],
                'Вышивка — в спецификации нет числа стежков'
            ],
            'шеврон без стежков и без вышивки в доп. работах' => [
                [self::product('Шеврон «ЧК»', 'Шеврон «ЧК»')],
                [],
                'нет вышивки или логотипа со спецификацией'
            ],
        ];
    }

    #[DataProvider('provideSewingDepartments')]
    public function testSewingServicesAndUnclearWorksGoToReview(string $department): void
    {
        $order = $this->makeOrder(
            items: [$this->makeItem(), $this->makeItem(name: 'Услуги по пошиву', sku: 'УСЛ001', isService: true)],
            additionalWorks: [$this->makeItem(name: 'Вышивка', sku: 'ВЫШ001')],
            department: $department
        );

        $findings = $this->scan($order);

        $this->assertCount(2, $findings);
        $this->assertSame(ManualReviewReason::SewingWithExtraWorks, $findings[0]->reason);
        $this->assertSame('Услуги по пошиву', $findings[0]->details);
        $this->assertSame(ManualReviewReason::ExtraWorkUnclear, $findings[1]->reason);
        $this->assertSame('Вышивка — нет спецификации', $findings[1]->details);
    }

    public function testSewingOrderWithCountableWorksIsFine(): void
    {
        $order = $this->makeOrder(
            items: [self::product('Костюм рабочий')],
            additionalWorks: [
                self::work('Вышивка', 'Герб на груди', stitches: 3589),
                self::work('Нанесение логотипа', 'Молния на спину')
            ],
            department: 'Цех ЧТЗ'
        );

        $this->assertSame([], $this->scan($order));
    }

    #[DataProvider('provideUncountableWorks')]
    public function testUncountableWorkOfSewingOrderGoesToReview(SourceOrderItem $work, string $details): void
    {
        $order = $this->makeOrder(
            items: [self::product('Костюм рабочий')],
            additionalWorks: [$work],
            department: 'Цех АМЗ'
        );

        $findings = $this->scan($order);

        $this->assertCount(1, $findings);
        $this->assertSame(ManualReviewReason::ExtraWorkUnclear, $findings[0]->reason);
        $this->assertSame($details, $findings[0]->details);
    }

    public static function provideUncountableWorks(): array
    {
        return [
            'вышивка без стежков' => [
                self::work('Вышивка', 'Герб'),
                'Вышивка — в спецификации нет числа стежков'
            ],
            'логотип без цены' => [
                self::work('Нанесение логотипа', 'Молния', cost: null),
                'Нанесение логотипа — нет цены'
            ],
            'непонятная работа' => [
                self::work('Упаковка подарочная', 'Коробка'),
                'Упаковка подарочная — непонятная работа'
            ],
        ];
    }

    public static function provideSewingDepartments(): array
    {
        $departments = array_keys(DepartmentMap::MAP);

        return array_combine($departments, array_map(fn (string $department) => [$department], $departments));
    }

    public function testSewingOrderWithoutExtraWorksIsFine(): void
    {
        $this->assertSame([], $this->scan($this->makeOrder(items: [$this->makeItem()], department: 'Цех ЧТЗ')));
    }

    /**
     * И0000000753: одна вышивка в пошивном подразделении — подразделение
     * правят в 1С (решение пользователя 2026-10-02).
     */
    #[DataProvider('provideSewingDepartments')]
    public function testEmbroideryOnlyInSewingDepartmentGoesToReview(string $department): void
    {
        $order = $this->makeOrder(
            items: [],
            additionalWorks: [
                self::work('Вышивка', 'outlaw', stitches: 5064),
                self::work('Вышивка', 'culture', stitches: 4624)
            ],
            department: $department
        );

        $reasons = array_map(fn ($finding) => $finding->reason, $this->scan($order));

        $this->assertSame([ManualReviewReason::EmbroideryInSewingDepartment], $reasons);
    }

    /**
     * И0000000706: вышивка и логотип в «Продукции» пошивного заказа — не
     * пошив. Вышивка уходит в «…выш», логотип при выключенном участке не
     * планируется: ни цена, ни артикул им не нужны.
     */
    public function testEmbroideryAndIgnoredLogoInProductsOfSewingOrderAreFine(): void
    {
        config(['plan.logo_section_enabled' => false]);

        $logo = self::work('Нанесение логотипа', 'логотип Мерчендайзер', cost: null);
        $embroidery = self::work('Вышивка', 'Спар 90*20', stitches: 3468);

        $order = $this->makeOrder(
            items: [self::product('Манишка для мерчендайзеров'), $logo, $embroidery],
            additionalWorks: [$embroidery, $logo],
            department: 'Цех Ленинский'
        );

        $this->assertSame([], $this->scan($order));
    }

    private static function product(string $name, ?string $specification = null, ?int $stitches = null): SourceOrderItem
    {
        return new SourceOrderItem(
            nomenclatureName: $name,
            sku: 'ИЗД001',
            characteristicName: 'Базовая',
            quantity: 10.0,
            sewingCost: 100.0,
            specificationName: $specification,
            stitches: $stitches
        );
    }

    private static function work(
        string $name,
        ?string $specification = null,
        ?float $cost = 2.0,
        ?int $stitches = null
    ): SourceOrderItem {
        return new SourceOrderItem(
            nomenclatureName: $name,
            sku: 'РАБ001',
            characteristicName: null,
            quantity: 10.0,
            sewingCost: $cost,
            isService: true,
            specificationName: $specification,
            stitches: $stitches
        );
    }

    private function scan(SourceOrder $order): array
    {
        return (new ManualReviewScanner())->scan($order);
    }

    /**
     * @param  SourceOrderItem[]  $items
     * @param  SourceOrderItem[]  $additionalWorks
     */
    private function makeOrder(
        array $items = [],
        array $additionalWorks = [],
        string $department = 'Цех Ленинский'
    ): SourceOrder {
        return new SourceOrder(
            orderNumber: 'И0000000348',
            orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-09-01 10:15:00'),
            department: $department,
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: null,
            approvedBySalesHead: true, approvedBySalesHeadAt: null,
            responsibleGuid: null,
            responsibleName: null,
            items: $items,
            additionalWorks: $additionalWorks
        );
    }

    /**
     * Сторож замены словаря на реквизит 1С.
     *
     * «Флизелин для вышивки» и «Шелкотрансфер» — материалы, а «Куртка зимняя
     * индивидуальный пошив» — изделие с артикулом; прежний разбор по словам
     * («вышивк», «пошив») считал их услугами и предлагал НПР выдать им артикул
     * услуги. Признак берётся только из реквизита «Услуга» номенклатуры.
     */
    public function testMaterialNamedAfterServiceIsNotTakenForService(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(name: 'Флизелин для вышивки', sku: null, isService: false)
        ]);

        $findings = $this->scan($order);

        $this->assertCount(1, $findings);
        $this->assertSame(ManualReviewReason::MissingSku, $findings[0]->reason);
    }

    public function testOneProductInManySizesIsFine(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(name: 'Костюм женский ОПЗлО', sku: 'КОС934',
                characteristic: 'р.40-42/146-152, василек/голубой/красный'),
            $this->makeItem(name: 'Костюм женский ОПЗлО', sku: 'КОС934',
                characteristic: 'р.64-66/170-176, василек/голубой/красный')
        ]);

        $this->assertSame([], $this->scan($order));
    }

    public function testDifferentSkusInOneOrderGoToReview(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(name: 'Китель парадный «Кадет»', sku: 'КУР319'),
            $this->makeItem(name: 'Галстук Кадет', sku: 'ГАЛ009')
        ]);

        $findings = $this->scan($order);

        $this->assertCount(1, $findings);
        $this->assertSame(ManualReviewReason::MixedProducts, $findings[0]->reason);
        $this->assertStringContainsString('КУР319', $findings[0]->details);
    }

    /**
     * Разные цвета одного артикула — один заказ (решение 2026-10-05).
     */
    public function testDifferentColoursOfOneSkuAreNotMixed(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(sku: 'КОС934', characteristic: 'р.44-46/158-164, василек'),
            $this->makeItem(sku: 'КОС934', characteristic: 'р.44-46/158-164, черный')
        ]);

        $this->assertSame([], $this->scan($order));
    }

    /**
     * «Нанесение логотипа» кладут строкой в «Продукцию» рядом с костюмами —
     * это сопутствующая работа, а не второе изделие.
     */
    public function testServiceInProductsDoesNotMakeOrderMixed(): void
    {
        $order = $this->makeOrder(items: [
            $this->makeItem(sku: 'КОС934', characteristic: 'р.44-46/158-164, василек'),
            $this->makeItem(name: 'Нанесение логотипа', sku: null,
                characteristic: null, isService: true)
        ]);

        $reasons = array_map(fn ($finding) => $finding->reason, $this->scan($order));

        $this->assertNotContains(ManualReviewReason::MixedProducts, $reasons);
    }

    private function makeItem(
        string $name = 'Китель парадный «Кадет»',
        ?string $sku = 'КУР319',
        float $quantity = 12.0,
        ?float $sewingCost = 630.0,
        bool $isService = false,
        ?string $characteristic = 'тёмно-синий/красный'
    ): SourceOrderItem {
        return new SourceOrderItem(
            nomenclatureName: $name,
            sku: $sku,
            characteristicName: $characteristic,
            quantity: $quantity,
            sewingCost: $sewingCost,
            isService: $isService
        );
    }
}
