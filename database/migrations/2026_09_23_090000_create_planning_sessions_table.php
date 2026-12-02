<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Сессия планирования: кто и с какого момента держит режим планирования.
 *
 * Режим планирования блокирует приложение (пункт E задания), и блокировка эта
 * не безымянная: начальников производства несколько, у директора те же права,
 * и остальным надо видеть, кто именно сейчас планирует.
 *
 * Строки не удаляются, а закрываются: по ним видно, кто и когда планировал и
 * чем кончил — сохранением, отменой или молчанием.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('planning_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->dateTime('started_at');
            // Последний признак жизни: по нему сессия и протухает, если
            // вкладку закрыли, а выйти из режима не успели.
            $table->dateTime('last_seen_at');
            $table->boolean('is_active')->default(false);
            $table->dateTime('released_at')->nullable();
            $table->string('release_reason')->nullable();
            $table->timestamps();
        });

        // Планирующий ровно один. Частичный уникальный индекс — тот же приём,
        // что у действующего плана; Blueprint частичные индексы не умеет.
        //
        // Флаг, а не `released_at is null`: в SQLite NULL не равен сам себе, и
        // уникальность по пустому значению пропустила бы сколько угодно строк.
        DB::statement('create unique index planning_sessions_active_unique
            on planning_sessions (is_active) where is_active = 1');
    }

    public function down(): void
    {
        DB::statement('drop index planning_sessions_active_unique');

        Schema::dropIfExists('planning_sessions');
    }
};
