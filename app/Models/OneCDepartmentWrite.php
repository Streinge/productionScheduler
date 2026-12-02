<?php

namespace App\Models;

use App\Enums\OneCWriteStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Строка журнала записи «Подразделения» в заказ 1С.
 *
 * Все поля ставит сервер — постановка в очередь и писатель, из формы сюда не
 * приходит ничего. Поэтому $fillable пуст, а значения присваиваются явно.
 */
class OneCDepartmentWrite extends Model
{
    /**
     * Имя таблицы задано явно: из имени класса Laravel вывел бы
     * `one_c_department_writes`.
     */
    protected $table = 'onec_department_writes';

    protected $fillable = [];

    protected function casts(): array
    {
        return [
            'status' => OneCWriteStatus::class,
            'attempts' => 'integer',
            'version' => 'integer',
            'next_attempt_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    public function productionPlan(): BelongsTo
    {
        return $this->belongsTo(ProductionPlan::class, 'production_plan_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_id');
    }

    public function workshopSection(): BelongsTo
    {
        return $this->belongsTo(WorkshopSection::class, 'workshop_section_id');
    }
}
