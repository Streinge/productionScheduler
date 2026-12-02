<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seamstress_timesheet_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('seamstress_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->decimal('amount', 10, 2);
            $table->timestamps();

            $table->unique(['seamstress_id', 'work_date']);
            $table->index('work_date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('seamstress_timesheet_days');
    }
};
