<?php

namespace App\Models;

use App\Enums\NomenclatureKind;
use App\Enums\Unit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Nomenclature extends Model

{
    use HasFactory;
    
    protected $fillable = ['name', 'sku', 'kind', 'unit'];

    protected static function booted(): void
    {
        static::saving(function (Nomenclature $nomenclature) {
            $nomenclature->search_name = self::searchForm($nomenclature->name);
        });
    }

    /**
     * Вид, в котором название ищется: нижний регистр и «е» вместо «ё».
     *
     * Одно правило на запись колонки `search_name` и на строку запроса —
     * разойдись они, поиск молча перестал бы находить. «Ё» убирается, потому
     * что в названиях её то ставят, то нет: «черный» должен находить «чёрный».
     */
    public static function searchForm(string $text): string
    {
        return str_replace('ё', 'е', mb_strtolower($text));
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    public function materials()
    {
        return $this->hasMany(Material::class);
    }


    protected function casts(): array
    {
        return [
            'kind' => NomenclatureKind::class,
            'unit' => Unit::class
        ];
    }

}
