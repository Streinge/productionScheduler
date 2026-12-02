<?php

namespace Tests\Feature;

use App\Enums\OneCWriteStatus;
use App\Models\OneCDepartmentWrite;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\User;
use App\Support\DepartmentMap;
use App\Support\Exceptions\OneCComException;
use App\Support\Exceptions\OneCWriteRejectedException;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use App\Support\OneC\DepartmentWriteQueue;
use App\Support\OneC\DepartmentWriter;
use App\Support\OneC\OneCDepartmentSession;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use PDOException;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

class DepartmentWriterTest extends TestCase
{
    use RefreshDatabase;

    private FakeOrderSource $source;

    private FakeDepartmentSession $session;

    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);

        $this->source = new FakeOrderSource();
        $this->session = new FakeDepartmentSession();
        $this->now = CarbonImmutable::parse('2026-09-26 18:00:00');
    }

    public function testDifferentDepartmentIsWritten(): void
    {
        $row = $this->queued('Цех ЧТЗ');
        $this->source->orders->push($this->sourceOrder('Цех Ленинский'));

        $summary = $this->writer()->run($this->now);

        $row->refresh();
        $this->assertSame(1, $summary['written']);
        $this->assertSame([['И0000000348', 2026, 'Цех ЧТЗ']], $this->session->calls);
        $this->assertSame(OneCWriteStatus::Written, $row->status);
        $this->assertSame('Цех Ленинский', $row->department_before);
        $this->assertSame('Цех ЧТЗ', $row->department_written);
        $this->assertSame(1, $row->attempts);
        $this->assertTrue($this->now->equalTo($row->processed_at));
    }

    public function testDepartmentLeadingToOurSectionIsNotWritten(): void
    {
        $row = $this->queued('Цех ЧТЗ');
        $this->source->orders->push($this->sourceOrder('Цех ЧТЗ'));

        $this->writer()->run($this->now);

        $this->assertSame([], $this->session->calls);
        $this->assertSame(OneCWriteStatus::Skipped, $row->fresh()->status);
    }

    public function testExecutedOrderIsNotWritten(): void
    {
        $row = $this->queued('Цех ЧТЗ');
        $this->source->orders->push($this->sourceOrder('Цех Ленинский', isExecuted: true));

        $this->writer()->run($this->now);

        $this->assertSame([], $this->session->calls);
        $this->assertSame(OneCWriteStatus::Skipped, $row->fresh()->status);
        $this->assertSame('Цех Ленинский', $row->fresh()->department_before);
    }

    public function testMissingOrderFailsAtOnce(): void
    {
        $row = $this->queued('Цех ЧТЗ');

        $this->writer()->run($this->now);

        $row->refresh();
        $this->assertSame([], $this->session->calls);
        $this->assertSame(OneCWriteStatus::Failed, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertStringContainsString('не найден', $row->last_error);
    }

    public function testDuplicateNumberFailsAtOnce(): void
    {
        $row = $this->queued('Цех ЧТЗ');
        $this->source->orders->push($this->sourceOrder('Цех Ленинский'));
        $this->source->orders->push($this->sourceOrder('Цех Ленинский'));

        $this->writer()->run($this->now);

        $this->assertSame([], $this->session->calls);
        $this->assertSame(OneCWriteStatus::Failed, $row->fresh()->status);
    }

    public function testComErrorIsRetriedWithGrowingPauseAndFailsOnSixth(): void
    {
        $row = $this->queued('Цех ЧТЗ');
        $this->source->orders->push($this->sourceOrder('Цех Ленинский'));
        $this->session->error = 'Заказ открыт другим пользователем';

        $at = $this->now;

        foreach ([1, 2, 3, 4, 5] as $pause) {
            $this->writer()->run($at);
            $row->refresh();

            $this->assertSame(OneCWriteStatus::Pending, $row->status);
            $this->assertSame($pause, $row->attempts);
            $this->assertTrue($at->addMinutes($pause)->equalTo($row->next_attempt_at));

            // До срока строку не трогают.
            $this->assertSame(0, array_sum($this->writer()->run($at->addMinutes($pause)->subSecond())));

            $at = $at->addMinutes($pause);
        }

        $this->writer()->run($at);
        $row->refresh();

        $this->assertSame(OneCWriteStatus::Failed, $row->status);
        $this->assertSame(DepartmentWriter::MAX_ATTEMPTS, $row->attempts);
        $this->assertSame('Заказ открыт другим пользователем', $row->last_error);
        $this->assertCount(DepartmentWriter::MAX_ATTEMPTS, $this->session->calls);
    }

    public function testRejectedWriteFailsAtOnce(): void
    {
        $row = $this->queued('Цех ЧТЗ');
        $this->source->orders->push($this->sourceOrder('Цех Ленинский'));
        $this->session->rejection = 'В 1С нет подразделения «Цех ЧТЗ»';

        $summary = $this->writer()->run($this->now);

        $row->refresh();
        $this->assertSame(1, $summary['failed']);
        $this->assertSame(OneCWriteStatus::Failed, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertNull($row->next_attempt_at);
        $this->assertNull($row->department_written);
        $this->assertSame('В 1С нет подразделения «Цех ЧТЗ»', $row->last_error);
    }

    public function testReadErrorPostponesEveryRow(): void
    {
        $first = $this->queued('Цех ЧТЗ', 'И0000000348');
        $second = $this->queued('Цех ЧТЗ', 'И0000000349');

        $this->source = new class extends FakeOrderSource
        {
            public function ordersByKeys(array $keys): Collection
            {
                throw new QueryException('onec', 'select 1', [], new PDOException('SQL Server недоступен'));
            }
        };

        $summary = $this->writer()->run($this->now);

        $this->assertSame(2, $summary['retry']);
        $this->assertSame([], $this->session->calls);

        foreach ([$first, $second] as $row) {
            $row->refresh();
            $this->assertSame(OneCWriteStatus::Pending, $row->status);
            $this->assertSame(1, $row->attempts);
            $this->assertStringContainsString('SQL Server недоступен', $row->last_error);
        }
    }

    public function testEmptyQueueTouchesNeitherSqlNorCom(): void
    {
        $this->source = new class extends FakeOrderSource
        {
            public function ordersByKeys(array $keys): Collection
            {
                throw new \LogicException('При пустой очереди 1С не спрашивают');
            }
        };

        $summary = $this->writer()->run($this->now);

        $this->assertSame(0, array_sum($summary));
        $this->assertSame([], $this->session->calls);
    }

    public function testClosedRowsAreNotTakenAgain(): void
    {
        $row = $this->queued('Цех ЧТЗ');
        $this->source->orders->push($this->sourceOrder('Цех Ленинский'));

        $this->writer()->run($this->now);
        $this->writer()->run($this->now->addMinute());

        $this->assertCount(1, $this->session->calls);
        $this->assertSame(1, OneCDepartmentWrite::query()->count());
        $this->assertSame(OneCWriteStatus::Written, $row->fresh()->status);
    }

    public function testRowRewrittenDuringWriteIsNotOverwritten(): void
    {
        $row = $this->queued('Цех ЧТЗ');
        $this->source->orders->push($this->sourceOrder('Цех Ленинский'));

        // Пока писатель пишет «Цех ЧТЗ» в 1С, НПР переносит заказ на АМЗ.
        $this->session->during = function () use ($row) {
            $order = $row->productionOrder;
            $order->workshop_section_id = app(DepartmentMap::class)->resolve('Цех АМЗ')->id;
            $order->save();

            app(DepartmentWriteQueue::class)->enqueue(
                $order,
                ProductionPlan::factory()->create(),
                User::factory()->planner()->create()
            );
        };

        $summary = $this->writer()->run($this->now);

        $row->refresh();
        $this->assertSame(1, $summary['superseded']);
        $this->assertSame(OneCWriteStatus::Pending, $row->status);
        $this->assertSame(app(DepartmentMap::class)->resolve('Цех АМЗ')->id, $row->workshop_section_id);
        $this->assertSame(0, $row->attempts);
        $this->assertNull($row->department_written);

        // Следующий проход пишет уже новое решение.
        $this->session->during = null;
        $this->writer()->run($this->now->addMinute());

        $this->assertSame(['И0000000348', 2026, 'Цех АМЗ'], $this->session->calls[1]);
        $this->assertSame(OneCWriteStatus::Written, $row->fresh()->status);
        $this->assertSame(1, OneCDepartmentWrite::query()->count());
    }

    private function writer(): DepartmentWriter
    {
        $this->app->instance(ProductionOrderSource::class, $this->source);
        $this->app->instance(OneCDepartmentSession::class, $this->session);

        return app(DepartmentWriter::class);
    }

    private function queued(string $department, string $number = 'И0000000348'): OneCDepartmentWrite
    {
        $order = ProductionOrder::factory()
            ->for(app(DepartmentMap::class)->resolve($department))
            ->create(['order_number' => $number, 'order_year' => 2026]);

        return app(DepartmentWriteQueue::class)->enqueue(
            $order,
            ProductionPlan::factory()->create(),
            User::factory()->planner()->create()
        );
    }

    private function sourceOrder(string $department, bool $isExecuted = false): SourceOrder
    {
        return new SourceOrder(
            orderNumber: 'И0000000348',
            orderYear: 2026,
            documentAt: CarbonImmutable::parse('2026-09-01 10:15:00'),
            department: $department,
            counterparty: 'ООО «Ромашка»',
            desiredReadyAt: null,
            approvedBySalesHead: true, approvedBySalesHeadAt: null,
            responsibleGuid: null,
            responsibleName: null,
            items: [],
            additionalWorks: [],
            isExecuted: $isExecuted
        );
    }
}

class FakeDepartmentSession implements OneCDepartmentSession
{
    /** @var array<int, array{0: string, 1: int, 2: string}> */
    public array $calls = [];

    /** Не null — каждый вызов падает с этим сообщением. */
    public ?string $error = null;

    /** Не null — каждый вызов отклоняется с этим сообщением, повтор бесполезен. */
    public ?string $rejection = null;

    /** Не null — вызывается посреди записи: так тест изображает действия НПР. */
    public ?\Closure $during = null;

    public function setDepartment(string $orderNumber, int $orderYear, string $department): void
    {
        $this->calls[] = [$orderNumber, $orderYear, $department];

        if ($this->during !== null) {
            ($this->during)();
        }

        if ($this->rejection !== null) {
            throw new OneCWriteRejectedException($this->rejection);
        }

        if ($this->error !== null) {
            throw new OneCComException($this->error);
        }
    }
}
