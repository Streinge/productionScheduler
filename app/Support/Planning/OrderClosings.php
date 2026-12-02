<?php

namespace App\Support\Planning;

use App\Models\ProductionOrder;
use App\Models\ProductionOrderArchive;
use App\Models\ProductionPlan;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * «Заказ исполнен» от начальника производства (решения пользователя
 * 2026-09-01 и 2026-09-29).
 *
 * Закрывает только НПР и только в режиме планирования; закрытие — изменение
 * плана, как перенос: видно на экране сразу, действующим становится по
 * «Сохранить план». В 1С ничего не пишется — там заказ закрывает бухгалтер
 * проводками. Момент закрытия — конец пошива: участок свободен, следующий
 * заказ шьётся с этого момента. Внутренние заказы вышивки и логотипов
 * закрываются вместе со своим пошивным.
 */
final class OrderClosings
{
    /**
     * @return Collection<int, array{productionOrderId: int, closedAt: CarbonImmutable}>
     */
    public function fromRequest(Request $request): Collection
    {
        $data = $request->validate([
            'closings' => ['sometimes', 'array'],
            'closings.*.productionOrderId' => ['required', 'integer'],
            'closings.*.closedAt' => ['required', 'date', 'before_or_equal:now']
        ], [
            'closings.*.closedAt.before_or_equal' => 'Заказ нельзя закрыть будущим временем'
        ]);

        return collect($data['closings'] ?? [])->map(fn (array $closing) => [
            'productionOrderId' => (int) $closing['productionOrderId'],
            'closedAt' => CarbonImmutable::parse($closing['closedAt'])->setTimezone(config('app.timezone'))
        ]);
    }

    /**
     * Какие заказы закрываются и когда — вместе с внутренними заказами.
     *
     * @param  EloquentCollection<int, ProductionOrder>  $orders  заказы плана
     * @param  Collection<int, array{productionOrderId: int, closedAt: CarbonImmutable}>  $closings
     * @return array<int, CarbonImmutable>  id заказа → момент закрытия
     *
     * @throws ValidationException
     */
    public function closedAt(EloquentCollection $orders, Collection $closings): array
    {
        $byId = $orders->keyBy('id');
        $closed = [];

        foreach ($closings as $closing) {
            $order = $byId->get($closing['productionOrderId']);

            if ($order === null) {
                throw ValidationException::withMessages([
                    'closings' => 'Заказа нет в действующем плане — закрывать нечего'
                ]);
            }

            if ($order->isInternal()) {
                throw ValidationException::withMessages([
                    'closings' => "Заказ {$order->order_number} закрывается вместе со своим пошивным заказом"
                ]);
            }

            $closed[$order->id] = $closing['closedAt'];

            foreach ($orders->where('parent_order_id', $order->id) as $internal) {
                $closed[$internal->id] = $closing['closedAt'];
            }
        }

        return $closed;
    }

    /**
     * Закрыли первый заказ очереди — очередь участка начинается с момента
     * закрытия. Закрыли не первый — начало очереди не меняется.
     *
     * @param  array<int, CarbonImmutable>  $closedAt
     * @return array<int, string>  участок → начало очереди
     */
    public function queueStarts(ProductionPlan $plan, array $closedAt): array
    {
        $lines = collect($plan->contents_plan);
        $starts = [];

        foreach ($closedAt as $orderId => $moment) {
            $line = $lines->get((string) $orderId);

            if ($line === null || ($line['position'] ?? null) === null) {
                continue;
            }

            $first = $lines
                ->where('workshopSectionId', $line['workshopSectionId'])
                ->whereNotNull('position')
                ->min('position');

            if ($line['position'] !== $first) {
                continue;
            }

            $section = (int) $line['workshopSectionId'];
            $starts[$section] = max($starts[$section] ?? '', $moment->toIso8601String());
        }

        return $starts;
    }

    /** Закрывать можно только в режиме планирования — занятом этим человеком. */
    public function allowedFor(User $user, PlanningLock $lock): bool
    {
        return $lock->current()?->user_id === $user->id;
    }

    /**
     * Факт в `production_order_archives` и отметка на заказе. Начало пошива —
     * из действующего плана; готовность — момент закрытия плюс хвост, каким
     * он был в плане. Кто закрыл — пусто, если закрыла отметка 1С.
     *
     * @param  EloquentCollection<int, ProductionOrder>  $orders
     * @param  array<int, CarbonImmutable>  $closedAt
     */
    public function record(?ProductionPlan $plan, EloquentCollection $orders, array $closedAt, ?User $user): void
    {
        foreach ($orders->whereIn('id', array_keys($closedAt)) as $order) {
            $moment = $closedAt[$order->id];
            $line = $plan?->contents_plan[(string) $order->id] ?? [];

            $start = isset($line['sewingStartAt']) ? CarbonImmutable::parse($line['sewingStartAt']) : $moment;

            $archive = new ProductionOrderArchive([
                'production_order_id' => $order->id,
                'workshop_section_id' => $order->getOriginal('workshop_section_id'),
                'sewing_start_at' => $start->min($moment),
                'sewing_end_at' => $moment,
                'ready_at' => $this->readyAt($line, $moment),
                'closed_by_id' => $user?->id
            ]);
            $archive->save();

            $order->workshop_section_id = $order->getOriginal('workshop_section_id');
            $order->queue_position = $order->getOriginal('queue_position');
            $order->closed_at = $moment;
            $order->save();
        }
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function readyAt(array $line, CarbonImmutable $moment): ?CarbonImmutable
    {
        if (! isset($line['sewingEndAt'], $line['readyAt'])) {
            return null;
        }

        if (isset($line['finishingDays'])) {
            return CarbonImmutable::parse(\App\Support\FinishingWorkday::finishAt(
                $moment->toIso8601String(), (float) $line['finishingDays']
            ));
        }

        $tail = CarbonImmutable::parse($line['sewingEndAt'])->diffInSeconds(CarbonImmutable::parse($line['readyAt']));

        return $moment->addSeconds((int) $tail);
    }
}
