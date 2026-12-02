<?php

namespace App\Support;

use Illuminate\Database\Events\QueryExecuted;

/** Обычный режим: сводка и медленные запросы. Трассировка без параметров SQL. */
class TrafficLogger
{
    public function logQuery(QueryExecuted $event): void
    {
        $slow = $event->time >= (float) config('logging.slow_query_ms', 500);
        $log = app(OperationLog::class);
        $log->query($event->connectionName, $event->time, $slow);

        if (! $slow && ! config('logging.sql_trace_enabled', false)) {
            return;
        }

        $log->event($slow ? 'database.slow_query' : 'database.query', [
            'connection' => $event->connectionName,
            'milliseconds' => $event->time,
            'sql' => self::template($event->sql),
        ], $slow ? 'warning' : 'info', $event->connectionName === 'onec' ? 'onec' : 'sql');
    }

    public static function template(string $sql): string
    {
        // Скрываем строковые литералы даже у непараметризованного запроса.
        $sql = preg_replace("/'(?:''|[^'])*'/s", '?', $sql);

        return mb_substr(trim(preg_replace('/\\s+/u', ' ', $sql)), 0, 2000);
    }
}
