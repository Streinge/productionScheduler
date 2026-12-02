<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class Workshop extends Model
{
    use SoftDeletes, HasFactory;

    public const WORKSHOP_NAMES = [
        "Цех Ленинский" => "Ленинский",
        "Цех ЧТЗ" => "ЧТЗ",
        "Цех АМЗ" => "Поток АМЗ",
        "Трикотаж АМЗ" => "Трик АМЗ",
        "Трикотаж Коркино" => "Коркино",
        "Логотипы, этикетки, вышивка" => "Лого/вышив",
        "Распределение" => "Распредел",
        "Резерв"  => "Резерв"
    ];

    public const ACTUAL_WORKSHOP_NAMES = [
        "Цех Ленинский",
        "Цех ЧТЗ",
        "Цех АМЗ",
        "Трикотаж АМЗ",
        "Трикотаж Коркино",
        "Логотипы, этикетки, вышивка"
    ];

    protected $fillable = ["name", "icon_path", "sort_order", "short_name"];

    public function sections()
    {
        return $this->hasMany(WorkshopSection::class);
    }


}
