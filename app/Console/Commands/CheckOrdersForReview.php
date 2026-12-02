<?php

namespace App\Console\Commands;

use App\Models\ProductionOrder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('orders:check-review')]
#[Description('Ищет заказы, ждущие разбора НПР, и заказы без позиций — признак сбоя импорта')]
class CheckOrdersForReview extends Command
{
    public function handle(): int
    {
        $waiting = ProductionOrder::query()
            ->inWork()
            ->has('manualReviews')
            ->with(['manualReviews', 'workshopSection'])
            ->orderBy('order_year')
            ->orderBy('order_number')
            ->get();

        $broken = ProductionOrder::query()
            ->inWork()
            ->doesntHave('manualReviews')
            ->doesntHave('items')
            ->orderBy('order_year')
            ->orderBy('order_number')
            ->get();

        $stale = ProductionOrder::query()
            ->inWork()
            ->where('approved_by_manager_at', '<', now()->subMonths($this->staleMonths()))
            ->orderBy('approved_by_manager_at')
            ->get();

        $this->reportWaiting($waiting);
        $this->reportStale($stale);
        $this->reportBroken($broken);

        if ($broken->isNotEmpty()) {
            Log::warning("Заказов без позиций и без причины разбора: {$broken->count()}");

            return self::FAILURE;
        }

        if ($waiting->isNotEmpty()) {
            Log::warning("Заказов, ждущих разбора НПР: {$waiting->count()}");
        }

        return self::SUCCESS;
    }

    private function reportWaiting(iterable $waiting): void
    {
        if (count($waiting) === 0) {
            $this->info('Заказов, ждущих разбора НПР, нет');

            return;
        }

        $this->warn('Ждут разбора НПР: ' . count($waiting));

        $rows = [];

        foreach ($waiting as $order) {
            $rows[] = [
                $order->order_number,
                $order->order_year,
                $order->workshopSection->name,
                $order->manualReviews
                    ->map(fn ($review) => $review->reason->label())
                    ->implode('; ')
            ];
        }

        $this->table(['Заказ', 'Год', 'Участок', 'Причины'], $rows);
    }

    private function staleMonths(): int
    {
        return max(1, (int) config('import.stale_months'));
    }

    private function reportStale(iterable $stale): void
    {
        if (count($stale) === 0) {
            return;
        }

        $months = $this->staleMonths();

        $this->warn("Старые незакрытые заказы (старше {$months} мес.): " . count($stale));
        $this->line('Разобрать и заархивировать: php artisan orders:archive <номер>/<год> --user=<админ>');

        $rows = [];

        foreach ($stale as $order) {
            $rows[] = [
                $order->order_number,
                $order->order_year,
                $order->approved_by_manager_at === null
                    ? ''
                    : $order->approved_by_manager_at->format('Y-m-d'),
                $order->counterparty
            ];
        }

        $this->table(['Заказ', 'Год', 'Создан в 1С', 'Контрагент'], $rows);
    }

    private function reportBroken(iterable $broken): void
    {
        if (count($broken) === 0) {
            return;
        }

        $this->error('Заказы без позиций и без причины разбора (сбой импорта): ' . count($broken));

        $rows = [];

        foreach ($broken as $order) {
            $rows[] = [$order->order_number, $order->order_year, $order->created_at];
        }

        $this->table(['Заказ', 'Год', 'Загружен'], $rows);
    }
}
