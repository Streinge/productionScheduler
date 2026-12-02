<?php

namespace Tests\Feature;

use App\Support\OperationLog;
use App\Support\TrafficLogger;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Monolog\Handler\TestHandler;
use RuntimeException;
use Tests\TestCase;

class OperationLoggingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['operations', 'sql', 'onec', 'http'] as $channel) {
            config(["logging.channels.$channel" => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
            Log::forgetChannel($channel);
        }
    }

    public function test_normal_sql_is_summarized_and_trace_never_includes_bindings(): void
    {
        config(['logging.diagnostics_enabled' => true]);
        $logger = new TrafficLogger;
        $event = new QueryExecuted('select * from users where password = ?', ['SECRET-BINDING'], 2, DB::connection());
        $logger->logQuery($event);
        $this->assertCount(0, $this->records('sql'));
        app(OperationLog::class)->summary();
        $this->assertSame('database.summary', $this->records('operations')[0]->message);
        $this->assertSame(1, $this->records('operations')[0]->context['count']);

        config(['logging.sql_trace_enabled' => true]);
        $logger->logQuery($event);
        $this->assertSame('database.query', $this->records('sql')[0]->message);
        $this->assertStringNotContainsString('SECRET-BINDING', json_encode($this->records('sql')));
    }

    public function test_slow_one_c_query_is_logged_without_trace_or_literals(): void
    {
        $event = new QueryExecuted("select 'SECRET-LITERAL'", [], 600, DB::connection());
        $event->connectionName = 'onec';
        (new TrafficLogger)->logQuery($event);
        $record = $this->records('onec')[0];
        $this->assertSame('database.slow_query', $record->message);
        $this->assertStringNotContainsString('SECRET-LITERAL', $record->context['sql']);
    }

    public function test_transaction_rollback_is_logged_and_does_not_persist_changes(): void
    {
        $before = DB::table('settings')->count();
        try {
            app(OperationLog::class)->transaction(function () {
                DB::table('settings')->insert(['key' => 'logging_test', 'value' => 'value']);
                throw new RuntimeException('abort');
            });
            $this->fail('Expected transaction failure');
        } catch (RuntimeException $exception) {
            $this->assertSame('abort', $exception->getMessage());
        }
        $this->assertSame($before, DB::table('settings')->count());
        $messages = array_map(fn ($record) => $record->message, $this->records('operations'));
        $this->assertContains('plan.database.rolled_back', $messages);
        $this->assertNotContains('plan.database.committed', $messages);
    }

    public function test_http_sql_and_operation_events_share_id_and_next_request_gets_new_id(): void
    {
        config(['logging.output_enabled' => true, 'logging.sql_trace_enabled' => true, 'logging.diagnostics_enabled' => true]);
        // Подписка обычно ставится при boot; в тестах LOG_OUTPUT_ENABLED выключен до boot.
        DB::listen(fn ($event) => (new TrafficLogger)->logQuery($event));
        Route::get('/diagnostics-test', function () {
            DB::select('select 1');
            app(OperationLog::class)->event('test.operation');

            return response()->json(['ok' => true]);
        });
        $first = $this->getJson('/diagnostics-test')->assertOk()->headers->get('X-Operation-ID');
        $this->assertNotEmpty($first);
        foreach (['http', 'sql', 'operations'] as $channel) {
            $this->assertSame($first, $this->records($channel)[0]->context['operation_id']);
        }
        $second = $this->getJson('/diagnostics-test')->assertOk()->headers->get('X-Operation-ID');
        $this->assertNotSame($first, $second);
    }

    public function test_database_error_has_safe_diagnostic_record(): void
    {
        Route::get('/diagnostics-error', function () {
            throw new QueryException('sqlite', 'select * from missing where value = ?', ['SECRET'], new RuntimeException('driver failed'));
        });
        $this->getJson('/diagnostics-error')->assertStatus(500);
        $records = array_values(array_filter($this->records('operations'), fn ($record) => $record->message === 'database.failed'));
        $this->assertCount(1, $records);
        $this->assertStringNotContainsString('SECRET', json_encode($records));
    }

    public function test_compact_mode_does_not_log_polling_or_fast_sql(): void
    {
        config(['logging.output_enabled' => true, 'logging.diagnostics_enabled' => false,
            'logging.sql_trace_enabled' => false]);
        DB::listen(fn ($event) => (new TrafficLogger)->logQuery($event));
        Route::get('/diagnostics-poll', function () {
            for ($i = 0; $i < 10; $i++) {
                DB::select('select 1');
            }

            return response()->json(['ok' => true]);
        });
        for ($i = 0; $i < 12; $i++) {
            $this->getJson('/diagnostics-poll')->assertOk();
        }
        foreach (['operations', 'sql', 'http', 'onec'] as $channel) {
            $this->assertCount(0, $this->records($channel), $channel);
        }
    }

    public function test_compact_plan_result_includes_moves_and_skips_without_intermediate_lines(): void
    {
        $log = app(OperationLog::class);
        $log->event('plan.request.started', ['path' => 'plan/save']);
        $log->event('plan.save.validated', ['user_id' => 7, 'base_plan_id' => 10,
            'moves' => [['productionOrderId' => 1, 'workshopSectionId' => 3]]]);
        $log->event('plan.order.decision', ['order_id' => 1, 'reason' => 'same_department']);
        $log->event('plan.database.begin');
        $log->event('plan.database.committed');
        $log->event('plan.saved', ['previous_plan_id' => 10, 'plan_id' => 11]);
        $log->event('plan.request.completed', ['status' => 200]);
        $records = $this->records('operations');
        $this->assertCount(1, $records);
        $this->assertSame('plan.saved', $records[0]->message);
        $this->assertSame(7, $records[0]->context['user_id']);
        $this->assertSame(11, $records[0]->context['plan_id']);
        $this->assertSame('same_department', $records[0]->context['decisions'][0]['reason']);
        $this->assertSame(1, $records[0]->context['moves'][0]['productionOrderId']);
    }

    public function test_compact_mode_keeps_rejection_of_plan(): void
    {
        $log = app(OperationLog::class);
        $log->event('plan.save.rejected', ['reason' => 'onec_refused', 'refusals_count' => 1]);
        $log->event('plan.request.completed', ['status' => 422, 'user_id' => 7]);
        $records = $this->records('operations');
        $this->assertCount(1, $records);
        $this->assertSame('plan.not_saved', $records[0]->message);
        $this->assertSame('onec_refused', $records[0]->context['reason']);
    }

    private function records(string $channel): array
    {
        return Log::channel($channel)->getLogger()->getHandlers()[0]->getRecords();
    }
}
