<?php

namespace Tests;

use App\Support\Import\SewingHistory;
use App\Support\OneC\DepartmentSync;
use App\Support\Seamstresses\EmployeeDirectory;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Support\FakeDepartmentSync;
use Tests\Support\FakeEmployeeDirectory;
use Tests\Support\FakeSewingHistory;

abstract class TestCase extends BaseTestCase
{
    protected FakeDepartmentSync $departmentSync;

    protected FakeSewingHistory $sewingHistory;

    protected FakeEmployeeDirectory $employees;

    protected function setUp(): void
    {
        parent::setUp();

        // Сохранение плана всегда пишет в 1С; в тестах 1С подменена.
        $this->departmentSync = new FakeDepartmentSync();
        $this->app->instance(DepartmentSync::class, $this->departmentSync);

        // Импорт сверяет новые артикулы с историей 1С; в тестах она подменена.
        $this->sewingHistory = new FakeSewingHistory();
        $this->app->instance(SewingHistory::class, $this->sewingHistory);

        $this->employees = new FakeEmployeeDirectory();
        $this->app->instance(EmployeeDirectory::class, $this->employees);
    }
}
