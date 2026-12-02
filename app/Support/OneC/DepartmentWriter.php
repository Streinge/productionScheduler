<?php

namespace App\Support\OneC;

use App\Enums\OneCWriteStatus;
use App\Models\OneCDepartmentWrite;
use App\Support\Exceptions\OneCComException;
use App\Support\Exceptions\OneCWriteRejectedException;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Писатель очереди: разбирает `onec_department_writes` и пишет «Подразделение»
 * в заказы 1С.
 *
 * Текущее состояние заказа читается прямым SQL (тот же источник, что у
 * импорта), пишет только сессия 1С. Решения пользователя 2026-09-26:
 *
 * - заказ в 1С уже исполнен — не пишем, `skipped`;
 * - заказ не найден или найден дважды — сразу `failed`: повтор ничего не
 *   изменит; то же, если отказ пришёл от сессии записи
 *   (`OneCWriteRejectedException`, например нет такого подразделения);
 * - сбой чтения или записи — повтор через 1, 2, 3, 4, 5 минут, шестая неудача —
 *   `failed`, дальше решает НПР.
 *
 * Пока идёт запись в 1С, НПР может сохранить новый план и переписать ту же
 * строку очереди. Поэтому результат сохраняется только если `version` строки
 * та же, что при чтении (оптимистичная блокировка, вопрос 255); иначе он
 * выбрасывается, а переписанная строка ждёт следующего прохода.
 */
final class DepartmentWriter
{
    /** Первая попытка и пять повторов. */
    public const MAX_ATTEMPTS = 6;

    public function __construct(
        private readonly ProductionOrderSource $source,
        private readonly OneCDepartmentSession $session,
        private readonly DepartmentWriteBack $writeBack
    ) {}

    /**
     * Один проход по строкам, у которых подошло время.
     *
     * `superseded` — строку переписал НПР, пока шла запись: результат выброшен.
     *
     * @return array{written: int, skipped: int, failed: int, retry: int, superseded: int}
     */
    public function run(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $summary = ['written' => 0, 'skipped' => 0, 'failed' => 0, 'retry' => 0, 'superseded' => 0];

        $rows = $this->dueRows($now);

        // Пустая очередь — ни SQL, ни COM.
        if ($rows->isEmpty()) {
            return $summary;
        }

        try {
            $found = $this->readFromOneC($rows);
        } catch (QueryException $exception) {
            $message = 'Не удалось прочитать заказ из 1С: '
                . ($exception->getPrevious()?->getMessage() ?? $exception->getMessage());

            foreach ($rows as $row) {
                $summary[$this->retry($row, $message, $now)]++;
            }

            return $summary;
        }

        foreach ($rows as $row) {
            $summary[$this->process($row, $found, $now)]++;
        }

        return $summary;
    }

    /**
     * @return Collection<int, OneCDepartmentWrite>
     */
    private function dueRows(CarbonImmutable $now): Collection
    {
        return OneCDepartmentWrite::query()
            ->with(['productionOrder', 'workshopSection.workshop'])
            ->where('status', OneCWriteStatus::Pending)
            ->where(fn ($query) => $query
                ->whereNull('next_attempt_at')
                ->orWhere('next_attempt_at', '<=', $now))
            ->orderBy('id')
            ->get();
    }

    /**
     * Все заказы прохода — одним чтением, сгруппированные по ключу «год/номер».
     * Группа, а не одна запись: коллизия номеров 02.03.2026 даёт две.
     *
     * @param  Collection<int, OneCDepartmentWrite>  $rows
     * @return Collection<string, Collection<int, SourceOrder>>
     */
    private function readFromOneC(Collection $rows): Collection
    {
        $keys = $rows
            ->map(fn (OneCDepartmentWrite $row) => [
                $row->productionOrder->order_number,
                (int) $row->productionOrder->order_year
            ])
            ->unique(fn (array $key) => $key[1] . '/' . $key[0])
            ->values()
            ->all();

        return $this->source->ordersByKeys($keys)->groupBy(fn (SourceOrder $order) => $order->key());
    }

    /**
     * @param  Collection<string, Collection<int, SourceOrder>>  $found
     * @return string  ключ итоговой сводки
     */
    private function process(OneCDepartmentWrite $row, Collection $found, CarbonImmutable $now): string
    {
        $order = $row->productionOrder;
        $matches = $found->get($order->order_year . '/' . $order->order_number, new Collection());

        if ($matches->isEmpty()) {
            return $this->fail(
                $row,
                'Заказ не найден в 1С: такого номера за этот год нет, либо он помечен на удаление или не проведён.',
                $now
            );
        }

        if ($matches->count() > 1) {
            return $this->fail(
                $row,
                'В 1С несколько заказов с этим номером за год — какой из них менять, не ясно.',
                $now
            );
        }

        /** @var SourceOrder $source */
        $source = $matches->first();
        $row->department_before = $source->department;

        if ($source->isExecuted) {
            return $this->close($row, OneCWriteStatus::Skipped, $now);
        }

        try {
            $value = $this->writeBack->valueFor($row->workshopSection, $source->department, $source->workNames());
        } catch (InvalidArgumentException $exception) {
            return $this->fail($row, $exception->getMessage(), $now);
        }

        if ($value === null) {
            return $this->close($row, OneCWriteStatus::Skipped, $now);
        }

        try {
            $this->session->setDepartment($order->order_number, (int) $order->order_year, $value);
        } catch (OneCWriteRejectedException $exception) {
            return $this->fail($row, $exception->getMessage(), $now);
        } catch (OneCComException $exception) {
            return $this->retry($row, $exception->getMessage(), $now);
        }

        $row->department_written = $value;

        return $this->close($row, OneCWriteStatus::Written, $now);
    }

    private function close(
        OneCDepartmentWrite $row,
        OneCWriteStatus $status,
        CarbonImmutable $now,
        ?string $error = null
    ): string {
        $row->attempts++;
        $row->status = $status;
        $row->next_attempt_at = null;
        $row->last_error = $error;
        $row->processed_at = $now;

        return $this->saveIfUnchanged($row) ? $status->value : 'superseded';
    }

    /**
     * Неудача, которую повтор не исправит.
     */
    private function fail(OneCDepartmentWrite $row, string $message, CarbonImmutable $now): string
    {
        return $this->close($row, OneCWriteStatus::Failed, $now, $message);
    }

    /**
     * Неудача, которую может исправить время: 1С занята, заказ открыт у
     * менеджера, нет свободной лицензии. Пауза растёт с номером попытки.
     */
    private function retry(OneCDepartmentWrite $row, string $message, CarbonImmutable $now): string
    {
        if ($row->attempts + 1 >= self::MAX_ATTEMPTS) {
            return $this->fail($row, $message, $now);
        }

        $row->attempts++;
        $row->next_attempt_at = $now->addMinutes($row->attempts);
        $row->last_error = $message;

        return $this->saveIfUnchanged($row) ? 'retry' : 'superseded';
    }

    /**
     * `update … where id = ? and version = <прочитанная>` вместо `save()`:
     * обычный `save()` записал бы результат поверх строки, которую НПР успел
     * переписать новым решением.
     *
     * @return bool  false — строку переписали после чтения, результат не записан
     */
    private function saveIfUnchanged(OneCDepartmentWrite $row): bool
    {
        $read = (int) $row->getOriginal('version');
        $row->version = $read + 1;

        $saved = OneCDepartmentWrite::query()
            ->whereKey($row->getKey())
            ->where('version', $read)
            ->update($row->getDirty()) === 1;

        if ($saved) {
            $row->syncOriginal();
        }

        return $saved;
    }
}
