<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('nomenclatures', function (Blueprint $table) {
            $table->string('search_name')->nullable()->after('name');
        });

        DB::table('nomenclatures')->orderBy('id')->each(function (object $row) {
            DB::table('nomenclatures')
                ->where('id', $row->id)
                ->update(['search_name' => mb_strtolower($row->name)]);
        });
    }

    public function down(): void
    {
        Schema::table('nomenclatures', function (Blueprint $table) {
            $table->dropColumn('search_name');
        });
    }
};
