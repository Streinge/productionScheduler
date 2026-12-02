<?php

namespace App\Console\Commands;

use App\Models\ProductionOrder;
use App\Support\DepartmentMap;
use App\Support\Import\OrderKeys;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use InvalidArgumentException;

#[Signature('orders:refresh
    {orders* : Заказы в виде «номер/год», например И0000000925/2026}
    {--dry-run : Показать, что лежит в 1С, ничего не записывая}')]
#[Description('Перечитывает названные заказы из 1С и показывает, что принято приложением')]
class RefreshOrders extends Command
{
    public function handle(ProductionOrderSource $source, ProductionOrderImporter $importer, DepartmentMap $departments): int
    {
        try {
            $keys = OrderKeys::parse($this->argument('orders'));
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $fetched = $source->ordersByKeys($keys);
        $dryRun = (bool) $this->option('dry-run');
        $missing = 0;

        foreach ($keys as [$number, $year]) {
            $order = $this->pick($fetched, $number, $year);

            if ($order === null) {
                $missing++;

                $this->error("{$year}/{$number}: в 1С не найден — проверьте номер и год, "
                    . 'пометку удаления и проведённость документа');

                continue;
            }

            $this->showSource($order);

            if ($dryRun) {
                $this->line('  (пробный прогон: ничего не записано)');

                continue;
            }

            if ($departments->isForgotten($order->department, $order->workNames())) {
                $this->warn('  заказ логотипов: участок логотипов выключен, заказ не загружается');

                continue;
            }

            $this->showStored($this->apply($importer, $order));
        }

        return $missing === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  Collection<int, SourceOrder>  $fetched
     */
    private function pick(Collection $fetched, string $number, int $year): ?SourceOrder
    {
        return $fetched->first(
            fn (SourceOrder $order) => $order->orderNumber === $number && $order->orderYear === $year
        );
    }

    /**
     * Обновление принудительное: номер назвал человек, и это его решение.
     *
     * Обычный импорт начатый заказ не трогает, а зовёт начальника производства
     * (правило 2026-09-21). Здесь начальник производства и есть тот, кто
     * запустил команду, поэтому второй раз спрашивать его не у кого.
     */
    private function apply(ProductionOrderImporter $importer, SourceOrder $order): ProductionOrder
    {
        $stored = ProductionOrder::query()
            ->where('order_number', $order->orderNumber)
            ->where('order_year', $order->orderYear)
            ->first();

        if ($stored === null) {
            $this->info('  заказа у нас не было — создаётся');

            return $importer->importNew($order);
        }

        return $importer->importChanged($order, $stored, forcedByHead: true);
    }

    private function showSource(SourceOrder $order): void
    {
        $this->newLine();
        $this->info("=== {$order->key()} — что лежит в 1С ===");
        $this->line('  подразделение: ' . $order->department);
        $this->line('  контрагент:    ' . $order->counterparty);
        $this->line('  желаемый срок: ' . ($order->desiredReadyAt?->format('Y-m-d') ?? '—'));
        $this->line('  ответственный: ' . ($order->responsibleName ?? '—'));

        $this->rows('Продукция', $order->items);
        $this->rows('Дополнительные работы', $order->additionalWorks);
    }

    /**
     * @param  \App\Support\Import\SourceOrderItem[]  $items
     */
    private function rows(string $title, array $items): void
    {
        if ($items === []) {
            return;
        }

        $rows = [];

        foreach ($items as $item) {
            $rows[] = [
                $item->nomenclatureName,
                $item->sku ?? '—',
                $item->isService ? 'да' : '',
                $item->characteristicName ?? '—',
                $item->quantity,
                $item->sewingCost === null ? '—' : number_format($item->sewingCost, 2, '.', '')
            ];
        }

        $this->line('  ' . $title . ':');
        $this->table(['Номенклатура', 'Артикул', 'Услуга', 'Характеристика', 'Кол-во', 'Цена'], $rows);
    }

    private function showStored(ProductionOrder $stored): void
    {
        $stored->load([
            'workshopSection',
            'manager',
            'manualReviews',
            'items.product.nomenclature',
            'items.product.actualSewingCost',
            'additionalWorks.product.nomenclature',
            'additionalWorks.product.actualSewingCost'
        ]);

        $this->info('  --- что принято приложением ---');
        $this->line('  участок:       ' . ($stored->workshopSection?->name ?? '—'));
        $this->line('  желаемый срок: ' . ($stored->desired_ready_at?->format('Y-m-d') ?? '—'));
        $this->line('  менеджер:      ' . ($stored->manager?->name ?? '— (не сопоставлен)'));
        $this->line('  архивный:      ' . ($stored->archived_at === null ? 'нет' : $stored->archived_at));

        $this->storedRows('Продукция', $stored->items);
        $this->storedRows('Дополнительные работы', $stored->additionalWorks);

        if ($stored->manualReviews->isEmpty()) {
            $this->line('  разбор НПР:    не требуется');

            return;
        }

        $this->warn('  ждёт разбора НПР:');

        foreach ($stored->manualReviews as $review) {
            $this->line('    - ' . $review->reason->label() . ($review->details === null ? '' : ": {$review->details}"));
        }
    }

    /**
     * @param  iterable<\Illuminate\Database\Eloquent\Model>  $rows
     */
    private function storedRows(string $title, iterable $rows): void
    {
        $table = [];

        foreach ($rows as $row) {
            $table[] = [
                $row->product->nomenclature->name,
                $row->product->nomenclature->sku ?? '—',
                $row->product->product_characteristic_name,
                $row->quantity,
                $row->product->actualSewingCost?->sewing_cost ?? '—'
            ];
        }

        if ($table === []) {
            return;
        }

        $this->line('  ' . $title . ':');
        $this->table(['Номенклатура', 'Артикул', 'Характеристика', 'Кол-во', 'Действующая цена'], $table);
    }
}
