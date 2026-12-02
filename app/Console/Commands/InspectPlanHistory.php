<?php

namespace App\Console\Commands;

use App\Models\ProductionOrder;
use App\Models\ProductionOrderArchive;
use App\Models\ProductionPlan;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

#[Signature('plans:inspect-history {--from= : Начало диапазона YYYY-MM-DD} {--to= : Конец диапазона YYYY-MM-DD включительно}')]
#[Description('Только чтение: проверяет сохранённые планы и факты закрытия без обращения к 1С')]
class InspectPlanHistory extends Command
{
    public function handle(): int
    {
        $input = ['from' => $this->option('from'), 'to' => $this->option('to')];
        $validator = Validator::make($input, [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']
        ]);
        if ($validator->fails()) {
            $this->error('Укажите --from=YYYY-MM-DD и --to=YYYY-MM-DD, конец не раньше начала.');
            return self::FAILURE;
        }

        $from = CarbonImmutable::parse($input['from'])->startOfDay();
        $until = CarbonImmutable::parse($input['to'])->addDay()->startOfDay();
        $plans = ProductionPlan::query()->where('created_at', '>=', $from)
            ->where('created_at', '<', $until)->orderBy('created_at')->get();

        $this->info('READ ONLY: application database; no 1C requests.');
        $this->line('All saved plans: '.ProductionPlan::query()->count());
        $this->line('Saved plans in range: '.$plans->count());
        $this->table(['ID', 'Created', 'Approved', 'Current', 'Rows', 'First sewing', 'Last sewing'],
            $plans->map(fn (ProductionPlan $plan) => $this->row($plan))->all());

        $current = ProductionPlan::query()->where('is_current', true)->first();
        $this->line('Current plan: '.($current?->id ?? 'NONE'));
        if ($current !== null) {
            $this->table(['ID', 'Created', 'Approved', 'Current', 'Rows', 'First sewing', 'Last sewing'], [$this->row($current)]);
            $lines = collect($current->contents_plan ?? [])->filter(fn ($line) =>
                ! empty($line['sewingStartAt']) && ! empty($line['sewingEndAt']));
            $visible = $lines->filter(fn ($line) =>
                CarbonImmutable::parse($line['sewingEndAt'])->gte($from)
                && CarbonImmutable::parse($line['sewingStartAt'])->lt($until));
            $this->line('Current rows intersecting range: '.$visible->count());
            $this->table(['Order ID', 'Order number', 'Section ID', 'Start', 'End', 'Minutes'],
                $visible->take(20)->map(fn ($line) => [
                    $line['productionOrderId'] ?? '-',
                    $line['orderNumber'] ?? '-',
                    $line['workshopSectionId'] ?? '-',
                    $line['sewingStartAt'],
                    $line['sewingEndAt'],
                    round(CarbonImmutable::parse($line['sewingStartAt'])
                        ->diffInMinutes(CarbonImmutable::parse($line['sewingEndAt']), false), 2)
                ])->values()->all());
        }

        $facts = ProductionOrderArchive::query()->where('sewing_end_at', '>=', $from)
            ->where('sewing_start_at', '<', $until);
        $this->line('Closed facts intersecting range: '.(clone $facts)->count());
        $this->line('Zero-length closed facts in range: '.(clone $facts)->whereColumn('sewing_start_at', 'sewing_end_at')->count());
        $this->line('Closed orders without archive facts (all dates): '.ProductionOrder::query()
            ->whereNotNull('closed_at')->whereNotIn('id', ProductionOrderArchive::query()->select('production_order_id'))->count());
        $this->line('Ordinary saved plans are excluded from the approval-history screen.');
        return self::SUCCESS;
    }

    private function row(ProductionPlan $plan): array
    {
        $lines = collect($plan->contents_plan ?? []);
        return [
            $plan->id,
            $plan->created_at?->format('Y-m-d H:i:s'),
            $plan->approved_at?->format('Y-m-d H:i:s') ?? '-',
            $plan->is_current ? 'yes' : 'no',
            $lines->count(),
            $lines->pluck('sewingStartAt')->filter()->sort()->first() ?? '-',
            $lines->pluck('sewingEndAt')->filter()->sort()->last() ?? '-'
        ];
    }
}
