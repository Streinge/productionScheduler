<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ProductionOrderArchive extends Model
{
    use HasFactory;

    protected $fillable = [
        "production_order_id",
        "workshop_section_id",
        "sewing_start_at",
        "sewing_end_at",
        "ready_at",
        "closed_by_id"
        ];

    public function workshopSection(): BelongsTo
    {
        return $this->belongsTo(WorkshopSection::class, 'workshop_section_id');
    }

    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_id');
    }

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }



    public function casts(): array
    {
        return [
            "sewing_start_at" => "datetime",
            "sewing_end_at"  => "datetime",
            "ready_at"  => "datetime"
        ];


    }


}
