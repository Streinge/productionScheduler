<?php

use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\SyslogUdpHandler;
use Monolog\Processor\PsrLogMessageProcessor;

return [

    /*
    |--------------------------------------------------------------------------
    | Default Log Channel
    |--------------------------------------------------------------------------
    |
    | This option defines the default log channel that is utilized to write
    | messages to your logs. The value provided here should match one of
    | the channels present in the list of "channels" configured below.
    |
    */

    'default' => env('LOG_CHANNEL', 'stack'),

    /*
    |--------------------------------------------------------------------------
    | Deprecations Log Channel
    |--------------------------------------------------------------------------
    |
    | This option controls the log channel that should be used to log warnings
    | regarding deprecated PHP and library features. This allows you to get
    | your application ready for upcoming major versions of dependencies.
    |
    */

    'deprecations' => [
        'channel' => env('LOG_DEPRECATIONS_CHANNEL', 'null'),
        'trace' => env('LOG_DEPRECATIONS_TRACE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Log Channels
    |--------------------------------------------------------------------------
    |
    | Here you may configure the log channels for your application. Laravel
    | utilizes the Monolog PHP logging library, which includes a variety
    | of powerful log handlers and formatters that you're free to use.
    |
    | Available drivers: "single", "daily", "slack", "syslog",
    |                    "errorlog", "monolog", "custom", "stack"
    |
    */

    'channels' => [

        'operations' => [
            'driver' => 'daily',
            'path' => storage_path('logs/output/operations.log'),
            'level' => 'info',
            'days' => 0,
            'replace_placeholders' => true,
        ],

        'stack' => [
            'driver' => 'stack',
            'channels' => explode(',', (string) env('LOG_STACK', 'single')),
            'ignore_exceptions' => false,
        ],

        'single' => [
            'driver' => 'single',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        'daily' => [
            'driver' => 'daily',
            'path' => storage_path('logs/laravel.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => env('LOG_DAILY_DAYS', 14),
            'replace_placeholders' => true,
        ],

        /*
        | Три канала ниже пишут в storage/logs/output — каталог, который мы смотрим
        | руками во время разработки. Файлы дневные: имя получает дату
        | (sql-2026-09-20.log), поэтому за день выходит по одному файлу на
        | канал.
        |
        | 'days' => 0 означает «Laravel сам старые файлы не удаляет»: чисткой
        | занимается команда logs:prune, чтобы у этой работы был один
        | исполнитель, а не два.
        */

        'sql' => [
            'driver' => 'daily',
            'path' => storage_path('logs/output/sql.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => 0,
            'replace_placeholders' => true,
        ],

        'onec' => [
            'driver' => 'daily',
            'path' => storage_path('logs/output/onec.log'),
            // Решения и подтверждения COM нужны даже при LOG_LEVEL=warning.
            'level' => 'info',
            'days' => 0,
            'replace_placeholders' => true,
        ],

        'http' => [
            'driver' => 'daily',
            'path' => storage_path('logs/output/http.log'),
            'level' => env('LOG_LEVEL', 'debug'),
            'days' => 0,
            'replace_placeholders' => true,
        ],

        'slack' => [
            'driver' => 'slack',
            'url' => env('LOG_SLACK_WEBHOOK_URL'),
            'username' => env('LOG_SLACK_USERNAME', env('APP_NAME', 'Laravel')),
            'emoji' => env('LOG_SLACK_EMOJI', ':boom:'),
            'level' => env('LOG_LEVEL', 'critical'),
            'replace_placeholders' => true,
        ],

        'papertrail' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => env('LOG_PAPERTRAIL_HANDLER', SyslogUdpHandler::class),
            'handler_with' => [
                'host' => env('PAPERTRAIL_URL'),
                'port' => env('PAPERTRAIL_PORT'),
                'connectionString' => 'tls://'.env('PAPERTRAIL_URL').':'.env('PAPERTRAIL_PORT'),
            ],
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'stderr' => [
            'driver' => 'monolog',
            'level' => env('LOG_LEVEL', 'debug'),
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stderr',
            ],
            'formatter' => env('LOG_STDERR_FORMATTER'),
            'processors' => [PsrLogMessageProcessor::class],
        ],

        'syslog' => [
            'driver' => 'syslog',
            'level' => env('LOG_LEVEL', 'debug'),
            'facility' => env('LOG_SYSLOG_FACILITY', LOG_USER),
            'replace_placeholders' => true,
        ],

        'errorlog' => [
            'driver' => 'errorlog',
            'level' => env('LOG_LEVEL', 'debug'),
            'replace_placeholders' => true,
        ],

        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],

        'emergency' => [
            'path' => storage_path('logs/laravel.log'),
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Логи в storage/logs/output
    |--------------------------------------------------------------------------
    |
    | Каталог, куда пишут каналы sql, onec и http, и срок хранения его файлов
    | в днях. Срок читается командой logs:prune через config(), а не env():
    | после config:cache на боевом сервере env() вне файлов config/ вернёт
    | null, а null здесь означал бы «удалить все логи» (вопрос 230).
    |
    */

    'output_enabled' => env('LOG_OUTPUT_ENABLED', true),

    'diagnostics_enabled' => env('LOG_DIAGNOSTICS_ENABLED', false),

    'sql_trace_enabled' => env('LOG_SQL_TRACE_ENABLED', false),

    'slow_query_ms' => env('LOG_SLOW_QUERY_MS', 500),

    'output_path' => storage_path('logs/output'),

    'output_retention_days' => env('LOG_OUTPUT_RETENTION_DAYS', 30),

];
