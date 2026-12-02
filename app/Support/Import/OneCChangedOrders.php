<?php

namespace App\Support\Import;

use App\Models\ProductionOrder;
use Illuminate\Http\Request;

/**
 * Заказы плана, изменённые в 1С и ждущие НПР, — для окна при входе
 * (решения пользователя 2026-09-30).
 *
 * Окно показывается при каждом входе, пока заказ не обновлён; «Понятно»
 * прячет его до конца сессии. Прочитанным считается ровно тот список, что
 * был в окне: появился новый заказ или изменился текст — окно снова.
 */
final class OneCChangedOrders
{
    private const SEEN = 'onec_changes_seen';

    /**
     * @return array<int, array{id: int, key: string, counterparty: ?string, changedAt: string, lines: string[]}>
     */
    public function all(): array
    {
        return ProductionOrder::query()
            ->inWork()
            ->whereNotNull('onec_changed_at')
            ->orderBy('onec_changed_at')
            ->get()
            ->map(fn (ProductionOrder $order) => [
                'id' => $order->id,
                'key' => "{$order->order_number}/{$order->order_year}",
                'counterparty' => $order->counterparty,
                'changedAt' => $order->onec_changed_at->format('d.m.Y H:i'),
                'lines' => explode("\n", (string) $order->onec_changes)
            ])
            ->all();
    }

    /**
     * Список для окна или null, если показывать нечего либо его уже закрыли.
     *
     * @return array<int, array<string, mixed>>|null
     */
    public function unseen(Request $request): ?array
    {
        $orders = $this->all();

        if ($orders === [] || $request->session()->get(self::SEEN) === $this->fingerprint($orders)) {
            return null;
        }

        return $orders;
    }

    public function markSeen(Request $request): void
    {
        $request->session()->put(self::SEEN, $this->fingerprint($this->all()));
    }

    /**
     * @param  array<int, array<string, mixed>>  $orders
     */
    private function fingerprint(array $orders): string
    {
        return sha1(json_encode($orders, JSON_UNESCAPED_UNICODE));
    }
}
