<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('workshop_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId("workshop_id")->constrained()->restrictOnDelete();
            $table->string("name");
            $table->unsignedInteger("sort_order")->default(0);
            $table->softDeletes();
            $table->timestamps();

            $table->unique(["workshop_id", "name"]);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('workshop_sections');
    }
};
