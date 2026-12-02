<?php

namespace Tests\Feature;

use App\Models\TrueSewingCostAmz;
use App\Models\TrueSewingCostCommon;
use App\Support\SewingCosts\TrueSewingCosts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

class SewingCostFilesTest extends TestCase
{
    use RefreshDatabase;

    /** @var string[] */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function testCommonFileIsCopiedRowByRow(): void
    {
        $this->artisan('sewing-costs:load-common', ['file' => $this->commonFile()])
            ->expectsOutputToContain('Загружено строк: 4')
            ->assertExitCode(0);

        $this->assertSame(
            [
                ['КОС850', 'Костюм полевой «Кадет»', 299.0],
                ['БР086/МОД951', 'Брюки «Восток»', 278.0],
                ['ХАЛ152', 'Халат', 132.5],
                ['ПОЛ001', 'Полотенце', 40.0]
            ],
            TrueSewingCostCommon::query()->orderBy('id')->get()
                ->map(fn (TrueSewingCostCommon $row) => [$row->sku, $row->name, $row->sewing_cost])
                ->all()
        );
        $this->assertSame(4, TrueSewingCostCommon::query()->where('is_actual', true)->count());
    }

    public function testReloadKeepsOldRowsAsHistory(): void
    {
        $file = $this->commonFile();

        $this->artisan('sewing-costs:load-common', ['file' => $file])->assertExitCode(0);
        $this->artisan('sewing-costs:load-common', ['file' => $file])->assertExitCode(0);

        $this->assertSame(8, TrueSewingCostCommon::query()->count());
        $this->assertSame(4, TrueSewingCostCommon::query()->where('is_actual', true)->count());
    }

    public function testMissingFileIsRefused(): void
    {
        $this->artisan('sewing-costs:load-common', ['file' => 'C:/нет/такого.xlsx'])
            ->expectsOutputToContain('Файл не найден')
            ->assertExitCode(1);
    }

    public function testFileWithoutProductsLeavesTableAlone(): void
    {
        $this->artisan('sewing-costs:load-common', ['file' => $this->commonFile()])->assertExitCode(0);

        $this->artisan('sewing-costs:load-common', ['file' => $this->save([['Лист1', [['Что-то', 'другое']]]])])
            ->expectsOutputToContain('таблица не тронута')
            ->assertExitCode(1);

        $this->assertSame(4, TrueSewingCostCommon::query()->where('is_actual', true)->count());
    }

    public function testAmzFileKeepsBothSkus(): void
    {
        $this->artisan('sewing-costs:load-amz', ['file' => $this->amzFile()])
            ->expectsOutputToContain('Загружено строк: 3')
            ->assertExitCode(0);

        $this->assertSame(
            [
                ['МОД 951', 'БР086', 'Брюки «Восток»', 219.0],
                ['мод 1220', null, 'Брюки Агроторг', 113.42],
                [null, null, 'Жилет летний Победа', 208.0]
            ],
            TrueSewingCostAmz::query()->orderBy('id')->get()
                ->map(fn (TrueSewingCostAmz $row) => [$row->amz_sku, $row->sku, $row->name, $row->sewing_cost])
                ->all()
        );
    }

    public function testCommonLookupFindsOnlyActualRows(): void
    {
        TrueSewingCostCommon::create(['sku' => 'КУР319', 'sewing_cost' => 630, 'is_actual' => false]);
        TrueSewingCostCommon::create(['sku' => 'КУР319', 'sewing_cost' => 693]);
        TrueSewingCostCommon::create(['sku' => 'КУР319/1', 'sewing_cost' => 700]);

        $found = app(TrueSewingCosts::class)->common('КУР319');

        $this->assertSame([693.0], $found->pluck('sewing_cost')->all());
    }

    public function testCommonLookupReturnsEveryVariant(): void
    {
        TrueSewingCostCommon::create(['sku' => 'БР008', 'sewing_cost' => 32]);
        TrueSewingCostCommon::create(['sku' => 'КОС866 (КУР274/ БР008)', 'sewing_cost' => 134]);

        $this->assertCount(2, app(TrueSewingCosts::class)->common('БР008'));
    }

