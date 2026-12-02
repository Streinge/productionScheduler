<?php

namespace App\Console\Commands;

use App\Models\ProductionOrder;
use App\Support\Import\OrderKeys;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;

#[Signature('orders:unarchive
    {orders* : Заказы в виде «номер/год», например И0000000348/2026}
    {--dry-run : Показать, что было бы возвращено, ничего не меняя}')]
#[Description('Снимает пометку «архивный»: заказ снова импортируется и попадает в план')]
class UnarchiveOrders extends Command
{
    public function handle(): int
    {
        try {
            $keys = OrderKeys::parse((array) $this->argument('orders'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $returned = 0;
        $notArchived = 0;
        $notFound = 0;

        foreach ($keys as [$number, $year]) {
            $order = ProductionOrder::query()
                ->where('order_number', $number)
                ->where('order_year', $year)
                ->first();

            if ($order === null) {
                $this->warn("не найден: {$number}/{$year}");
                $notFound++;

                continue;
            }

            if (! $order->isArchived()) {
                $this->line("не был архивным: {$number}/{$year}");
                $notArchived++;

                continue;
            }

            if ($dryRun) {
                $this->line("будет возвращён: {$number}/{$year} — {$order->counterparty}");
                $returned++;

                continue;
            }

            $order->returnFromArchive();

            $this->line("возвращён: {$number}/{$year} — {$order->counterparty}");
            $returned++;
        }

        $this->info($dryRun ? "Будет возвращено: {$returned}" : "Возвращено из архива: {$returned}");
        $this->info("Не были архивными: {$notArchived}");
        $this->info("Не найдено у нас: {$notFound}");

        if ($returned > 0 && ! $dryRun) {
            $this->warn('Заказы вернутся в план при следующем запуске orders:import');
        }

        return $notFound > 0 ? self::FAILURE : self::SUCCESS;
    }
}
