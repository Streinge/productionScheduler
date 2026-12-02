<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {

        DB::statement('create unique index plans_current_unique on production_plans (is_current) where is_current = 1');

    }

    public function down(): void
    {
        DB::statement('drop index plans_current_unique');
    }
};
