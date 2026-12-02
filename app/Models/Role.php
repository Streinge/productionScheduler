<?php

namespace App\Models;

use App\Enums\RoleCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    protected $fillable = ['code', 'name', 'sort_order'];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    protected function casts(): array
    {
        return [
            'code' => RoleCode::class
        ];
    }

    public static function ofCode(RoleCode $code): ?self
    {
        return static::where('code', $code)->first();
    }
}
