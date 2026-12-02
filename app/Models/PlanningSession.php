<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Сессия планирования — кто держит режим планирования и с какого момента.
 *
 * Строки не удаляются: по ним видно, кто и когда планировал и чем кончил.
 * Действующая ровно одна — за этим следит частичный уникальный индекс.
 */
class PlanningSession extends Model
{
    use HasFactory;

    protected $fillable = [];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'released_at' => 'datetime',
            'is_active' => 'boolean'
        ];
    }
}
