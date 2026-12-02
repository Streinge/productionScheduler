<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('production_orders', function (Blueprint $table) {
            $table->dateTime('manual_start_at')->nullable();
            $table->dateTime('manual_end_at')->nullable();
            $table->unsignedInteger('manual_schedule_version')->default(0);
            $table->string('manual_source_signature', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('production_orders', fn (Blueprint $table) => $table->dropColumn([
            'manual_start_at', 'manual_end_at', 'manual_schedule_version', 'manual_source_signature',
        ]));
    }
};
