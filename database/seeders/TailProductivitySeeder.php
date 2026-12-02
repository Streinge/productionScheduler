<?php

namespace Database\Seeders;

use App\Enums\ProductivityOperation;
use App\Support\DepartmentMap;
use App\Support\Planning\SectionProductivity;
use Illuminate\Database\Seeder;

/**
 * Фурнитура и упаковка по умолчанию — по 10 % от длительности пошива у каждого
 * пошивного участка (указание пользователя 2026-09-27): без них план на новой
 * базе не собирается, пока кто-то не заполнит десять полей руками.
 *
 * Сидер только досоздаёт недостающее, как `WorkshopSeeder`: значение, заданное
 * начальником производства, повторный запуск не трогает. Пошив не
 * проставляется — это рубли за смену конкретного участка, общего числа для него
 * нет.
 */
class TailProductivitySeeder extends Seeder
{
    /** Процент от длительности пошива; вместе фурнитура и упаковка дают прежние +20 %. */
    public const DEFAULT_PERCENT = 10;

    public function run(DepartmentMap $departments, SectionProductivity $productivity): void
    {
        foreach ($departments->sewingSections() as $section) {
            foreach (ProductivityOperation::tail() as $operation) {
                if ($productivity->actual($section, $operation) === null) {
                    $productivity->set($section, $operation, self::DEFAULT_PERCENT);
                }
            }
        }
    }
}
