<?php

namespace App\Console\Commands;

use App\Models\ProductionOrder;
use App\Models\User;
use App\Support\Import\OrderKeys;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

#[Signature('orders:archive
    {orders* : Заказы в виде «номер/год», например И0000000348/2026}
    {--user= : Кто архивирует — id или логин администратора}
    {--dry-run : Показать, что было бы заархивировано, ничего не меняя}')]
#[Description('Помечает заказы архивными: в план они больше не попадают и из 1С не обновляются')]
class ArchiveOrders extends Command
{
    public function handle(): int
    {
        $keys = $this->keys();

        if ($keys === null) {
            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $admin = $dryRun ? null : $this->admin();

        if (! $dryRun && $admin === null) {
            return self::FAILURE;
        }

        $archived = 0;
        $alreadyArchived = 0;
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

            if ($order->isArchived()) {
                $this->line("уже архивный: {$number}/{$year}");
                $alreadyArchived++;

                continue;
            }

            if ($dryRun) {
                $this->line("будет архивным: {$number}/{$year} — {$order->counterparty}");
                $archived++;

                continue;
            }

            DB::transaction(fn () => $order->archive($admin));

            $this->line("архивный: {$number}/{$year} — {$order->counterparty}");
            $archived++;
        }

        $this->info($dryRun ? "Будет заархивировано: {$archived}" : "Заархивировано: {$archived}");
        $this->info("Уже были архивными: {$alreadyArchived}");
        $this->info("Не найдено у нас: {$notFound}");

        return $notFound > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<int, array{0: string, 1: int}>|null
     */
    private function keys(): ?array
    {
        try {
            return OrderKeys::parse((array) $this->argument('orders'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return null;
        }
    }

    private function admin(): ?User
    {
        $value = $this->option('user');

        if ($value === null) {
            $this->error('Укажите, кто архивирует: --user=<id или логин администратора>');

            return null;
        }

        $admin = User::query()
            ->when(ctype_digit((string) $value), fn ($query) => $query->where('id', (int) $value))
            ->when(! ctype_digit((string) $value), fn ($query) => $query->where('login', $value))
            ->first();

        if ($admin === null) {
            $this->error("Пользователь не найден: {$value}");
        }

        return $admin;
    }
}
