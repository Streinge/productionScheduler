<?php

namespace Tests\Feature;

use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use App\Support\OneC\DepartmentWriteBack;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class DepartmentWriteBackTest extends TestCase
{
    use RefreshDatabase;

    private DepartmentWriteBack $writeBack;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
        $this->writeBack = app(DepartmentWriteBack::class);
    }

    public function testSameDepartmentIsNotWritten(): void
    {
        $this->assertNull($this->writeBack->valueFor(
            $this->section('Цех ЧТЗ', 'Основной цех'),
            'Цех ЧТЗ',
            ['Костюм рабочий']
        ));
    }

    public function testMovedOrderGetsDepartmentOfNewSection(): void
    {
        $this->assertSame('Цех ЧТЗ', $this->writeBack->valueFor(
            $this->section('Цех ЧТЗ', 'Основной цех'),
            'Цех Ленинский',
            ['Костюм рабочий']
        ));
    }

    public function testKnitwearOfTwoWorkshopsIsToldApart(): void
    {
        // Одноимённые участки в разных цехах: ключ — цех и участок вместе.
        $this->assertSame('Цех Коркино', $this->writeBack->valueFor(
            $this->section('Цех Коркино', 'Участок пошива трикотажных изделий'),
            'Трикотаж АМЗ',
            ['Футболка']
        ));
    }

    public function testServiceFromLogosStaysOnLogoSection(): void
    {
        $this->assertNull($this->writeBack->valueFor(
            $this->section('Цех Ленинский', 'Участок нанесения логотипов'),
            DepartmentMap::LOGO_DEPARTMENT,
            ['Услуги по пошиву']
        ));
    }

    public function testOrderMovedToMainLeninGetsLeninWorkshop(): void
    {
        $this->assertSame('Цех Ленинский', $this->writeBack->valueFor(
            $this->section('Цех Ленинский', 'Основной цех'),
            'Распределение',
            ['Китель парадный']
        ));
    }

    public function testLeninOrderMovedToParadeIsNotWritten(): void
    {
        $this->assertNull($this->writeBack->valueFor(
            $this->section('Цех Ленинский', 'Участок пошива парадной формы'),
            'Цех Ленинский',
            ['Китель парадный']
        ));
    }

    public function testOrderMovedToExtraSectionsGetsItsWorkshop(): void
    {
        foreach (DepartmentMap::EXTRA_SEWING as $department => $targets) {
            foreach ($targets as [$workshop, $name]) {
                $this->assertSame($department, $this->writeBack->valueFor(
                    $this->section($workshop, $name),
                    'Цех ЧТЗ',
                    ['Шапка флисовая']
                ));
            }
        }
    }

    public function testKorkinoOrderMovedToItsFlowIsNotWritten(): void
    {
        $this->assertNull($this->writeBack->valueFor(
            $this->section('Цех Коркино', 'Поток пошива спецодежды'),
            'Цех Коркино',
            ['Костюм рабочий']
        ));
    }

    public function testEmbroideryAndLogosShareOneDepartment(): void
    {
        $this->assertSame(DepartmentMap::LOGO_DEPARTMENT, $this->writeBack->valueFor(
            $this->section('Цех Ленинский', 'Участок вышивки'),
            'Распределение',
            ['Вышивка']
        ));

        // Вышивку перенесли на логотипы: значение в 1С то же самое, писать
        // нечего — различить их в 1С нельзя.
        $this->assertNull($this->writeBack->valueFor(
            $this->section('Цех Ленинский', 'Участок нанесения логотипов'),
            DepartmentMap::LOGO_DEPARTMENT,
            ['Вышивка']
        ));
    }

    public function testReserveStaysInDistribution(): void
    {
        // «Резерв» и так ведёт в «Распределение»: ткань под заказ
        // зарезервирована, затирать это значение нельзя.
        $this->assertNull($this->writeBack->valueFor(
            (new DepartmentMap())->distributionSection(),
            'Резерв',
            ['Костюм']
        ));
    }

    public function testOrderReturnedToDistributionGetsDistribution(): void
    {
        $this->assertSame('Распределение', $this->writeBack->valueFor(
            (new DepartmentMap())->distributionSection(),
            'Цех АМЗ',
            ['Костюм']
        ));
    }

    public function testNonPlannedSectionHasNoDepartment(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->writeBack->canonical($this->section('Цех Ленинский', 'Раскройный участок №1'));
    }

    private function section(string $workshop, string $name): WorkshopSection
    {
        return WorkshopSection::query()
            ->where('name', $name)
            ->whereHas('workshop', fn ($query) => $query->where('name', $workshop))
            ->firstOrFail();
    }
}
