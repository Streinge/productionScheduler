<?php

namespace App\Models;

use App\Enums\WorkshopSectionSchedule;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Seamstress extends Model
{
    use HasFactory;

    protected $fillable = [
        'workshop_section_id',
        'monthly_salary',
        'schedule',
        'schedule_anchor_date',
    ];

    protected function casts(): array
    {
        return [
            'monthly_salary' => 'decimal:2',
            'schedule' => WorkshopSectionSchedule::class,
            'schedule_anchor_date' => 'date',
        ];
    }

    public function workshopSection(): BelongsTo
    {
        return $this->belongsTo(WorkshopSection::class, 'workshop_section_id');
    }

    public function timesheetDays(): HasMany
    {
        return $this->hasMany(SeamstressTimesheetDay::class, 'seamstress_id');
    }
}
