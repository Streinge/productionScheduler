<?php

namespace App\Http\Controllers;

use App\Models\ProductionOrder;
use App\Support\Import\OrderImport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use App\Support\Planning\PlanningLock;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * Загрузка новых заказов из 1С при входе НПР и директора (решение
 * пользователя 2026-10-05).
 *
 * Вход ждёт 1С: экран загрузки показывает анимацию и вызывает `load()`, а уже
 * по её итогу открывается разбор заказов — если есть заказы, без которых план
 * не собрать, — или диаграмма. Раньше загрузка шла в фоне после ответа на
 * вход, и свежие заказы на разбор узнавались только при следующем входе.
 */
class OrderLoadController extends Controller
{
    /** Чтение 1С бывает долгим, а `max_execution_time` на сервере — 120 с. */
    private const TIME_LIMIT = 300;

    public function show(): Response
    {
        return Inertia::render('LoadingOrders');
    }

    public function reload(Request $request, OrderImport $import, PlanningLock $lock): RedirectResponse|JsonResponse
    {
        if ($lock->current() !== null) {
            return $this->reloadResult($request, [
                'title' => 'Обновление заказов недоступно',
                'text' => 'Сначала завершите режим планирования. Затем перечитайте заказы из 1С.',
                'tone' => 'error'
            ]);
        }

        set_time_limit(self::TIME_LIMIT);
        try {
            $counts = $import->sinceSetting(includeExisting: true) ?? ['created' => 0, 'updated' => 0, 'closed' => 0];
        } catch (Throwable $exception) {
            report($exception);
            return $this->reloadResult($request, [
                'title' => 'Не удалось полностью обновить заказы',
                'text' => 'Ошибка чтения 1С. Часть заказов могла обновиться. Повторите загрузку; до её завершения данные могут быть неактуальны.',
                'tone' => 'error'
            ]);
        }

        $review = ProductionOrder::query()->blockingPlan()->count();
        $changed = ProductionOrder::query()->inWork()->whereNotNull('onec_changed_at')->count();
        $text = "Новых заказов: {$counts['created']}. Обновлено: {$counts['updated']}. Закрыто: {$counts['closed']}.";
        $text .= $review > 0
            ? "\nЗаказов на разбор: {$review}. Разберите их перед обновлением плана."
            : "\nЗаказов на разбор нет.";
        if ($changed > 0) {
            $text .= "\nИзменены в 1С и ждут подтверждения в плане: {$changed}.";
        }
        $text .= "\nДействующий план автоматически не пересобирался.";

        return $this->reloadResult($request, [
            'title' => 'Заказы успешно перезагружены',
            'text' => $text,
            'tone' => 'success'
        ]);
    }

    private function reloadResult(Request $request, array $result): RedirectResponse|JsonResponse
    {
        $url = $result['title'] === 'Обновление заказов недоступно'
            ? url()->previous()
            : route('orders.review');

        // Результат прямо в ответе: фоновый опрос не сможет поглотить flash
        // между окончанием импорта и открытием экрана разбора.
        if ($request->expectsJson()) {
            return response()->json(['result' => $result, 'url' => $url]);
        }

        return redirect()->to($url)->with('orderReload', $result);
    }

    public function load(Request $request, OrderImport $import, PlanningLock $lock): JsonResponse
    {
        set_time_limit(self::TIME_LIMIT);

        try {
            $import->sinceSetting(includeExisting: true);
        } catch (Throwable $exception) {
            // Сбой 1С не мешает войти: открывается то, что уже есть в базе, и
            // окно с ошибкой (решение пользователя 2026-10-05).
            Log::error("Загрузка заказов из 1С при входе упала: {$exception->getMessage()}");
            $request->session()->flash('loadError', $exception->getMessage());
        }

        if (ProductionOrder::query()->blockingPlan()->exists()) {
            $request->session()->flash('reviewNotice', true);

            return response()->json(['url' => route('orders.review')]);
        }

        if (ProductionOrder::query()->inWork()->whereNotNull('onec_changed_at')->exists()) {
            $lock->start($request->user());

            return response()->json(['url' => route('plan.show')]);
        }

        return response()->json([
            'url' => $request->session()->pull('url.intended', route('plan.show'))
        ]);
    }
}
