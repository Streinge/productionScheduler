<?php

namespace Database\Seeders;

use App\Enums\RoleCode;
use App\Models\Role;
use Illuminate\Database\Seeder;

/**
 * Список ролей принадлежит коду, как и справочник цехов: сидер досоздаёт
 * недостающие и не трогает уже заведённые.
 */
class RoleSeeder extends Seeder
{
    public function run(): void
    {
        $order = 10;

        foreach (RoleCode::cases() as $code) {
            Role::firstOrCreate(
                ['code' => $code],
                ['name' => $code->label(), 'sort_order' => $order]
            );

            $order += 10;
        }
    }
}
