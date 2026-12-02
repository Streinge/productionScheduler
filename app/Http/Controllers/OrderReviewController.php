<?php

namespace App\Http\Controllers;

use App\Enums\ManualReviewReason;
use App\Enums\SewingCostSource;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderManualReview;
use App\Support\Exceptions\MissingProductivityException;
use App\Support\Exceptions\PendingManualReviewException;
use App\Support\Exceptions\SectionOutOfShiftsException;
use App\Support\Exceptions\SewingCostCheckBlockedException;
use App\Support\Import\OrderRefreshes;
use App\Support\Import\OrderPricing;
use App\Support\Import\ProductionOrderImporter;
use App\Support\Import\ServiceSku;
use App\Support\Planning\CurrentPlan;
use App\Support\Planning\ProductionPlanBuilder;
use App\Support\SewingCosts\TrueSewingCosts;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Экран разбора заказов начальником производства.
 *
 * Пока разбор не закончен, заказы последнего прихода не видит никто: в плане
 * их нет, а собрать план заново `ProductionPlanBuilder` отказывается, пока хоть
 * у одного заказа есть причина разбора. Этот экран — единственное место, где
 * они видны, и он закрыт правом `planPlan`: разбирают НПР и директор.
 */
class OrderReviewController extends Controller
{
    /** Сколько архивных заказов показывать: список нужен, чтобы вернуть промах. */
    private const ARCHIVED_LIMIT = 50;

    public function show(): Response
    {
        $waiting = $this->orders(fn (Builder $query) => $query->has('manualReviews'));

        $stale = $this->orders(fn (Builder $query) => $query
            ->doesntHave('manualReviews')
            ->where('approved_by_manager_at', '<', now()->subMonths($this->staleMonths())));

        // Ни причины, ни позиций — это не решение начальника производства, а
        // сбой импорта: считать по такому заказу нечего, и план из-за него не
        // соберётся. Показываем отдельно, чтобы не искать в логах.
        $broken = $this->orders(fn (Builder $query) => $query
            ->doesntHave('manualReviews')
            ->doesntHave('items'));

        return Inertia::render('OrderReview', [
            'waiting' => $this->rows($waiting),
            'stale' => $this->rows($stale),
            'broken' => $this->rows($broken),
            'archived' => $this->rows($this->archived()),
            'staleMonths' => $this->staleMonths(),
            'changedInOneC' => $this->changedInOneC(),
            // Заказы попадут в план только когда разбирать станет нечего, а
            // изменённые в 1С заказы плана обновлены.
            'canFinish' => $waiting->isEmpty() && $broken->isEmpty() && ! $this->hasChangedInOneC()
        ]);
    }

    /**
     * «Убрать из работы»: заказ уходит в архив.
     *
     * Это и есть решение начальника производства по заказу, который чинить
     * незачем — старый незакрытый, разнородный, брошенный. В план он больше не
     * попадает, импорт его не трогает, а кто и когда его убрал — видно в
     * списке архива.
     */
    public function archive(Request $request, ProductionOrder $order): RedirectResponse
    {
        $order->archive($request->user());

        return back();
    }

    /** Промах исправляется тут же: заказ возвращается в работу. */
    public function returnFromArchive(ProductionOrder $order): RedirectResponse
    {
        $order->returnFromArchive();

        return back();
    }

    /**
     * «Перечитать из 1С» — заказ читается заново и переписывается у нас.
     *
     * Так снимаются причины разбора: цену, артикул или состав заказа правят в
     * самой 1С, а кнопка показывает, что из этого вышло. Обновление
     * **принудительное**: обычный импорт начатый заказ не трогает, а зовёт
     * начальника производства, — здесь он и нажал кнопку, спрашивать второй
     * раз не у кого.
     *
     * Источник может быть недоступен: база 1С живёт только на машине
     * заказчика и на домашней копии. Отказ показывается на экране, а не
     * пятисотой страницей.
     */
    public function refresh(
        ProductionOrder $order,
        OrderRefreshes $refreshes,
        ProductionOrderImporter $importer
    ): RedirectResponse {
        $found = $refreshes->readOne($order);

        if (is_string($found)) {
            return back()->withErrors(['refresh' => $found]);
        }

        $stored = $importer->importChanged($found, $order, forcedByHead: true);

        return back()->with('status', $this->refreshResult($this->key($order), $stored));
    }

