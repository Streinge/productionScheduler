<?php

namespace App\Http\Controllers;

use App\Enums\PlanningRelease;
use App\Support\Maintenance\LoginHousekeeping;
use App\Support\Planning\PlanningLock;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

use function Illuminate\Support\defer;

class LoginController extends Controller
{
    /** Сколько попыток входа разрешено до паузы. */
    private const ATTEMPTS = 5;

    /** Пауза после исчерпания попыток, в секундах. */
    private const LOCKOUT = 60;

    public function show(Request $request): Response
    {
        return Inertia::render('Login', ['idleLogout' => $request->boolean('inactive')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'login' => ['required', 'string'],
            'password' => ['required', 'string']
        ]);

        $this->ensureIsNotRateLimited($request);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            RateLimiter::hit($this->throttleKey($request), self::LOCKOUT);

            throw ValidationException::withMessages([
                'login' => 'Неверный логин или пароль'
            ]);
        }

        RateLimiter::clear($this->throttleKey($request));

        // Новый идентификатор сессии при входе — от подмены чужой сессии.
        $request->session()->regenerate();

        if ($request->user()->can('planPlan')) {
            defer(fn () => app(LoginHousekeeping::class)->runOncePerDay());

            // Новые заказы из 1С — при каждом входе, и вход их ждёт: экран
            // загрузки, потом разбор или диаграмма (решение пользователя
            // 2026-10-05, отменяет загрузку в фоне от 2026-10-03).
            return redirect()->route('orders.loading');
        }

        return redirect()->intended(route('plan.show'));
    }

    /**
     * Выход отпускает и режим планирования этого человека — без сохранения,
     * как «Выйти без сохранения». Иначе режим висит на ушедшем до таймаута, и
     * следующий вошедший планировать не может (найдено 2026-10-03).
     */
    public function destroy(Request $request, PlanningLock $lock): RedirectResponse
    {
        if ($request->user() !== null) {
            $lock->release($request->user(), PlanningRelease::Cancelled);
        }

        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login', $request->boolean('idle') ? ['inactive' => 1] : []);
    }

    /**
     * Защита от перебора: считаем попытки по паре «логин + адрес».
     *
     * @throws ValidationException
     */
    private function ensureIsNotRateLimited(Request $request): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey($request), self::ATTEMPTS)) {
            return;
        }

        $seconds = RateLimiter::availableIn($this->throttleKey($request));

        throw ValidationException::withMessages([
            'login' => "Слишком много попыток. Повторите через {$seconds} с."
        ]);
    }

    private function throttleKey(Request $request): string
    {
        return Str::transliterate(Str::lower((string) $request->input('login')) . '|' . $request->ip());
    }
}
