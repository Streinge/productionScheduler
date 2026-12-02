<?php

namespace App\Console\Commands;

use App\Support\OneC\DepartmentWriter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('onec:write-departments')]
#[Description('Один проход очереди записи в 1С: ставит «Подразделение» в заказы, у которых НПР сменил участок')]
class WriteDepartmentsToOneC extends Command
{
    /**
     * Запускается расписанием раз в минуту. При пустой очереди писатель не
     * трогает ни SQL, ни COM — проход ничего не стоит.
     */
    public function handle(DepartmentWriter $writer): int
    {
        $summary = $writer->run();

        if (array_sum($summary) === 0) {
            $this->info('Очередь записи в 1С пуста');

            return self::SUCCESS;
        }

        $this->table(
            ['Записано', 'Уже верно', 'Не удалось', 'Повторить позже', 'Переписано НПР'],
            [[
                $summary['written'],
                $summary['skipped'],
                $summary['failed'],
                $summary['retry'],
                $summary['superseded'],
            ]]
        );

        if ($summary['failed'] > 0) {
            Log::warning("Запись подразделения в 1С не удалась окончательно: {$summary['failed']} заказ(ов)");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