    /**
     * Цена пошива, которую не определили файлы цен (решения пользователя
     * 2026-10-02): артикула нет в файле или вариантов несколько.
     *
     * НПР присылает цену по каждому артикулу причины — отдельно для общего
     * файла и для файла АМЗ. Цена ложится в свой файл (совпавшие строки
     * перестают действовать), заказ перечитывается из 1С — теперь в файле
     * ровно одна строка — и его строки пишутся. Всё в одной транзакции:
     * строки не записались (у заказа другие причины разбора) — откатывается
     * и цена в файле.
     */
    public function sewingCost(
        Request $request,
        ProductionOrder $order,
        OrderRefreshes $refreshes,
        ProductionOrderImporter $importer,
        TrueSewingCosts $files
    ): RedirectResponse {
        $review = $order->manualReviews()->where('reason', ManualReviewReason::FileSewingCostUnresolved)->first();
        $expected = OrderPricing::parse($review?->details);

        if ($expected === []) {
            return back()->withErrors(['sewingCost' => 'У заказа нет цены пошива к уточнению']);
        }

        $data = $request->validate([
            'costs' => ['required', 'array'],
            'costs.*' => ['array'],
            'costs.*.*' => ['required', 'numeric', 'gt:0', 'max:99999999']
        ], [
            'costs.*.*' => 'Стоимость пошива — число больше нуля'
        ]);

        $sent = [];

        foreach ($data['costs'] as $table => $costs) {
            foreach ($costs as $sku => $cost) {
                $sent[$table . '|' . $sku] = (float) $cost;
            }
        }

        $wanted = array_map(fn (array $row) => $row['table'] . '|' . $row['sku'], $expected);

        if (array_diff($wanted, array_keys($sent)) !== [] || array_diff(array_keys($sent), $wanted) !== []) {
            return back()->withErrors([
                'sewingCost' => 'Нужна цена по каждому артикулу: ' . implode(', ', array_column($expected, 'sku'))
            ]);
        }

        try {
            $stored = DB::transaction(function () use ($sent, $files, $refreshes, $order, $importer) {
                foreach ($sent as $key => $cost) {
                    [$table, $sku] = explode('|', $key, 2);
                    $files->settle($table, $sku, $cost);
                }

                $found = $refreshes->readOne($order);

                if (is_string($found)) {
                    throw new SewingCostCheckBlockedException([$found]);
                }

                $stored = $importer->importChanged($found, $order, forcedByHead: true);
                $stored->load('items', 'manualReviews');

                if ($stored->items->isEmpty()) {
                    throw new SewingCostCheckBlockedException($stored->manualReviews
                        ->map(fn (ProductionOrderManualReview $review) => $review->reason->label())
                        ->all());
                }

                return $stored;
            });
        } catch (SewingCostCheckBlockedException $exception) {
            return back()->withErrors(['sewingCost' => $exception->getMessage()]);
        }

        $key = $this->key($order);

        return back()->with('status', $stored->manualReviews->isEmpty()
            ? "Цена пошива по заказу {$key} сохранена: причин разбора не осталось"
            : "Цена пошива по заказу {$key} сохранена, но у него остались другие причины разбора");
    }

    private function key(ProductionOrder $order): string
    {
        return "{$order->order_number}/{$order->order_year}";
    }

