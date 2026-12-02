<?php

namespace App\Http\Middleware;

use App\Support\Import\OneCChangedOrders;
use App\Support\Planning\PlanningLock;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Действующая сессия планирования или null, если режим свободен.
     *
     * @return array<string, mixed>|null
     */
    private function planning(Request $request): ?array
    {
        $session = app(PlanningLock::class)->current();

        if ($session === null) {
            return null;
        }

        return [
            'id' => $session->id,
            'userId' => $session->user_id,
            'userName' => $session->user->name,
            'startedAt' => $session->started_at->format('H:i'),
            'isMine' => $request->user()?->id === $session->user_id
        ];
    }

    /** Две буквы для кружка в шапке: «Иванов Пётр» → «ИП». */
    private function initials(string $name): string
    {
        $letters = collect(preg_split('/\s+/u', trim($name)))
            ->filter()
            ->take(2)
            ->map(fn (string $part) => mb_strtoupper(mb_substr($part, 0, 1)));

        return $letters->implode('');
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            // Сообщение о том, чем кончилось действие: перечитали заказ из 1С,
            // и надо сказать, ушли ли причины разбора. Читается лениво, иначе
            // сессия трогалась бы на каждом запросе.
            'flash' => [
                'status' => fn () => $request->session()->get('status'),
                'orderReload' => fn () => $request->session()->get('orderReload'),
                // Итог загрузки заказов при входе: сбой 1С и «есть заказы на
                // разбор» — окна поверх первого экрана (решение 2026-10-05).
                'loadError' => fn () => $request->session()->get('loadError'),
                'reviewNotice' => fn () => $request->session()->get('reviewNotice', false)
            ],
            // Кто сейчас планирует. Нужно на каждом экране: остальным
            // показывается предупреждение о неактуальности данных, а второму
            // планирующему — что режим занят и кем.
            'planning' => fn () => $this->planning($request),
            'planOutdated' => fn () => \App\Models\ProductionOrder::query()->inWork()->whereNotNull('onec_changed_at')->exists(),
            // Окно «Заказы плана изменены в 1С» — только тем, кто планирует
            // (решение пользователя 2026-09-30).
            'oneCChanges' => fn () => $user?->can('planPlan')
                ? app(OneCChangedOrders::class)->unseen($request)
                : null,
            // Текущий пользователь есть на каждом экране: по роли рисуется
            // шапка и решается, показывать ли кнопку планирования.
            'auth' => [
                'user' => $user === null ? null : [
                    'id' => $user->id,
                    'name' => $user->name,
                    'initials' => $this->initials($user->name),
                    'role' => $user->role?->name,
                    'isPlanner' => $user->isPlanner(),
                    'isDirector' => $user->isDirector(),
                    'isSales' => $user->isSales()
                ]
            ]
        ];
    }
}
