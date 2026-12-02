<?php

namespace App\Console\Commands;

use App\Support\Maintenance\PlanVersionPruner;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('plans:prune {--months= : Сколько месяцев хранить; по умолчанию из настройки} {--dry-run : Показать, что удалилось бы, ничего не удаляя}')]
#[Description('Удаляет старые неутверждённые версии плана')]
class PrunePlanVersions extends Command
{
    public function handle(PlanVersionPruner $pruner): int
    {
        $months = $this->option('months') ?? config('plan.versions_retention_months');

        if (! is_numeric($months) || (int) $months < 1) {
            $this->error('Срок хранения задан неверно: '.var_export($months, true));

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info('Удалилось бы версий плана: '.$pruner->candidates((int) $months)->count());

            return self::SUCCESS;
        }

        $this->info('Удалено версий плана: '.$pruner->prune((int) $months));

        return self::SUCCESS;
    }
}
