<?php

namespace Tests\Feature;

use App\Support\DepartmentMap;
use App\Support\Exceptions\UnknownWorkshopSectionException;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DepartmentMapTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('provideDepartments')]
    public function testResolve(string $department, array $workNames, string $workshop, string $section): void
    {
        config(['plan.logo_section_enabled' => true]);
        $this->seed(WorkshopSeeder::class);

        $resolved = (new DepartmentMap())->resolve($department, $workNames);

        $this->assertSame($workshop, $resolved->workshop->name);
        $this->assertSame($section, $resolved->name);
    }

    public static function provideDepartments(): array
    {
        $logo = DepartmentMap::LOGO_DEPARTMENT;

        return [
            "цех приходит как есть" => [
                "Цех Ленинский", [], "Цех Ленинский", "Основной цех"
            ],
            "трикотаж АМЗ — это участок внутри цеха АМЗ" => [
                "Трикотаж АМЗ", [], "Цех АМЗ", "Участок пошива трикотажных изделий"
            ],
            "Коркино ведёт на участок с тем же названием, но в своём цехе" => [
                "Цех Коркино", [], "Цех Коркино", "Участок пошива трикотажных изделий"
            ],
            "резерв — то же, что распределение" => [
                "Резерв", [], "Распределение", "Распределение"
            ],
            "закрытый цех уходит в распределение" => [
                "Цех Чайковского", [], "Распределение", "Распределение"
            ],
            "розничная точка из справочника подразделений тоже" => [
                "г. Коркино, ул. Терешковой, д. 5", [], "Распределение", "Распределение"
            ],
            "логотипы: слово «вышивка» ведёт на вышивку" => [
                $logo, ["Вышивка"], "Цех Ленинский", "Участок вышивки"
            ],
            "логотипы: шеврон — это тоже вышивка" => [
                $logo, ["Шеврон ООО ЧОП «Волк-Н»"], "Цех Ленинский", "Участок вышивки"
            ],
            "логотипы: вышивка выигрывает у услуг" => [
                $logo, ["Шеврон именной", "Услуги по пошиву"], "Цех Ленинский", "Участок вышивки"
            ],
            "логотипы: «услуга вышивки» — это вышивка" => [
                $logo, ["Услуга вышивки"], "Цех Ленинский", "Участок вышивки"
            ],
            "логотипы: слово «логотип» ведёт на логотипы" => [
                $logo, ["Нанесение логотипа"], "Цех Ленинский", "Участок нанесения логотипов"
            ],
            "логотипы: печать этикеток попадает на логотипы" => [
                $logo, ["Термоэтикетка маркировка"], "Цех Ленинский", "Участок нанесения логотипов"
            ],
            "логотипы: регистр не важен" => [
                $logo, ["ВЫШИВКА"], "Цех Ленинский", "Участок вышивки"
            ],
            "логотипы: слово ищется в любой из строк" => [
                $logo, ["Термоэтикетка", "Вышивка"], "Цех Ленинский", "Участок вышивки"
            ],
        ];
    }

    public function testOrderWithoutWorkNamesGoesToManualHandling(): void
    {
        $this->seed(WorkshopSeeder::class);

        $resolved = (new DepartmentMap())->resolve(DepartmentMap::LOGO_DEPARTMENT, []);

        $this->assertNull($resolved);
    }

    public function testLogoOrderWithoutEmbroideryOrLogoWordsIsNotRouted(): void
    {
        $this->seed(WorkshopSeeder::class);

        $resolved = (new DepartmentMap())->resolve(DepartmentMap::LOGO_DEPARTMENT, ["Услуга по доработке"]);

        $this->assertNull($resolved);
    }

    public function testWorkingSectionsDoNotIncludeDistribution(): void
    {
        $this->seed(WorkshopSeeder::class);

        $sections = (new DepartmentMap())->workingSections();

        $this->assertCount(10, $sections);
        $this->assertNotContains("Распределение", $sections->pluck("name")->all());
    }

    public function testLeninWorkingSectionsGoInPlanOrder(): void
    {
        $this->seed(WorkshopSeeder::class);

        $lenin = (new DepartmentMap())->workingSections()
            ->filter(fn ($section) => $section->workshop->name === "Цех Ленинский")
            ->pluck("short_name")
            ->values()
            ->all();

        $this->assertSame(["Пошив", "Медицина", "Вышивка", "Шапки", "Парадка"], $lenin);
    }

    public function testExtraSectionsAreSewingOnes(): void
    {
        $this->seed(WorkshopSeeder::class);

        $sewing = (new DepartmentMap())->sewingSections()
            ->map(fn ($section) => $section->workshop->name . "|" . $section->short_name)
            ->all();

        $this->assertCount(9, $sewing);
        $this->assertContains("Цех Ленинский|Медицина", $sewing);
        $this->assertContains("Цех Ленинский|Парадка", $sewing);
        $this->assertContains("Цех Ленинский|Шапки", $sewing);
        $this->assertContains("Цех Коркино|Поток", $sewing);
    }

    public function testKorkinoWorkingSectionsGoInPlanOrder(): void
    {
        $this->seed(WorkshopSeeder::class);

        $korkino = (new DepartmentMap())->workingSections()
            ->filter(fn ($section) => $section->workshop->name === "Цех Коркино")
            ->pluck("short_name")
            ->values()
            ->all();

        $this->assertSame(["Трикотаж", "Поток"], $korkino);
    }

    public function testImportStillPutsOrdersOnMainSections(): void
    {
        $this->seed(WorkshopSeeder::class);

        $map = new DepartmentMap();

        $this->assertSame("Основной цех", $map->resolve("Цех Ленинский")->name);
        $this->assertSame("Участок пошива трикотажных изделий", $map->resolve("Цех Коркино")->name);
    }

    public function testDistributionSectionIsTheFallbackOne(): void
    {
        $this->seed(WorkshopSeeder::class);

        $map = new DepartmentMap();

        $this->assertTrue(
            $map->distributionSection()->is($map->resolve("Резерв"))
        );
    }

    public function testMissingSectionThrows(): void
    {
        $this->expectException(UnknownWorkshopSectionException::class);

        (new DepartmentMap())->resolve("Цех Ленинский");
    }
}
