<?php

namespace App\Support\Planning;

use App\Enums\PlanningRelease;
use App\Models\PlanningSession;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Режим планирования: один планирующий на всё приложение.
 *
 * Пока режим занят, остальным показывается предупреждение о неактуальности
 * данных, а второй начальник производства войти не может. Блокировка не
 * безымянная: видно, кто именно планирует и с какого времени, — начальников
 * производства несколько, и у директора те же права.
 *
 * Сессия протухает по молчанию: вкладку закрыли, компьютер выключили — и
 * режим не остался бы занятым навсегда. Протухшая сессия закрывается лениво,
 * при первом же обращении к локу, поэтому отдельного крона не нужно.
 */
final class PlanningLock
{
    /** Действующая сессия или null, если режим свободен. */
    public function current(): ?PlanningSession
    {
        $session = PlanningSession::where('is_active', true)->with('user')->first();

        if ($session === null) {
            return null;
        }

        if ($this->isStale($session)) {
            $this->close($session, PlanningRelease::Timeout);

            return null;
        }

        return $session;
    }

    /**
     * Занять режим планирования.
     *
     * Повторный вход того же человека — не ошибка: он мог перезагрузить
     * страницу или открыть её во второй вкладке. Занято другим — null, и
     * вызывающий сам решает, что сказать.
     */
    public function start(User $user): ?PlanningSession
    {
        return DB::transaction(function () use ($user) {
            $current = $this->current();

            if ($current !== null) {
                if ($current->user_id !== $user->id) {
                    return null;
                }

                $this->touch($current);

                return $current;
            }

            $session = new PlanningSession();

            $session->user_id = $user->id;
            $session->started_at = now();
            $session->last_seen_at = now();
            $session->is_active = true;
            $session->save();

            return $session;
        });
    }

    /** Признак жизни: без него сессия протухнет по таймауту. */
    public function touch(PlanningSession $session): void
    {
        $session->last_seen_at = now();
        $session->save();
    }

    /**
     * Отпустить режим.
     *
     * Отпускает только свою сессию: иначе менеджер, промахнувшись запросом,
     * снимал бы блокировку у начальника производства.
     */
    public function release(User $user, PlanningRelease $reason): bool
    {
        $session = $this->current();

        if ($session === null || $session->user_id !== $user->id) {
            return false;
        }

        $this->close($session, $reason);

        return true;
    }

    /** Через сколько минут молчания сессия считается брошенной. */
    public function timeoutMinutes(): int
    {
        return max(1, (int) config('plan.planning_timeout_minutes'));
    }

    private function isStale(PlanningSession $session): bool
    {
        return $session->last_seen_at->lt(now()->subMinutes($this->timeoutMinutes()));
    }

    private function close(PlanningSession $session, PlanningRelease $reason): void
    {
        $session->is_active = false;
        $session->released_at = now();
        $session->release_reason = $reason;
        $session->save();
    }
}
