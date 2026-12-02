<?php

use App\Http\Controllers\LoginController;
use App\Http\Controllers\OneCChangesController;
use App\Http\Controllers\OrderLoadController;
use App\Http\Controllers\OrderReviewController;
use App\Http\Controllers\PlanController;
use App\Http\Controllers\PlanExportController;
use App\Http\Controllers\PlanHistoryController;
use App\Http\Controllers\PlanningController;
use App\Http\Controllers\ProductivityAdjustmentController;
use App\Http\Controllers\ProductSearchController;
use App\Http\Controllers\SeamstressController;
use App\Http\Controllers\SectionProductivityController;
use App\Http\Controllers\TimesheetController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/basePlan');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'show'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);
});

Route::middleware('auth')->group(function () {
    // После сна вкладки серверная сессия могла истечь: получаем свежий CSRF
    // перед выходом, в том числе если вход восстановлен remember-cookie.
    Route::get('/session/csrf-token', fn () => response()
        ->json(['token' => csrf_token()])
        ->header('Cache-Control', 'no-store, private'));
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    // Диаграмму видят и планирующие, и продажи: менеджер двигает заказы у
    // себя, не трогая действующий план. Человек без роли не видит ничего.
    Route::middleware('can:viewPlan')->group(function () {
        Route::get('/basePlan', [PlanController::class, 'show'])->name('plan.show');

        // Опрос «кто планирует»: надпись о планировании видят все, кроме
        // самого планирующего, без перезагрузки страницы.
        Route::get('/planning/state', [PlanningController::class, 'show'])->name('planning.state');

        // История согласованных изменений видна всем (пункт 8 задания).
        Route::get('/plan/history', [PlanHistoryController::class, 'show'])->name('plan.history');
        Route::get('/plan/closed', [PlanController::class, 'closed'])->name('plan.closed');
        Route::post('/plan/preview', [PlanController::class, 'preview'])
            ->middleware('planning:free')
            ->name('plan.preview');

        // Вариант плана: любой менеджер сохраняет своё состояние диаграммы и
        // получает на него ссылку (пункт 5 задания). Действующий план при этом
        // не меняется.
        Route::post('/plan/variant', [PlanController::class, 'variant'])
            ->middleware('planning:free')
            ->name('plan.variant');
        Route::get('/plan/variant/{variant}', [PlanController::class, 'show'])
            ->name('plan.variant.show');
        // Отметка «согласен» на чужом варианте (пункт 6 задания).
        Route::post('/plan/variant/{variant}/agree', [PlanController::class, 'agree'])
            ->middleware('planning:free')
            ->name('plan.variant.agree');
        // НОП отмечает за менеджера (решение пользователя 2026-09-22).
        Route::post('/plan/variant/{variant}/agree-for/{user}', [PlanController::class, 'agreeFor'])
            ->middleware('planning:free')
            ->name('plan.variant.agreeFor');

        // Изделие для возможного заказа: сначала ищем у себя.
        Route::get('/products/search', [ProductSearchController::class, 'local'])
            ->name('products.search');
        // Нет у нас — ищем в справочнике номенклатуры 1С.
        Route::get('/products/search-1c', [ProductSearchController::class, 'oneC'])
            ->name('products.search.onec');
        // Выбранное в 1С изделие заводится у нас: номенклатура, продукт «Базовая»
        // и цена — из 1С, а если там её нет, то введённая менеджером.
        Route::post('/products/from-1c', [ProductSearchController::class, 'fromOneC'])
            ->name('products.from.onec');
        // Выбрано наше изделие: цена сверяется с 1С — у неё приоритет.
        Route::post('/products/{product}/pick', [ProductSearchController::class, 'pickOurs'])
            ->name('products.pick');
    });

    // Сохранение — это утверждение плана, и оно только у начальника
    // производства и директора. Разбор заказов — там же: пока он не закончен,
    // заказы последнего прихода не видит никто.
    Route::middleware('can:planPlan')->group(function () {
        Route::post('/orders/card', [\App\Http\Controllers\OrderCardController::class, 'show'])->name('orders.card');
        Route::post('/plan/save', [PlanController::class, 'save'])
            ->middleware('planning:mine')
            ->name('plan.save');

        // Вариант становится основным только рукой начальника производства
        // и только когда согласны все менеджеры (пункт 8 задания).
        Route::post('/plan/variant/{variant}/approve', [PlanController::class, 'approve'])
            ->middleware('planning:free')
            ->name('plan.variant.approve');
        // Вход НПР и директора: экран загрузки ждёт новые заказы из 1С, потом
        // ведёт на разбор или на диаграмму (решение пользователя 2026-10-05).
        Route::get('/orders/loading', [OrderLoadController::class, 'show'])->name('orders.loading');
        Route::post('/orders/load', [OrderLoadController::class, 'load'])->name('orders.load');
        Route::post('/orders/reload', [OrderLoadController::class, 'reload'])->name('orders.reload');
        Route::get('/orders/review', [OrderReviewController::class, 'show'])->name('orders.review');

        Route::post('/orders/{order}/archive', [OrderReviewController::class, 'archive'])
            ->name('orders.archive');
        Route::post('/orders/{order}/return', [OrderReviewController::class, 'returnFromArchive'])
            ->name('orders.return');
        Route::post('/orders/{order}/refresh', [OrderReviewController::class, 'refresh'])
            ->name('orders.refresh');
        Route::post('/orders/{order}/one-time-cost', [OrderReviewController::class, 'oneTimeCost'])
            ->name('orders.oneTimeCost');
        Route::post('/orders/{order}/sewing-cost', [OrderReviewController::class, 'sewingCost'])
            ->name('orders.sewingCost');

        // «Понятно» в окне о заказах плана, изменённых в 1С.
        Route::post('/orders/onec-changes/seen', [OneCChangesController::class, 'seen'])
            ->name('orders.onecChanges.seen');

        // Конец разбора: план пересобирается и становится действующим — только
        // после этого заказы последнего прихода видны остальным.
        Route::post('/orders/review/finish', [OrderReviewController::class, 'finish'])
            ->middleware('planning:free')
            ->name('orders.review.finish');

        // Режим планирования занят одним человеком на всё приложение.
        Route::post('/planning/start', [PlanningController::class, 'start'])->name('planning.start');
        Route::post('/planning/heartbeat', [PlanningController::class, 'heartbeat'])
            ->name('planning.heartbeat');
        Route::post('/planning/stop', [PlanningController::class, 'stop'])->name('planning.stop');

        // Лист плана участка для начальника цеха — PDF или XLSX.
        Route::get('/plan/export/{section}/{format}', [PlanExportController::class, 'download'])
            ->whereIn('format', ['pdf', 'xlsx'])
            ->name('plan.export');

        // Без производительности участков план не собирается вообще.
        Route::get('/sections/productivity', [SectionProductivityController::class, 'show'])
            ->name('sections.productivity');
        Route::post('/sections/productivity', [SectionProductivityController::class, 'store'])
            ->name('sections.productivity.store');
        Route::post('/sections/productivity/mode', [SectionProductivityController::class, 'setMode'])
            ->name('sections.productivity.mode');

        Route::get('/seamstresses', [SeamstressController::class, 'show'])->name('seamstresses');
        Route::post('/seamstresses/load', [SeamstressController::class, 'load'])->name('seamstresses.load');
        Route::post('/seamstresses', [SeamstressController::class, 'store'])->name('seamstresses.store');
        Route::delete('/seamstresses/{seamstress}', [SeamstressController::class, 'destroy'])
            ->name('seamstresses.destroy');
        Route::post('/seamstresses/{seamstress}', [SeamstressController::class, 'update'])
            ->name('seamstresses.update');

        Route::get('/timesheet', [TimesheetController::class, 'show'])->name('timesheet');
        Route::post('/timesheet', [TimesheetController::class, 'store'])->name('timesheet.store');
        Route::post('/timesheet/transfer', [TimesheetController::class, 'transfer'])->name('timesheet.transfer');
    });

    // Панель директора: поправка к производительности пошива участков.
    Route::middleware('can:adjustProductivity')->group(function () {
        Route::get('/sections/adjustments', [ProductivityAdjustmentController::class, 'show'])
            ->name('sections.adjustments');
        Route::post('/sections/adjustments', [ProductivityAdjustmentController::class, 'store'])
            ->name('sections.adjustments.store');
    });
});
