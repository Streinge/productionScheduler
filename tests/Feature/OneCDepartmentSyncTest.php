<?php

namespace Tests\Feature;

use App\Models\ProductionOrder;
use App\Support\DepartmentMap;
use App\Support\Exceptions\OneCComException;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SourceOrder;
use App\Support\OneC\OneCDepartmentSession;
use App\Support\OneC\OneCDepartmentSync;
use Carbon\CarbonImmutable;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

class OneCDepartmentSyncTest extends TestCase
{
    use RefreshDatabase;

    private FakeOrderSource $source;

    /** @var array<int, array{0: string, 1: string}> */
    private array $calls = [];

    /** @var array<string, OneCComException>  номер заказа => чем ответит 1С */
    private array $errors = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(WorkshopSeeder::class);
        $this->source = new FakeOrderSource();
    }

    public function testMovedOrderIsWritten(): void
    {
        $order = $this->moved('И0000000348', 'Цех АМЗ');
        $this->source->orders->push($this->inOneC('И0000000348', 'Цех ЧТЗ'));

        $this->assertSame([], $this->sync()->write(new Collection([$order])));
        $this->assertSame([['И0000000348', 'Цех АМЗ']], $this->calls);
    }

    public function testAlreadyRightAndExecutedOrdersAreSkipped(): void
    {
        $right = $this->moved('И0000000348', 'Цех АМЗ');
        $executed = $this->moved('И0000000349', 'Цех АМЗ');
        $this->source->orders->push($this->inOneC('И0000000348', 'Цех АМЗ'));
        $this->source->orders->push($this->inOneC('И0000000349', 'Цех ЧТЗ', isExecuted: true));

        $this->assertSame([], $this->sync()->write(new Collection([$right, $executed])));
        $this->assertSame([], $this->calls);
    }

    /** НПР должен сразу увидеть всех, кому звонить, а не только первого. */
    public function testEveryRefusalIsReported(): void
    {
        $locked = $this->moved('И0000000348', 'Цех АМЗ');
        $missing = $this->moved('И0000000349', 'Цех АМЗ');
        $fine = $this->moved('И0000000350', 'Цех АМЗ');
        $this->source->orders->push($this->inOneC('И0000000348', 'Цех ЧТЗ'));
        $this->source->orders->push($this->inOneC('И0000000350', 'Цех ЧТЗ'));
        $this->errors['И0000000348'] = new OneCComException('Объект заблокирован пользователем Петров');

        $refusals = $this->sync()->write(new Collection([$locked, $missing, $fine]));

        $this->assertCount(2, $refusals);
        $this->assertSame('И0000000348/2026: Объект заблокирован пользователем Петров', $refusals[0]);
        $this->assertStringStartsWith('И0000000349/2026: заказ не найден в 1С', $refusals[1]);
        $this->assertContains(['И0000000350', 'Цех АМЗ'], $this->calls);
    }

    /** Не поднялось соединение — одна строка, а не по строке на заказ. */
    public function testFailedConnectionIsReportedOnce(): void
    {
        $orders = new Collection([$this->moved('И0000000348', 'Цех АМЗ'), $this->moved('И0000000349', 'Цех АМЗ')]);
        $this->source->orders->push($this->inOneC('И0000000348', 'Цех ЧТЗ'));
        $this->source->orders->push($this->inOneC('И0000000349', 'Цех ЧТЗ'));

        $connection = new OneCComException('Не удалось подключиться к 1С через COM');
        $this->errors['И0000000348'] = $connection;
        $this->errors['И0000000349'] = $connection;

        $this->assertSame(
            ['И0000000348/2026: Не удалось подключиться к 1С через COM'],
            $this->sync()->write($orders)
        );
    }

    public function testNothingMovedTouchesNeither1CNorSql(): void
    {
        $source = new class extends FakeOrderSource
        {
            public function ordersByKeys(array $keys): Collection
            {
                throw new \LogicException('1С читать нечего');
            }
        };
        $this->source = $source;

        $this->assertSame([], $this->sync()->write(new Collection()));
    }

    private function sync(): OneCDepartmentSync
    {
        $this->app->instance(ProductionOrderSource::class, $this->source);
        $this->app->instance(OneCDepartmentSession::class, new class ($this->calls, $this->errors) implements OneCDepartmentSession
        {
            /**
             * @param  array<int, array{0: string, 1: string}>  $calls
             * @param  array<string, OneCComException>  $errors
             */
            public function __construct(private array &$calls, private array $errors) {}

            public function setDepartment(string $orderNumber, int $orderYear, string $department): void
            {
                if (isset($this->errors[$orderNumber])) {
                    throw $this->errors[$orderNumber];
                }

                $this->calls[] = [$orderNumber, $department];
            }
        });

        return app(OneCDepartmentSync::class);
    }

    /**
     * Заказ, которому сохранение плана назначило новый участок.
     */
    private function moved(string $number, string $department): ProductionOrder
    {
        $departments = app(DepartmentMap::class);

        $order = ProductionOrder::factory()->create([
            'order_number' => $number,
            'order_year' => 2026,
            'workshop_section_id' => $departments->resolve('Цех ЧТЗ')->id,
        ]);

        $order->workshop_section_id = $departments->resolve($department)->id;

        return $order;
    }

    private function inOneC(string $number, string $department, bool $isExecuted = false): SourceOrder
    {
        return new SourceOrder(
            orderNumber: $number,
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
