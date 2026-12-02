<?php

namespace App\Console\Commands;

use App\Support\DepartmentMap;
use App\Support\Import\OrderImport;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('orders:import
    {--from= : Начало окна, дата в формате ГГГГ-ММ-ДД, включительно}
    {--to= : Конец окна, дата в формате ГГГГ-ММ-ДД, не включается}
    {--dry-run : Показать, что приехало бы, ничего не записывая}')]
#[Description('Загружает незакрытые заказы из 1С за окно по датам')]
class ImportOrders extends Command
{
    public function handle(OrderImport $import): int
    {
        $from = $this->date('from');
        $to = $this->date('to');

        if ($from === null || $to === null) {
            return self::FAILURE;
        }

        if ($from >= $to) {
            $this->error('Начало окна должно быть раньше конца');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $counts = $import->run($from, $to, $dryRun, fn (string $level, string $message) => $this->{$level}($message));

        $this->info("Получено заказов из 1С: {$counts['received']}");
        $this->info($dryRun ? "Новых заказов: {$counts['created']} (ничего не записано)" : "Создано заказов: {$counts['created']}");
        $this->info($dryRun ? "Изменившихся заказов: {$counts['updated']}" : "Обновлено заказов: {$counts['updated']}");
        $this->info("Без изменений: {$counts['unchanged']}");
        $this->info("Архивных пропущено: {$counts['archived']}");

        if (! DepartmentMap::logoEnabled()) {
            $this->info("Заказов логотипов пропущено (участок выключен): {$counts['forgotten']}");
        }

        if (! $dryRun) {
            $this->info("Изменены в 1С, ждут НПР (стоят в плане): {$counts['waitingForHead']}");
            $this->info("Из них ушли на разбор НПР: {$counts['forReview']}");
            $this->info("Закрыто по отметке «Заказ исполнен» в 1С: {$counts['closed']}");
        }

        return self::SUCCESS;
    }

    private function date(string $option): ?CarbonImmutable
    {
        $value = $this->option($option);

        if ($value === null) {
            $this->error("Окно обязательно: укажите --{$option}=ГГГГ-ММ-ДД");

            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)->startOfDay();
        } catch (InvalidFormatException) {
            $this->error("Дата --{$option} должна быть в формате ГГГГ-ММ-ДД, получено: {$value}");

            return null;
        }
    }
}
