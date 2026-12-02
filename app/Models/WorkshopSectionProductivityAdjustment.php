<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Поправка директора к производительности пошива рабочего участка.
 *
 * Хранится историей: новое значение — новая строка, прежняя теряет is_actual.
 * Кто поставил поправку — решение сервера (текущий пользователь), а не данные
 * из формы, поэтому entered_by_id и is_actual в $fillable не входят.
 */
class WorkshopSectionProductivityAdjustment extends Model
{
    protected $fillable = ['workshop_section_id', 'percent'];

    protected function casts(): array
    {
        return [
            'percent' => 'decimal:2',
            'is_actual' => 'boolean',
        ];
    }

    public function workshopSection(): BelongsTo
    {
        return $this->belongsTo(WorkshopSection::class, 'workshop_section_id');
    }

    public function enteredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'entered_by_id');
    }
}
