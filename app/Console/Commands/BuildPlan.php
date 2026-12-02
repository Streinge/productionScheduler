<?php

namespace App\Console\Commands;

use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Models\WorkshopSection;
use App\Support\Exceptions\MissingProductivityException;
use App\Support\Exceptions\PendingManualReviewException;
use App\Support\Exceptions\SectionOutOfShiftsException;
use App\Support\Planning\ProductionPlanBuilder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('plan:build
    {--user= : Кто собирает план — id или логин}
    {--dry-run : Показать сводку, ничего не сохраняя}')]
#[Description('Собирает план по импортированным заказам и сохраняет его слепком')]
class BuildPlan extends Command
{
    public function handle(ProductionPlanBuilder $builder): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $author = $dryRun ? null : $this->author();

        if (! $dryRun && $author === null) {
            return self::FAILURE;
        }

        $orders = ProductionOrder::query()->inWork()->get();

        if ($orders->isEmpty()) {
            $this->error('Заказов нет: сначала загрузите их командой orders:import');

            return self::FAILURE;
        }

        try {
            $contents = $builder->build($orders);
        } catch (MissingProductivityException | PendingManualReviewException | SectionOutOfShiftsException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->summary($contents);

        if ($dryRun) {
            $this->info('Пробный прогон: план не сохранён');

            return self::SUCCESS;
        }

        $plan = $this->store($contents, $author);

        $this->info("Сохранён слепок плана #{$plan->id}: {$plan->plan_title}");

        return self::SUCCESS;
    }

    /**
     * Слепок, а не действующий план: `is_current` трогает только утверждение.
     *
     * @param  array<string, array<string, mixed>>  $contents
     */
    private function store(array $contents, User $author): ProductionPlan
    {
        $plan = new ProductionPlan([
            'plan_title' => 'Слепок от ' . now()->format('d.m.Y H:i'),
            'contents_plan' => $contents,
            'base_plan_id' => ProductionPlan::where('is_current', true)->value('id')
        ]);

        $plan->user_id = $author->id;
        $plan->save();

        return $plan;
    }

    /**
     * @param  array<string, array<string, mixed>>  $contents
     */
    private function summary(array $contents): void
    {
        $sections = WorkshopSection::with('workshop')->get()->keyBy('id');
        $rows = [];

        foreach (collect($contents)->groupBy('workshopSectionId') as $sectionId => $lines) {
            $section = $sections[$sectionId];

            $rows[] = [
                $section->workshop->name,
                $section->name,
                $lines->count(),
                $lines->max('sewingEndAt')
            ];
        }

        $this->table(['Цех', 'Участок', 'Заказов', 'Конец очереди'], $rows);
        $this->info('Заказов в плане: ' . count($contents));
    }

    private function author(): ?User
    {
        $value = $this->option('user');

        if ($value === null) {
            $this->error('Укажите, кто собирает план: --user=<id или логин>');

            return null;
        }

        $author = User::query()
            ->when(ctype_digit((string) $value), fn ($query) => $query->where('id', (int) $value))
            ->when(! ctype_digit((string) $value), fn ($query) => $query->where('login', $value))
            ->first();

        if ($author === null) {
            $this->error("Пользователь не найден: {$value}");
        }

        return $author;
    }
}
