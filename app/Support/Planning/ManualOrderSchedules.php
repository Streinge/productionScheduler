<?php

namespace App\Support\Planning;

use App\Models\ProductionOrder;
use App\Support\DepartmentMap;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** Ручные даты применяются к моделям в памяти; записываются вместе с планом. */
final class ManualOrderSchedules
{
    public function fromRequest(Request $request): array
    {
        $data = $request->validate([
            'manualSchedules' => ['sometimes', 'array', 'max:1000'],
            'manualSchedules.*.productionOrderId' => ['required', 'integer', 'distinct'],
            'manualSchedules.*.version' => ['required', 'integer', 'min:0'],
            'manualSchedules.*.startAt' => ['sometimes', 'nullable', 'date'],
            'manualSchedules.*.endAt' => ['sometimes', 'nullable', 'date'],
            'manualSchedules.*.readyAt' => ['sometimes', 'nullable', 'date'],
        ]);
        return array_map(function (array $row) {
            $hasSewing = array_key_exists('startAt', $row);
            $hasReady = array_key_exists('readyAt', $row);
            $start = $this->moment($row['startAt'] ?? null);
            $end = $this->moment($row['endAt'] ?? null);
            if ($hasSewing !== array_key_exists('endAt', $row)
                || ($start === null) !== ($end === null) || ($start !== null && ! $end->gt($start))) {
                $this->fail('Укажите начало и окончание. Окончание должно быть позже начала.');
            }
            if (! $hasSewing && ! $hasReady) {
                $this->fail('Укажите ручные даты пошива или готовности.');
            }
            return [
                'productionOrderId' => (int) $row['productionOrderId'],
                'version' => (int) $row['version'],
                ...($hasSewing ? ['startAt' => $start?->toIso8601String(), 'endAt' => $end?->toIso8601String()] : []),
                ...($hasReady ? ['readyAt' => $this->moment($row['readyAt'])?->toIso8601String()] : []),
            ];
        }, $data['manualSchedules'] ?? []);
    }

    private function moment(?string $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value)->setTimezone(config('app.timezone'));
    }

    /** @return array Принятые правки; обновление из 1С удаляет устаревшие правки. */
    public function apply(Collection $orders, array $edits, array $refreshedIds = []): array
    {
        $accepted = [];
        $distributionId = app(DepartmentMap::class)->distributionSection()->id;
        foreach ($edits as $edit) {
            $order = $orders->firstWhere('id', $edit['productionOrderId']);
            if ($order === null || $order->closed_at !== null || $order->workshop_section_id === $distributionId) {
                $this->fail('Ручные даты можно задать только открытому заказу на рабочем участке действующего плана.');
            }
            if ((int) $order->manual_schedule_version !== $edit['version']) {
                if (in_array($order->id, $refreshedIds, true)) {
                    continue;
                }
                $this->fail('Заказ изменён в 1С после открытия экрана. Обновите план и задайте ручные даты заново.');
            }
            if ($order->onec_changed_at !== null && ($edit['startAt'] ?? null) !== null) {
                $this->fail('Сначала обновите заказ из 1С, затем задайте ручные даты.');
            }
            if (($edit['startAt'] ?? null) !== null && ($order->isInternal() ? $order->parentOrder?->manual_source_signature : $order->manual_source_signature) === null) {
                $this->fail('Сначала обновите список заказов из 1С, затем задайте ручные даты.');
            }
            if (array_key_exists('startAt', $edit)) {
                $order->manual_start_at = $edit['startAt'];
                $order->manual_end_at = $edit['endAt'];
            }
            if (array_key_exists('readyAt', $edit)) {
                $order->manual_ready_at = $edit['readyAt'];
            }
            $accepted[] = $edit;
        }
        return $accepted;
    }

    /** Каждая правка проверяется по очереди с уже применёнными правками черновика. */
    public function buildDraft(Collection $orders, array $edits, array $refreshedIds, Closure $build): array
    {
        $accepted = [];
        foreach ($edits as $edit) {
            $before = ($edit['startAt'] ?? null) === null
                ? null
                : $build($orders->map(fn (ProductionOrder $order) => clone $order));
            $applied = $this->apply($orders, [$edit], $refreshedIds);
            if ($applied === []) {
                continue;
            }
            if ($before !== null) {
                $this->validateNeighbours($before, $edit);
            }
            $accepted[] = $edit;
        }

        return [$build($orders), $accepted];
    }

    private function validateNeighbours(array $lines, array $edit): void
    {
        $line = $lines[$edit['productionOrderId']] ?? null;
        if ($line === null || $line['position'] === null) {
            return;
        }
        $queue = collect($lines)->where('workshopSectionId', $line['workshopSectionId'])
            ->whereNotNull('position')->sortBy('position')->values();
        $index = $queue->search(fn ($row) => $row['productionOrderId'] === $edit['productionOrderId']);
        $previous = $index > 0 ? $queue[$index - 1] : null;
        $next = $queue[$index + 1] ?? null;
        if ($previous !== null && CarbonImmutable::parse($edit['startAt'])->lt(CarbonImmutable::parse($previous['sewingEndAt']))) {
            $end = CarbonImmutable::parse($previous['sewingEndAt'])->format('d.m.Y H:i');
            $this->fail("Ручное начало пересекается с предыдущим заказом {$previous['orderNumber']} (окончание {$end}). Сначала измените окончание предыдущего заказа.");
        }
        if ($next !== null && CarbonImmutable::parse($edit['endAt'])->gt(CarbonImmutable::parse($next['sewingStartAt']))) {
            $start = CarbonImmutable::parse($next['sewingStartAt'])->format('d.m.Y H:i');
            $this->fail("Ручное окончание пересекается со следующим заказом {$next['orderNumber']} (начало {$start}). Измените окончание этого заказа или начало следующего.");
        }
    }

    public function invalidate(ProductionOrder $order): void
    {
        $ids = [$order->id, ...$order->internalOrders()->pluck('id')->all()];
        ProductionOrder::query()->whereIn('id', $ids)->update([
            'manual_start_at' => null,
            'manual_end_at' => null,
            'manual_schedule_version' => \Illuminate\Support\Facades\DB::raw('manual_schedule_version + 1'),
        ]);
        $order->refresh();
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['manualSchedules' => $message]);
    }
}
