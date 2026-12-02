<?php

namespace App\Http\Middleware;

use App\Models\PlanningSession;
use App\Support\Planning\PlanningLock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Кнопки, меняющие план, пока идёт планирование.
 *
 * Решение пользователя 2026-09-24: пока один человек в режиме планирования,
 * всем остальным кнопки, меняющие план, запрещены. Правило держит сервер, а не
 * погашенные кнопки: открытая раньше страница или вторая вкладка иначе
 * испортили бы план молча.
 *
 * `planning:free` — пропускает, если режим свободен или занят мной.
 * `planning:mine` — пропускает, только если режим занят мной: так сохраняется
 * план, и сохранить его вне режима планирования нельзя.
 */
class EnsurePlanningAllows
{
    public function __construct(private readonly PlanningLock $lock) {}

    public function handle(Request $request, Closure $next, string $mode = 'free'): Response
    {
        $session = $this->lock->current();
        $mine = $session !== null && $session->user_id === $request->user()?->id;

        if ($mine || ($session === null && $mode === 'free')) {
            return $next($request);
        }

        $message = $session === null
            ? 'Сначала войдите в режим планирования'
            : $this->busyMessage($session);

        $status = $session === null ? 409 : 423;

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], $status);
        }

        return back()->withErrors(['planning' => $message]);
    }

    private function busyMessage(PlanningSession $session): string
    {
        return "Идёт планирование: планирует {$session->user->name} с "
            . $session->started_at->format('H:i');
    }
}
