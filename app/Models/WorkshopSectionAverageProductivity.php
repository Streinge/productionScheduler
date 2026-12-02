<?php

namespace App\Models;

use App\Enums\ProductivityMeasure;
use App\Enums\ProductivityOperation;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkshopSectionAverageProductivity extends Model
{
    use HasFactory;

    protected $fillable = ["workshop_section_id", "operation", "measure", "is_actual",
        "updated_head_production_at", "productivity"];

    public function workshopSection(): BelongsTo
    {
        return $this->belongsTo(WorkshopSection::class, "workshop_section_id");
    }

    protected function casts(): array
    {
        return [
            'operation' => ProductivityOperation::class,
            'measure' => ProductivityMeasure::class,
            'is_actual' => 'boolean',
            'updated_head_production_at' => 'date'
        ];
    }

    /**
     * Действующая строка участка по одной операции.
     */
    public static function actualFor(
        int $sectionId,
        ProductivityOperation $operation = ProductivityOperation::Sewing
    ): ?self {
        return static::where("workshop_section_id", $sectionId)
            ->where('operation', $operation)
            ->where('is_actual', true)
            ->first();
    }

    public static function getProductivityBySectionId(
        int $sectionId,
        ProductivityOperation $operation = ProductivityOperation::Sewing
    ): ?int {
        return static::where("workshop_section_id", $sectionId)
            ->where('operation', $operation)
            ->where('is_actual', true)
            ->value('productivity');
    }


}
