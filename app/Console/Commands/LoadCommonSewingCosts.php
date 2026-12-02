<?php

namespace App\Console\Commands;

use App\Models\TrueSewingCostCommon;
use App\Support\SewingCosts\CommonCostFile;
use App\Support\SewingCosts\CostTableLoader;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sewing-costs:load-common {file : Путь к файлу калькуляций CostCalculations…xlsx}')]
#[Description('Загружает цены пошива из файла калькуляций в true_sewing_cost_common')]
class LoadCommonSewingCosts extends Command
{
    public function handle(CommonCostFile $file, CostTableLoader $loader): int
    {
        $path = $this->argument('file');

        if (! is_file($path)) {
            $this->error("Файл не найден: {$path}");

            return self::FAILURE;
        }

        $rows = $file->rows($path);

        if ($rows === []) {
            $this->error('В файле не найдено ни одного изделия с артикулом и ценой пошива — таблица не тронута');

            return self::FAILURE;
        }

        $loader->load(TrueSewingCostCommon::class, $rows);

        $this->info('Загружено строк: ' . count($rows) . '; прежние строки помечены недействующими');

        return self::SUCCESS;
    }
}
