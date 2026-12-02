<?php

namespace App\Support\OneC;

use App\Models\ProductionOrder;
use App\Models\WorkshopSection;
use App\Support\OperationLog;
use App\Support\Exceptions\OneCComException;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Синхронная запись «Подразделения» в 1С: текущее состояние заказа читается
 * прямым SQL, пишет сессия COM.
 *
 * Решения по заказу — те же, что у писателя очереди (`DepartmentWriter`):
 * исполненный в 1С и уже верный пропускаются, ненайденный и найденный дважды —
 * отказ. Отличие одно: отказ не откладывается на потом, а сразу уходит НПР.
 *
 * Пишутся все заказы, а не до первого отказа: НПР должен сразу увидеть всех,
 * кому звонить.
 */
final class OneCDepartmentSync implements DepartmentSync
{
    /**
     * Сколько секунд ждать 1С: подключение ~7 с, первая запись ещё ~10 с,
     * дальше доли секунды на заказ. 30 секунд PHP по умолчанию не хватает.
     */
    private const TIME_LIMIT = 300;

    public function __construct(
        private readonly ProductionOrderSource $source,
        private readonly OneCDepartmentSession $session,
        private readonly DepartmentWriteBack $writeBack
    ) {}

    public function write(Collection $orders): array
    {
        $log = app(OperationLog::class);
        $log->event('onec.batch.started', ['orders' => $orders->count()], channel: 'onec');
        // Нечего писать — ни SQL, ни COM, ни лицензии 1С.
        if ($orders->isEmpty()) {
            $log->event('onec.batch.completed', ['orders' => 0, 'refusals' => 0], channel: 'onec');
            return [];
        }

        set_time_limit(self::TIME_LIMIT);

        try {
            $found = $this->source
                ->ordersByKeys($orders->map(fn (ProductionOrder $order) => [
                    $order->order_number,
                    (int) $order->order_year
                ])->values()->all())
                ->groupBy(fn (SourceOrder $order) => $order->key());
        } catch (QueryException $exception) {
            $log->event('onec.read.failed', ['exception' => $exception::class,
                'connection' => $exception->getConnectionName(),
                'sql' => \App\Support\TrafficLogger::template($exception->getSql()),
                'sqlstate' => $exception->errorInfo[0] ?? $exception->getCode()], 'error', 'onec');
            return ['Не удалось прочитать заказы из 1С: '
                . ($exception->getPrevious()?->getMessage() ?? $exception->getMessage())];
        }

        $sections = WorkshopSection::query()
            ->with('workshop')
            ->whereKey($orders->pluck('workshop_section_id')->unique())
            ->get()
            ->keyBy('id');

        $refusals = [];
        $lastError = null;

        foreach ($orders as $order) {
            $key = "{$order->order_number}/{$order->order_year}";

            try {
                $this->writeOne($order, $sections->get($order->workshop_section_id), $found);
            } catch (OneCComException | InvalidArgumentException $exception) {
                // Не поднялось соединение с 1С: сессия запоминает эту ошибку и
                // отдаёт тот же объект на каждый следующий заказ. Одной строки
                // хватит — повторять её на каждый заказ бессмысленно.
                if ($exception === $lastError) {
                    $log->event('onec.batch.interrupted', ['reason' => 'repeated_connection_failure'], 'error', 'onec');
                    break;
                }

                $lastError = $exception;
                $log->event('onec.order.failed', [
                    'order_id' => $order->id,
                    'order_number' => $order->order_number,
                    'order_year' => (int) $order->order_year,
                    'target_section_id' => $order->workshop_section_id,
                    'exception' => $exception::class,
                    'reason' => mb_substr($exception->getMessage(), 0, 2000),
                ], 'error', 'onec');
                $refusals[] = "{$key}: {$exception->getMessage()}";
            }
        }

        $log->event('onec.batch.completed', ['orders' => $orders->count(), 'refusals' => count($refusals)],
            $refusals === [] ? 'info' : 'warning', 'onec');

        return $refusals;
    }

    /**
     * @param  Collection<string, Collection<int, SourceOrder>>  $found
     *
     * @throws OneCComException
     * @throws InvalidArgumentException
     */
    private function writeOne(ProductionOrder $order, WorkshopSection $section, Collection $found): void
    {
        $log = app(OperationLog::class);
        $context = [
            'order_id' => $order->id,
            'order_number' => $order->order_number,
            'order_year' => (int) $order->order_year,
            'target_section_id' => $section->id,
        ];
        $log->event('onec.order.read', $context, channel: 'onec');
        $matches = $found->get($order->order_year . '/' . $order->order_number, new Collection());

        if ($matches->isEmpty()) {
            $log->event('onec.order.rejected', [...$context, 'reason' => 'not_found'], 'error', 'onec');
            throw new OneCComException('заказ не найден в 1С — нет такого номера за этот год, либо он помечен на удаление или не проведён');
        }

        if ($matches->count() > 1) {
            $log->event('onec.order.rejected', [...$context, 'reason' => 'ambiguous_order'], 'error', 'onec');
            throw new OneCComException('в 1С несколько заказов с этим номером за год — какой менять, не ясно');
        }

        /** @var SourceOrder $source */
        $source = $matches->first();

        // Исполненный заказ в 1С уже не трогаем.
        if ($source->isExecuted) {
            $log->event('onec.order.skipped', [...$context, 'reason' => 'executed'], channel: 'onec');
            return;
        }

        $value = $this->writeBack->valueFor($section, $source->department, $source->workNames());

        // В 1С уже стоит подразделение, которое ведёт на этот участок.
        if ($value === null) {
            $log->event('onec.order.skipped', [...$context, 'reason' => 'department_already_matches',
                'department_before' => $source->department], channel: 'onec');
            return;
        }

        $log->event('onec.order.write_required', [...$context,
            'department_before' => $source->department, 'department_target' => $value], channel: 'onec');
        $this->session->setDepartment($order->order_number, (int) $order->order_year, $value);
        $log->event('onec.order.completed', $context, channel: 'onec');
    }
}
