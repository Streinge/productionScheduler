<?php

namespace App\Support\OneC;

use App\Enums\OneCWriteStatus;
use App\Models\OneCDepartmentWrite;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Постановка заказов в очередь записи «Подразделения» в 1С.
 *
 * В очередь попадают заказы, у которых сохранение плана сменило участок: у
 * заказа участок меняет только перенос НПР или утверждённый вариант, всё
 * остальное время он такой, каким его привёл импорт из 1С. Что именно писать
 * и писать ли вообще, решает писатель в момент записи — по тому, что в 1С
 * лежит тогда (`DepartmentWriteBack`).
 *
 * Вызывается внутри той же транзакции, что и сохранение плана: строка очереди
 * есть тогда и только тогда, когда план сохранён.
 */
final class DepartmentWriteQueue
{
    /**
     * @param  Collection<int, ProductionOrder>  $orders  уже сохранённые заказы плана
     * @return int  сколько заказов поставлено в очередь
     */
    public function enqueueMoved(Collection $orders, ProductionPlan $plan, User $by): int
    {
        $moved = $orders->filter(
            fn (ProductionOrder $order) => $order->wasChanged('workshop_section_id')
        );

        foreach ($moved as $order) {
            $this->enqueue($order, $plan, $by);
        }

        return $moved->count();
    }

    /**
     * Незакрытая строка у заказа одна (решение пользователя 2026-09-26:
     * «переписать старую»). Новое решение НПР переписывает её целиком, в том
     * числе упавшую: счётчик попыток и ошибка обнуляются — это другая запись.
     *
     * Перезапись — одним запросом `update … where status in (открытые)`, а не
     * «прочитать, поменять, save()»: между чтением и save() писатель мог
     * закрыть строку, и Eloquent не записал бы `status = pending` — поле в
     * прочитанной копии не менялось (вопрос 255). Не затронуто ни одной
     * строки — открытой нет или писатель успел её закрыть: заводим новую.
     * `version + 1` сообщает писателю, что строку переписали после его чтения.
     */
    public function enqueue(ProductionOrder $order, ProductionPlan $plan, User $by): OneCDepartmentWrite
    {
        $values = [
            'production_plan_id' => $plan->id,
            'created_by_id' => $by->id,
            'workshop_section_id' => $order->workshop_section_id,
            'status' => OneCWriteStatus::Pending,
            'attempts' => 0,
            'next_attempt_at' => null,
            'department_before' => null,
            'department_written' => null,
            'last_error' => null,
            'processed_at' => null
        ];

        $rewritten = $this->openRow($order)->update($values + ['version' => DB::raw('version + 1')]);

        if ($rewritten > 0) {
            return $this->openRow($order)->firstOrFail();
        }

        $row = new OneCDepartmentWrite();
        $row->production_order_id = $order->id;

        foreach ($values as $column => $value) {
            $row->{$column} = $value;
        }

        $row->version = 0;
        $row->save();

        return $row;
    }

    private function openRow(ProductionOrder $order): Builder
    {
        return OneCDepartmentWrite::query()
            ->where('production_order_id', $order->id)
            ->whereIn('status', OneCWriteStatus::open());
    }
}
