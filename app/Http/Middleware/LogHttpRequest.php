<?php

namespace App\Http\Middleware;

use App\Support\OperationLog;
use App\Support\TrafficLogger;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class LogHttpRequest
{
    public function handle(Request $request, Closure $next): Response
    {
        // В тестах и долгоживущем процессе один контейнер обслуживает несколько запросов.
        app()->forgetInstance(OperationLog::class);
        $log = app(OperationLog::class);
        $request->attributes->set('operation_id', $log->id);
        $previousContext = (array) Log::sharedContext();
        Log::shareContext(['operation_id' => $log->id]);
        $started = microtime(true);
        $status = 500;
        $planAction = $request->isMethod('POST')
            && ($request->is('plan/save') || $request->is('plan/variant/*/approve'));

        try {
            if ($planAction) {
                $log->event('plan.request.started', ['path' => $request->path()]);
            }
            $response = $next($request);
            $status = $response->getStatusCode();
            $response->headers->set('X-Operation-ID', $log->id);

            return $response;
        } catch (Throwable $exception) {
            $context = ['exception' => $exception::class];
            if ($exception instanceof QueryException) {
                $context['connection'] = $exception->getConnectionName();
                $context['sql'] = TrafficLogger::template($exception->getSql());
            }
            $log->event('request.failed', $context, 'error');
            throw $exception;
        } finally {
            if (config('logging.output_enabled')) {
                $log->summary();
                $log->event('http.completed', [
                    'method' => $request->method(),
                    'path' => $request->path(),
                    'status' => $status,
                    'milliseconds' => round((microtime(true) - $started) * 1000, 1),
                    'user_id' => $request->user()?->getAuthIdentifier(),
                ], $status >= 500 ? 'error' : 'info', 'http');
            }
            if ($planAction) {
                $log->event('plan.request.completed', [
                    'status' => $status,
                    'user_id' => $request->user()?->getAuthIdentifier(),
                ], $status >= 400 ? 'warning' : 'info');
            }
            Log::withoutContext(['operation_id']);
            Log::flushSharedContext();
            Log::shareContext($previousContext);
        }
    }
}
