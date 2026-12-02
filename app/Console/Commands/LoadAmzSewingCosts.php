<?php

namespace App\Console\Commands;

use App\Models\TrueSewingCostAmz;
use App\Support\SewingCosts\AmzCostFile;
use App\Support\SewingCosts\CostTableLoader;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('sewing-costs:load-amz {file : Путь к файлу цен АМЗ AmzCost.xlsx}')]
#[Description('Загружает цены пошива потока спецодежды АМЗ в true_sewing_cost_amz')]
class LoadAmzSewingCosts extends Command
{
    public function handle(AmzCostFile $file, CostTableLoader $loader): int
    {
        $path = $this->argument('file');

        if (! is_file($path)) {
            $this->error("Файл не найден: {$path}");

            return self::FAILURE;
        }

        $rows = $file->rows($path);

        if ($rows === []) {
            $this->error('В файле не найдено ни одной строки с ценой пошива — таблица не тронута');

            return self::FAILURE;
        }

        $loader->load(TrueSewingCostAmz::class, $rows);

        $this->info('Загружено строк: ' . count($rows) . '; прежние строки помечены недействующими');

        return self::SUCCESS;
    }
}
