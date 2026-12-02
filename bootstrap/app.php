<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use App\Http\Middleware\EnsurePlanningAllows;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LogHttpRequest;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(LogHttpRequest::class);
        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);

        $middleware->alias([
            'planning' => EnsurePlanningAllows::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // QueryException::getMessage() включает bindings: не копируем планы и сессии в laravel.log.
        $exceptions->report(function (\Illuminate\Database\QueryException $exception): void {
            app(\App\Support\OperationLog::class)->event('database.failed', [
                'connection' => $exception->getConnectionName(),
                'sql' => \App\Support\TrafficLogger::template($exception->getSql()),
                'sqlstate' => $exception->errorInfo[0] ?? $exception->getCode(),
                'driver_code' => $exception->errorInfo[1] ?? null,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ], 'error');
        })->stop();
        // Ответ на XHR должен быть JSON, а не редиректом: экран плана шлёт
        // пересчёт раскладки обычным запросом из браузера, и ошибку валидации
        // ему надо прочитать, а не получить страницу.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
