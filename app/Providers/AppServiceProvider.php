<?php

namespace App\Providers;

use App\Models\User;
use App\Support\Import\FakeModeOrderSource;
use App\Support\Import\OneC\MsSqlOrderSource;
use App\Support\Import\OneC\MsSqlSewingHistory;
use App\Support\Import\OneC\SourceOrderAssembler;
use App\Support\Import\OrderPricing;
use App\Support\Import\PricedOrderSource;
use App\Support\Import\ProductionOrderSource;
use App\Support\Import\SewingHistory;
use App\Support\OneC\Com\ComDepartmentSession;
use App\Support\OneC\Com\OneCComConnector;
use App\Support\OneC\DepartmentSync;
use App\Support\OneC\OneCDepartmentSession;
use App\Support\OneC\OneCDepartmentSync;
use App\Support\ProductSearch\OneC\MsSqlProductCatalog;
use App\Support\ProductSearch\OneCProductCatalog;
use App\Support\Seamstresses\EmployeeDirectory;
use App\Support\Seamstresses\MsSqlEmployeeDirectory;
use App\Support\TrafficLogger;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Support\Import\OrderCardReader::class, fn ($app) => new \App\Support\Import\OrderCardReader(
            new MsSqlOrderSource($app->make(SourceOrderAssembler::class))
        ));
        $this->app->scoped(\App\Support\OperationLog::class);
        $this->app->bind(ProductionOrderSource::class, function ($app) {
            $fakeMode = (bool) config('import.fake_mode');

            $source = new MsSqlOrderSource($app->make(SourceOrderAssembler::class), $fakeMode);

            if ($fakeMode) {
                $source = new FakeModeOrderSource($source, (float) config('import.unallocated_share'));
            }

            return new PricedOrderSource($source, $app->make(OrderPricing::class));
        });

        $this->app->bind(OneCProductCatalog::class, MsSqlProductCatalog::class);

        $this->app->bind(SewingHistory::class, MsSqlSewingHistory::class);

        $this->app->bind(EmployeeDirectory::class, MsSqlEmployeeDirectory::class);

        // `bind`, а не `singleton`: сессия живёт один проход писателя, и её
        // COM-соединение вместе с лицензией 1С уходит вместе с ней.
        $this->app->bind(
            OneCDepartmentSession::class,
            fn () => new ComDepartmentSession(OneCComConnector::fromConfig())
        );

        // Запись в 1С при сохранении плана (решение пользователя 2026-09-27).
        $this->app->bind(DepartmentSync::class, OneCDepartmentSync::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Права определяются раньше выхода по выключенному логированию: иначе
        // с выключенными логами приложение осталось бы вообще без проверок.
        $this->defineGates();

        if (! config("logging.output_enabled")) {
            return;
        }

        $logger = new TrafficLogger();

        DB::listen(fn (QueryExecuted $event) => $logger->logQuery($event));

        $this->app['events']->listen(\Illuminate\Console\Events\CommandFinished::class,
            fn () => app(\App\Support\OperationLog::class)->summary());
    }

    /**
     * Права ролей.
     *
     * `viewPlan` — кто вообще видит диаграмму и может двигать заказы у себя в
     * браузере; `planPlan` — кто распоряжается действующим планом: входит в
     * режим планирования, закрывает заказы и сохраняет план. Человек без роли
     * не может ничего. `adjustProductivity` — поправка к производительности
     * участков, только директор (панель директора из задания).
     */
    private function defineGates(): void
    {
        Gate::define('viewPlan', fn (User $user) => $user->isPlanner() || $user->isSales());

        Gate::define('planPlan', fn (User $user) => $user->isPlanner());

        Gate::define('adjustProductivity', fn (User $user) => $user->isDirector());
    }
}
