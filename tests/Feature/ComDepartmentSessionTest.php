<?php

namespace Tests\Feature;

use App\Support\Exceptions\OneCComException;
use App\Support\OneC\Com\ComDepartmentSession;
use App\Support\OneC\Com\OneCComConnector;
use App\Support\OperationLog;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use ReflectionProperty;
use Tests\TestCase;

/** COM подменён целиком: ни подключения, ни записи в настоящую 1С. */
class ComDepartmentSessionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['logging.channels.onec' => ['driver' => 'monolog', 'handler' => TestHandler::class]]);
        Log::forgetChannel('onec');
    }

    public function test_original_write_path_accepts_non_stringable_com_references(): void
    {
        app(OperationLog::class)->event('onec.com.connecting', ['server' => 'test-server', 'base' => 'TestBase'], channel: 'onec');
        $connection = new FakeComConnection;
        $this->comSession($connection)->setDepartment('TEST-1', 2026, 'Target');

        $this->assertSame(1, $connection->writes);
        $this->assertSame(0, $connection->verificationReads);
        $records = Log::channel('onec')->getLogger()->getHandlers()[0]->getRecords();
        $verified = array_values(array_filter($records, fn ($record) => $record->message === 'onec.com.write_returned'));
        $this->assertCount(1, $verified);
        $this->assertCount(1, $records);
        $this->assertFalse($verified[0]->context['result_verified']);
        $this->assertSame('test-server', $verified[0]->context['server']);
        $this->assertSame('TestBase', $verified[0]->context['base']);
        $this->assertArrayHasKey('connect', $verified[0]->context['timings_ms']);
        $this->assertSame($connection->target, $connection->actual);
    }

    public function test_return_of_write_method_is_not_logged_as_verified_state(): void
    {
        $connection = new FakeComConnection;
        $connection->ignoreWrite = true;
        $this->comSession($connection)->setDepartment('TEST-1', 2026, 'Target');
        $records = Log::channel('onec')->getLogger()->getHandlers()[0]->getRecords();
        $messages = array_map(fn ($record) => $record->message, $records);
        $this->assertContains('onec.com.write_returned', $messages);
        $this->assertNotContains('onec.com.verified', $messages);
    }

    public function test_logs_elapsed_time_for_each_stage(): void
    {
        config(['logging.diagnostics_enabled' => true]);
        $connection = new FakeComConnection;
        $this->comSession($connection)->setDepartment('TEST-1', 2026, 'Target');
        $records = Log::channel('onec')->getLogger()->getHandlers()[0]->getRecords();
        $stages = array_values(array_filter($records, fn ($record) => $record->message === 'onec.com.stage_completed'));
        $this->assertSame(['connect', 'find_order', 'find_department', 'read_document', 'write'],
            array_map(fn ($record) => $record->context['stage'], $stages));
        foreach ($stages as $record) {
            $this->assertGreaterThanOrEqual(0, $record->context['milliseconds']);
            $this->assertGreaterThanOrEqual(0, $record->context['elapsed_ms']);
        }
    }

    public function test_compact_failure_keeps_stage_and_reason_without_duplicate_sync_error(): void
    {
        $connection = new FakeComConnection;
        $connection->writeError = new OneCComException('Test document locked');
        $log = app(OperationLog::class);
        $log->event('onec.order.write_required', ['order_id' => 12, 'order_number' => 'TEST-1',
            'order_year' => 2026, 'department_before' => 'Before', 'department_target' => 'Target']);
        try {
            $this->comSession($connection)->setDepartment('TEST-1', 2026, 'Target');
            $this->fail('Expected failure');
        } catch (OneCComException $exception) {
            $log->event('onec.order.failed', ['order_id' => 12, 'order_number' => 'TEST-1',
                'order_year' => 2026], 'error', 'onec');
        }
        $records = Log::channel('onec')->getLogger()->getHandlers()[0]->getRecords();
        $this->assertCount(1, $records);
        $this->assertSame('onec.com.failed', $records[0]->message);
        $this->assertSame('write', $records[0]->context['stage']);
        $this->assertSame('Test document locked', $records[0]->context['reason']);
        $this->assertSame(12, $records[0]->context['order_id']);
        $this->assertSame('Before', $records[0]->context['department_before']);
        $this->assertArrayHasKey('elapsed_ms', $records[0]->context);
    }

    private function comSession(FakeComConnection $connection): ComDepartmentSession
    {
        $session = new ComDepartmentSession(new OneCComConnector([]));
        (new ReflectionProperty($session, 'connection'))->setValue($session, $connection);

        return $session;
    }
}

class FakeComReference
{
    public function __construct(private string $id, private string $name, private ?FakeComConnection $connection = null) {}

    public function УникальныйИдентификатор(): object
    {
        throw new \LogicException('The original write path must not inspect UUIDs');
    }

    public function presentation(): string
    {
        return $this->name;
    }

    public function ПолучитьОбъект(): object
    {
        return new class($this->connection)
        {
            public object $Подразделение;

            public function __construct(private FakeComConnection $connection)
            {
                $this->Подразделение = $connection->actual;
            }

            public function Записать(mixed $mode): void
            {
                if ($this->connection->writeError !== null) {
                    throw $this->connection->writeError;
                }
                $this->connection->writes++;
                if (! $this->connection->ignoreWrite) {
                    $this->connection->actual = $this->Подразделение;
                }
            }
        };
    }
}

class FakeComConnection
{
    public object $РежимЗаписиДокумента;

    public FakeComReference $actual;

    public FakeComReference $target;

    public bool $ignoreWrite = false;

    public int $writes = 0;

    public int $verificationReads = 0;

    public ?\Throwable $writeError = null;

    public function __construct()
    {
        $this->actual = new FakeComReference('old-guid', 'Before');
        $this->target = new FakeComReference('target-guid', 'Target');
        $this->РежимЗаписиДокумента = (object) ['Проведение' => 'post'];
    }

    public function NewObject(string $type): object
    {
        return new class($this)
        {
            public string $Текст;

            public function __construct(private FakeComConnection $connection) {}

            public function УстановитьПараметр(string $name, mixed $value): void {}

            public function Выполнить(): object
            {
                return $this;
            }

            public function Выбрать(): object
            {
                if (str_contains($this->Текст, 'Заказ.Подразделение')) {
                    $this->connection->verificationReads++;
                    $reference = $this->connection->actual;
                } elseif (str_contains($this->Текст, 'Справочник.')) {
                    $reference = $this->connection->target;
                } else {
                    $reference = new FakeComReference('order-guid', 'TEST-1', $this->connection);
                }

                return new class($reference)
                {
                    private bool $read = false;

                    public function __construct(public object $Ссылка) {}

                    public function Следующий(): bool
                    {
                        $next = ! $this->read;
                        $this->read = true;

                        return $next;
                    }
                };
            }
        };
    }

    public function ПолучитьСообщенияПользователю(bool $clear): object
    {
        return new class($this->writes > 0)
        {
            public function __construct(private bool $hasMessage) {}

            public function Количество(): int
            {
                return $this->hasMessage ? 1 : 0;
            }

            public function Получить(int $index): object
            {
                return (object) ['Текст' => 'Test warning from 1C'];
            }
        };
    }
}
