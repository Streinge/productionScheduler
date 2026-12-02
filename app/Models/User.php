<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\RoleCode;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;
    
    public function authorProductionOrders(): HasMany
    {
        return $this->hasMany(ProductionOrder::class, 'manager_id');
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'role_id');
    }

    public function hasRole(RoleCode ...$codes): bool
    {
        return $this->role !== null && in_array($this->role->code, $codes, true);
    }

    /** Распоряжается действующим планом: планирует, закрывает заказы, сохраняет. */
    public function isPlanner(): bool
    {
        return $this->hasRole(...RoleCode::planners());
    }

    /** Директор: всё, что у начальника производства, плюс поправки к производительности. */
    public function isDirector(): bool
    {
        return $this->hasRole(RoleCode::Director);
    }

    /** Ведёт заказы и работает со слепками плана. */
    /** НОП ставит отметку согласования за менеджера (решение 2026-09-22). */
    public function isSalesHead(): bool
    {
        return $this->hasRole(RoleCode::SalesHead);
    }

    public function isSales(): bool
    {
        return $this->hasRole(...RoleCode::sales());
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public static function getNameById(int $id): ?string
    {
        return static::whereKey($id)->value('name');
    }
}
