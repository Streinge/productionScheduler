<?php

namespace Tests\Feature;

use App\Models\Nomenclature;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\WorkshopSection;
use App\Support\DepartmentMap;
use App\Support\Export\SectionScheduleRows;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SectionScheduleRowsTest extends TestCase
{
    use RefreshDatabase;

    private WorkshopSection $section;

    private WorkshopSection $other;

    protected function setUp(): void
    {
        parent::setUp();

        config(['plan.logo_section_enabled' => true]);

        $this->seed(WorkshopSeeder::class);

        $departments = app(DepartmentMap::class);
        $this->section = $departments->resolve('Цех ЧТЗ');
        $this->other = $departments->resolve('Цех АМЗ');
    }

    public function testRowsFollowTheQueueOfTheSection(): void
    {
        $first = $this->order('И0000000348', ['Вышивка логотипа на груди']);
        $second = $this->order('И0000000349', ['Нанесение логотипа Молния', 'Шеврон МЧС']);
        $third = $this->order('И0000000350', []);
        $foreign = $this->order('И0000000351', []);

        $plan = $this->plan([
            $this->line($second, $this->section, 2, 'Куртка зимняя', ''),
            $this->line($foreign, $this->other, 1, 'Брюки', 'синий'),
            $this->line($first, $this->section, 1, 'Китель парадный «Кадет»', 'тёмно-синий/красный'),
            $this->line($third, $this->section, null, 'Фартук', 'белый'),
        ]);

        $rows = app(SectionScheduleRows::class)->of($plan, $this->section);

        // Третий без места в очереди — он в «Распределении», в выгрузку не идёт.
        $this->assertCount(2, $rows);

        $this->assertSame([
            'orderNumber' => 'И0000000348',
            'counterparty' => 'ООО «Ромашка»',
            'item' => 'Китель парадный «Кадет», тёмно-синий/красный',
            'quantity' => 12,
            'startAt' => '28.09.2026',
            'readyAt' => '01.10.2026',
            'manager' => 'Петров',
            'works' => 'Вышивка',
        ], $rows[0]);

        // Характеристики нет — запятой тоже нет; обе отметки — через запятую.
        $this->assertSame('Куртка зимняя', $rows[1]['item']);
        $this->assertSame('Вышивка, логотип', $rows[1]['works']);
    }

    public function testOrderWithoutAdditionalWorksHasNoMark(): void
    {
        $order = $this->order('И0000000348', []);

        $rows = app(SectionScheduleRows::class)->of(
            $this->plan([$this->line($order, $this->section, 1, 'Фартук', 'Базовая')]),
            $this->section
        );

        $this->assertSame('', $rows[0]['works']);
        // Служебная «Базовая» в лист не попадает.
        $this->assertSame('Фартук', $rows[0]['item']);
    }

    public function testLogoIsNotMarkedWhileLogoSectionIsOff(): void
    {
        config(['plan.logo_section_enabled' => false]);

        $order = $this->order('И0000000348', ['Нанесение логотипа Молния', 'Шеврон МЧС']);
        $logoOnly = $this->order('И0000000349', ['Нанесение логотипа на спину']);

        $rows = app(SectionScheduleRows::class)->of(
            $this->plan([
                $this->line($order, $this->section, 1, 'Фартук', 'Базовая'),
                $this->line($logoOnly, $this->section, 2, 'Фартук', 'Базовая')
            ]),
            $this->section
        );

        $this->assertSame('Вышивка', $rows[0]['works']);
        $this->assertSame('', $rows[1]['works']);
    }

    /**
     * @param  string[]  $works  названия номенклатур строк доп. работ
     */
    private function order(string $number, array $works): ProductionOrder
    {
        $order = ProductionOrder::factory()->create([
            'order_number' => $number,
            'order_year' => 2026,
            'workshop_section_id' => $this->section->id,
        ]);

        foreach ($works as $name) {
            $product = Product::factory()
                ->for(Nomenclature::factory()->state(['name' => $name]))
                ->create();

            $order->additionalWorks()->create(['product_id' => $product->id, 'quantity' => 12]);
        }

        return $order;
    }

    /**
     * Запись документа плана в той форме, в какой её кладёт сборщик.
     *
     * @return array<string, mixed>
     */
    private function line(
        ProductionOrder $order,
        WorkshopSection $section,
        ?int $position,
        string $name,
        string $characteristic
    ): array {
        $placed = $position !== null;

        return [
            'productionOrderId' => $order->id,
            'isPossible' => false,
            'orderNumber' => $order->order_number,
            'orderYear' => 2026,
            'counterparty' => 'ООО «Ромашка»',
            'managerName' => 'Петров',
            'workshopSectionId' => $section->id,
            'position' => $position,
            'sewingStartAt' => $placed ? '2026-09-28T08:00:00+05:00' : null,
            'sewingEndAt' => $placed ? '2026-09-30T16:00:00+05:00' : null,
            // Поздний вечер по местному времени: в UTC это уже 1 октября —
            // дата обязана остаться местной.
            'readyAt' => $placed ? '2026-10-01T23:30:00+05:00' : null,
            'item' => ['sku' => 'КУР319', 'name' => $name, 'characteristic' => $characteristic, 'quantity' => 12, 'sewingCost' => 630],
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function plan(array $lines): ProductionPlan
    {
        $orders = [];

        foreach ($lines as $line) {
            $orders[$line['productionOrderId']] = $line;
        }

        return ProductionPlan::factory()->create([
            'contents_plan' => $orders,
        ]);
    }
}
