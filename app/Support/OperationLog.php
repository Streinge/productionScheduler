<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/** Один экземпляр на запрос/команду. Без содержимого заказов и параметров SQL. */
final class OperationLog
{
    public readonly string $id;

    private array $queries = [];

    private array $plan = [];

    private array $decisions = [];

    private bool $planResultLogged = false;

    private array $orders = [];

    private array $comResults = [];

    private array $comConnection = [];

    private float $startedAt;

    public function __construct()
    {
        $this->id = (string) Str::uuid();
        $this->startedAt = microtime(true);
    }

    public function event(string $event, array $context = [], string $level = 'info', string $channel = 'operations'): void
    {
        if (in_array($event, ['plan.save.validated', 'plan.database.begin', 'plan.request.started'], true)) {
            $this->plan = [...$this->plan, ...$context];
        } elseif ($event === 'plan.order.decision') {
            $this->decisions[] = $context;
        } elseif (in_array($event, ['plan.save.rejected', 'plan.variant.rejected'], true)) {
            $this->plan = [...$this->plan, ...$context];
        }

        if ($event === 'onec.order.write_required') {
            $this->orders[$context['order_year'].'/'.$context['order_number']] = $context;
        } elseif ($event === 'onec.com.connecting') {
            $this->comConnection = $context;
        }
        $orderKey = isset($context['order_year'], $context['order_number'])
            ? $context['order_year'].'/'.$context['order_number'] : null;
        if (in_array($event, ['onec.com.write_returned', 'onec.com.failed'], true)) {
            $context = [...$this->comConnection, ...($this->orders[$orderKey] ?? []), ...$context];
            $this->comResults[$orderKey] = true;
        }

        $detailed = (bool) config('logging.diagnostics_enabled', false);
        if (in_array($event, ['plan.saved', 'plan.variant.approved', 'plan.database.rolled_back'], true)) {
            $context = [...$this->plan, 'decisions' => $this->decisions, ...$context];
            $context['milliseconds'] = round((microtime(true) - $this->startedAt) * 1000, 1);
            $this->planResultLogged = true;
        }
        if (! $detailed) {
            if ($event === 'plan.request.completed') {
                if ($this->planResultLogged) {
                    return;
                }
                $event = 'plan.not_saved';
                $context = [...$this->plan, 'decisions' => $this->decisions, ...$context];
                $level = 'warning';
            } elseif ($event === 'http.completed') {
                if (($context['status'] ?? 200) < 500) {
                    return;
                }
                $event = 'http.failed';
                $channel = 'operations';
            } elseif ($event === 'onec.order.failed' && isset($this->comResults[$orderKey])) {
                // Ошибка COM уже записана со стадией и временем — не повторяем её.
                return;
            } elseif ($event === 'database.query' && config('logging.sql_trace_enabled', false)) {
                // SQL-трассировка включается отдельно и не содержит bindings.
            } elseif (! in_array($event, [
                'plan.saved', 'plan.variant.approved', 'plan.database.rolled_back',
                'onec.com.write_returned', 'onec.com.failed', 'onec.order.failed',
                'onec.order.skipped', 'onec.read.failed', 'database.failed',
                'database.slow_query', 'request.failed',
            ], true)) {
                return;
            }
        }
        Log::channel($channel)->log($level, $event, ['operation_id' => $this->id, ...$context]);
    }

    public function query(string $connection, float $milliseconds, bool $slow): void
    {
        if (! config('logging.diagnostics_enabled', false)) {
            return;
        }
        $stats = $this->queries[$connection] ?? ['count' => 0, 'milliseconds' => 0, 'slow' => 0];
        $stats['count']++;
        $stats['milliseconds'] += $milliseconds;
        $stats['slow'] += (int) $slow;
        $this->queries[$connection] = $stats;
    }

    public function summary(): void
    {
        foreach ($this->queries as $connection => $stats) {
            $stats['milliseconds'] = round($stats['milliseconds'], 1);
            $this->event('database.summary', ['connection' => $connection, ...$stats]);
        }
        $this->queries = [];
    }

    /** Откат SQLite не отменяет уже выполненные записи COM. */
    public function transaction(callable $callback, array $context = []): mixed
    {
        $this->event('plan.database.begin', $context);
        try {
            $result = DB::transaction($callback);
        } catch (Throwable $exception) {
            $this->event('plan.database.rolled_back', [
                ...$context,
                'exception' => $exception::class,
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'onec_may_have_changes' => true,
            ], 'error');
            throw $exception;
        }
        $this->event('plan.database.committed', $context);

        return $result;
    }
}