    /**
     * Разовая стоимость пошива за единицу и количество — только для этого
     * заказа (решение пользователя 2026-09-29). В справочник изделий не
     * пишется. Закрывает причины «услуга без артикула», «не найдена стоимость
     * пошива», «услуги по пошиву»; если других нет — заказ идёт в план.
     *
     * Услуга заказа без артикула в 1С получает эту стоимость: есть та же
     * услуга с той же стоимостью — строка переходит на её артикул, иначе
     * `ServiceSku::priced()` оценивает эту или заводит новый.
     */
    public function oneTimeCost(Request $request, ProductionOrder $order, ServiceSku $serviceSku): RedirectResponse
    {
        $data = $request->validate([
            'sewing_cost' => ['required', 'numeric', 'gt:0', 'max:99999999'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000000']
        ], [
            'sewing_cost.*' => 'Стоимость пошива за единицу — число больше нуля',
            'quantity.*' => 'Количество — целое число от 1'
        ]);

        $closable = $order->manualReviews()->get()
            ->filter(fn (ProductionOrderManualReview $review) => $review->reason->isClosedByOneTimeCost());

        if ($closable->isEmpty()) {
            return back()->withErrors([
                'oneTimeCost' => 'У заказа нет причины, которую закрывает разовая стоимость пошива'
            ]);
        }

        DB::transaction(function () use ($order, $data, $closable, $serviceSku, $request) {
            $order->one_time_sewing_cost = (float) $data['sewing_cost'];
            $order->one_time_quantity = (int) $data['quantity'];
            $order->save();

            if ($closable->contains(fn (ProductionOrderManualReview $review) => $review->reason === ManualReviewReason::SampleWithoutProducts)) {
                $order->items()->update(['quantity' => $order->one_time_quantity]);
            }

            $order->manualReviews()->whereKey($closable->modelKeys())->delete();

            $this->priceServices($order, $order->one_time_sewing_cost, $serviceSku, $request->user()->id);
        });

        $key = "{$order->order_number}/{$order->order_year}";

        return back()->with('status', $order->manualReviews()->exists()
            ? "Стоимость пошива заказа {$key} сохранена, но у него остались другие причины разбора"
            : "Стоимость пошива заказа {$key} сохранена: причин разбора не осталось");
    }

    private function priceServices(ProductionOrder $order, float $cost, ServiceSku $serviceSku, int $userId): void
    {
        $order->load('items.product.nomenclature', 'items.product.actualSewingCost');

        foreach ($order->items as $item) {
            if (! $serviceSku->isOurs($item->product)) {
                continue;
            }

            $priced = $serviceSku->priced($item->product, $cost, SewingCostSource::HeadProduction, $userId);

            if ($priced->id !== $item->product_id) {
                $item->product_id = $priced->id;
                $item->save();
            }
        }
    }

    /** Что стало с заказом после перечитывания — одной строкой. */
    private function refreshResult(string $key, ProductionOrder $stored): string
    {
        $reasons = $stored->manualReviews()->get();

        if ($reasons->isEmpty()) {
            return "Заказ {$key} перечитан из 1С: причин разбора не осталось";
        }

        return "Заказ {$key} перечитан из 1С, но ждёт разбора: "
            . $reasons->map(fn (ProductionOrderManualReview $review) => $review->reason->label())->implode('; ');
    }

    /**
     * «Внести заказы в план» — конец разбора.
     *
     * План собирается заново из всех неархивных заказов и становится
     * действующим: до этого мига заказы последнего прихода не видел никто.
     * Ручная раскладка при пересборке не теряется — порядок очереди живёт на
     * самих заказах (`queue_position`).
     *
     * Билдер сам откажется собирать план, пока у кого-то осталась причина
     * разбора; его отказ показывается на этом же экране, а не превращается в
     * пустую страницу.
     */
    public function finish(
        Request $request,
        ProductionPlanBuilder $builder,
        CurrentPlan $current
    ): RedirectResponse {
        // План неактуален, пока в нём есть заказы, изменённые в 1С: собранный
        // заново, он лёг бы на их старые данные (решение пользователя
        // 2026-09-30). Обновляет их НПР в режиме планирования.
        if ($this->hasChangedInOneC()) {
            return back()->withErrors([
                'finish' => 'Заказы плана изменены в 1С: ' . collect($this->changedInOneC())->pluck('key')->implode(', ')
                    . '. Обновите их в режиме планирования («Обновить заказ из 1С») и сохраните план'
            ]);
        }

        $orders = ProductionOrder::query()->inWork()->get();

        if ($orders->isEmpty()) {
            return back()->withErrors(['finish' => 'Заказов нет: сначала загрузите их из 1С']);
        }

        try {
            $contents = $builder->build($orders);
        } catch (MissingProductivityException $exception) {
            // Свой ключ: рядом с текстом экран показывает ссылку туда, где
            // производительность задаётся.
            return back()->withErrors(['productivity' => $exception->getMessage()]);
        } catch (PendingManualReviewException | SectionOutOfShiftsException $exception) {
            return back()->withErrors(['finish' => $exception->getMessage()]);
        }

        $current->replaceWith($contents, $request->user(), 'План от ' . now()->format('d.m.Y H:i'));

        return redirect()->route('plan.show');
    }

    /**
     * @param  callable(Builder): Builder  $filter
     * @return EloquentCollection<int, ProductionOrder>
     */
    private function orders(callable $filter): EloquentCollection
    {
        return $filter(
            ProductionOrder::query()
                ->inWork()
                ->with(['manualReviews', 'workshopSection.workshop', 'manager', 'items'])
        )
            ->orderBy('order_year')
            ->orderBy('order_number')
            ->get();
    }

    /**
     * @return EloquentCollection<int, ProductionOrder>
     */
    private function archived(): EloquentCollection
    {
        return ProductionOrder::query()
            ->whereNotNull('archived_at')
            ->with(['manualReviews', 'workshopSection.workshop', 'manager', 'items', 'archivedBy'])
            ->orderByDesc('archived_at')
            ->limit(self::ARCHIVED_LIMIT)
            ->get();
    }

    /**
     * @param  EloquentCollection<int, ProductionOrder>  $orders
     * @return array<int, array<string, mixed>>
     */
    private function rows(EloquentCollection $orders): array
    {
        return $orders->map(fn (ProductionOrder $order) => [
            'id' => $order->id,
            'orderNumber' => $order->order_number,
            'orderYear' => $order->order_year,
            'counterparty' => $order->counterparty,
            'productName' => $order->product_name,
            'managerName' => $order->manager?->name,
            'workshopName' => $order->workshopSection->workshop->name,
            'sectionName' => $order->workshopSection->name,
            'approvedByManagerAt' => $order->approved_by_manager_at?->format('Y-m-d'),
            'desiredReadyAt' => $order->desired_ready_at?->format('Y-m-d'),
            'itemsCount' => $order->items->count(),
            'archivedAt' => $order->archived_at?->format('Y-m-d'),
            'archivedByName' => $order->archivedBy?->name,
            'oneTimeCost' => $order->manualReviews->contains(
                fn (ProductionOrderManualReview $review) => $review->reason->isClosedByOneTimeCost()
            ) ? ['quantity' => $order->one_time_quantity ?? (int) $order->items->sum('quantity')] : null,
            'sewingCostCheck' => $this->sewingCostCheck($order),
            'reasons' => $order->manualReviews
                ->map(fn (ProductionOrderManualReview $review) => [
                    'code' => $review->reason->value,
                    'label' => $review->reason->label(),
                    'details' => $review->details
                ])
                ->values()
                ->all()
        ])->all();
    }

    /**
     * Строки формы цены пошива: по артикулу — какой файл и что в нём сейчас
     * нашлось. Варианты читаются из файла заново, а не из подробностей
     * причины: те могли устареть после новой загрузки файла.
     *
     * @return array<int, array{table: string, tableLabel: string, sku: string, variants: string[]}>|null
     */
    private function sewingCostCheck(ProductionOrder $order): ?array
    {
        $review = $order->manualReviews
            ->first(fn (ProductionOrderManualReview $review) => $review->reason === ManualReviewReason::FileSewingCostUnresolved);

        $rows = OrderPricing::parse($review?->details);

        if ($rows === []) {
            return null;
        }

        $files = app(TrueSewingCosts::class);

        return array_map(function (array $row) use ($files) {
            $found = $row['table'] === OrderPricing::AMZ ? $files->amz($row['sku']) : $files->common($row['sku']);

            return [
                'table' => $row['table'],
                'tableLabel' => OrderPricing::TABLE_LABELS[$row['table']],
                'sku' => $row['sku'],
                'variants' => $found->map(fn ($variant) => OrderPricing::variant($variant))->values()->all()
            ];
        }, $rows);
    }

    private function hasChangedInOneC(): bool
    {
        return ProductionOrder::query()->inWork()->whereNotNull('onec_changed_at')->exists();
    }

    /**
     * @return array<int, array{key: string, counterparty: ?string}>
     */
    private function changedInOneC(): array
    {
        return ProductionOrder::query()
            ->inWork()
            ->whereNotNull('onec_changed_at')
            ->orderBy('order_year')
            ->orderBy('order_number')
            ->get()
            ->map(fn (ProductionOrder $order) => [
                'key' => $this->key($order),
                'counterparty' => $order->counterparty
            ])
            ->all();
    }

    private function staleMonths(): int
    {
        return (int) config('import.stale_months');
    }
}
