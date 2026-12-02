<?php

namespace App\Http\Controllers;

use App\Enums\PlanningRelease;
use App\Models\PlanningSession;
use App\Support\Planning\PlanningLock;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Режим планирования: вход, признак жизни, выход.
 *
 * Режим занят одним человеком на всё приложение (пункт E задания). Остальные
 * видят, кто планирует и с какого времени, — блокировка не должна быть
 * безымянной: начальников производства несколько, и у директора те же права.
 */
class PlanningController extends Controller
{
    public function __construct(private readonly PlanningLock $lock) {}

    /**
     * Кто сейчас планирует — для опроса со всех экранов.
     *
     * Только читает: признак жизни планирующего — его собственный пульс, а
     * опрос остальных сессию не продлевает.
     */
    public function show(Request $request): JsonResponse
    {
        $session = $this->lock->current();

        return response()->json([
            'planning' => $session === null ? null : $this->state($session, $request)
        ]);
    }

    /** «Планирование»: занять режим. */
    public function start(Request $request): JsonResponse
    {
        $session = $this->lock->start($request->user());

        if ($session === null) {
            return $this->busy();
        }

        return response()->json([
            'planning' => $this->state($session, $request),
            'timeoutMinutes' => $this->lock->timeoutMinutes()
        ]);
    }

    /**
     * «Я жив»: браузер планирующего подтверждает, что за экраном сидят.
     *
     * Без этого сессия протухает по таймауту, и режим освобождается сам —
     * иначе закрытая вкладка держала бы приложение заблокированным навсегда.
     */
    public function heartbeat(Request $request): JsonResponse
    {
        $session = $this->lock->current();

        if ($session === null || $session->user_id !== $request->user()->id) {
            return $this->busy();
        }

        $this->lock->touch($session);

        return response()->json(['planning' => $this->state($session, $request)]);
    }

    /**
     * Выход из режима.
     *
     * Причина приходит с фронта и различает два случая: вышли, сохранив план,
     * или вышли, бросив правки. Третью причину — бездействие — ставит сервер
     * сам, когда сессия протухает.
     */
    public function stop(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'in:saved,cancelled']
        ]);

        $reason = PlanningRelease::from($data['reason'] ?? PlanningRelease::Cancelled->value);

        if (! $this->lock->release($request->user(), $reason)) {
            return $this->busy();
        }

        return response()->json(['planning' => null]);
    }

    /**
     * Режим занят кем-то другим — говорим, кем именно.
     */
    private function busy(): JsonResponse
    {
        $session = $this->lock->current();

        if ($session === null) {
            return response()->json([
                'message' => 'Режим планирования уже отпущен — обновите страницу',
                'planning' => null
            ], 409);
        }

        return response()->json([
            'message' => "Планирует {$session->user->name} с "
                . $session->started_at->format('H:i')
                . ' — режим занят',
            'planning' => $this->state($session, null)
        ], 409);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(PlanningSession $session, ?Request $request): array
    {
        $session->loadMissing('user');

        return [
            'id' => $session->id,
            'userId' => $session->user_id,
            'userName' => $session->user->name,
            'startedAt' => $session->started_at->format('H:i'),
            'isMine' => $request?->user()?->id === $session->user_id
        ];
    }
}