    public function testAmzLookupPrefersOurSkuThenAmzSku(): void
    {
        TrueSewingCostCommon::create(['sku' => 'БР086/МОД951', 'sewing_cost' => 278]);
        TrueSewingCostCommon::create(['sku' => 'ЖИЛ211', 'sewing_cost' => 285]);
        TrueSewingCostAmz::create(['sku' => 'БР086', 'amz_sku' => 'МОД 951', 'sewing_cost' => 219]);
        TrueSewingCostAmz::create(['sku' => 'БР101', 'amz_sku' => 'БР086', 'sewing_cost' => 115]);

        $costs = app(TrueSewingCosts::class);

        $this->assertSame([219.0], $costs->amz('БР086')->pluck('sewing_cost')->all());
        $this->assertSame([219.0], $costs->amz('МОД951')->pluck('sewing_cost')->all());
        $this->assertSame([], $costs->amz('ЖИЛ211')->all());
        $this->assertSame([], $costs->amz('КОС001')->all());
    }

    private function commonFile(): string
    {
        $header = ['Наименование', 'Арт.', 'Используемые материалы', 'Расход', 'Цена', 'Стоимость', 'З.пл. работников', null, 'Цена'];
        $subHeader = [null, null, null, null, null, null, 'раскрой', 'пошив', 'Себестоимость'];

        return $this->save([
            ['Детская одежда', [
                $header,
                $subHeader,
                ['Костюм полевой «Кадет»', 'КОС850', 'Грета КМФ', 2.45, null, 0, 170.43, 299, 478.63],
                [null, null, 'Бязь ГОСТ', 0.19, null, 0],
                ['Костюм без цены', 'КОС851', 'Грета', 1, null, 0, null, null, null],
                ['Брюки «Восток»', 'БР086/МОД951', 'СТ1', 1.5, null, 0, 100, 278, 378],
                ['Халат', 'ХАЛ152', 'Тиси', 1, null, 0, 70, '=100+32.5', 202.5]
            ]],
            ['ТС ДОМ ТЕКС', [
                array_merge([null], $header),
                array_merge([null], $subHeader),
                [null, 'Полотенце', 'ПОЛ001', 'Вафля', 1, null, 0, 20, 40, 60]
            ]],
            ['СТОИМОСТЬ РАБОТЫ', [
                ['ФУРНИТУРА', null, null, null, null, null, null, null, null, null, 'Наименование', 'руб.'],
                [1, 'Пуговица с петлей', null, null, 1]
            ]]
        ]);
    }

    private function amzFile(): string
    {
        return $this->save([
            ['Лист1', [
                [null, 'Артикул АМЗ', 'Артикул наш', 'Наименование', 'Пошив', 'Крой 57%', 'Итого', 'дата просчета'],
                [null, 'МОД 951', 'БР086', 'Брюки «Восток»', 219, 124.83, 343.83, null],
                [null, 'мод 1220', null, 'Брюки Агроторг', 113.42, 64.65, 178.07, null],
                [null, null, null, 'Жилет летний Победа', 208, 118.56, 326.56, null],
                [null, 'мод 1221', null, 'Жилет без цены', null, null, null, null]
            ]]
        ]);
    }

    /**
     * @param  array<int, array{0: string, 1: array<int, array>}>  $sheets
     */
    private function save(array $sheets): string
    {
        $book = new Spreadsheet();
        $book->removeSheetByIndex(0);

        foreach ($sheets as [$title, $rows]) {
            $sheet = $book->createSheet();
            $sheet->setTitle($title);
            $sheet->fromArray($rows, null, 'A1', true);
        }

        $path = tempnam(sys_get_temp_dir(), 'costs') . '.xlsx';
        (new Xlsx($book))->save($path);
        $this->files[] = $path;

        return $path;
    }
}
