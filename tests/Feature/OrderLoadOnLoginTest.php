<?php

namespace Tests\Feature;

use App\Enums\ManualReviewReason;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Support\DepartmentMap;
use App\Support\Import\ProductionOrderSource;
use Carbon\CarbonImmutable;
use Database\Seeders\RoleSeeder;
use Database\Seeders\WorkshopSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\Support\FakeOrderSource;
use Tests\TestCase;

/**
 * Вход НПР и директора ждёт загрузку заказов из 1С, потом ведёт на разбор или
 * на диаграмму (решение пользователя 2026-10-05).
 */
class OrderLoadOnLoginTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->seed(RoleSeeder::class);
        $this->seed(WorkshopSeeder::class);
    }

    public function testPlannerGoesToTheLoadingScreenAfterLogin(): void
    {
        $user = User::factory()->planner()->create(['password' => Hash::make('Sekret123')]);

        $this->post('/login', ['login' => $user->login, 'password' => 'Sekret123'])
            ->assertRedirect('/orders/loading');

        $this->get('/orders/loading')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('LoadingOrders'));
    }

    public function testManagerGoesStraightToThePlan(): void
    {
        $user = User::factory()->manager()->create(['password' => Hash::make('Sekret123')]);

        $this->post('/login', ['login' => $user->login, 'password' => 'Sekret123'])
            ->assertRedirect('/basePlan');
    }

    public function testManagerCannotLoadOrders(): void
    {
        $this->actingAs(User::factory()->manager()->create())
            ->postJson('/orders/load')
            ->assertForbidden();
    }

    public function testNothingToReviewLeadsToThePlan(): void
    {
        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/load')
            ->assertOk()
            ->assertJson(['url' => route('plan.show')])
            ->assertSessionMissing('reviewNotice');
    }

    public function testOrderWithReasonLeadsToReviewWithNotice(): void
    {
        $order = $this->order();
        $order->manualReviews()->create(['reason' => ManualReviewReason::MissingPrice]);

        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/load')
            ->assertJson(['url' => route('orders.review')])
            ->assertSessionHas('reviewNotice', true);
    }

    public function testReviewTakesPriorityOverChangedOrdersAndDoesNotStartPlanning(): void
    {
        $order = $this->order();
        $order->update(['onec_changed_at' => now(), 'onec_changes' => 'количество 10 → 20']);
        $this->actingAs(User::factory()->planner()->create())
            ->withSession(['url.intended' => route('plan.show')])
            ->postJson('/orders/load')->assertOk()
            ->assertJsonPath('url', route('orders.review'))->assertSessionHas('reviewNotice', true);
        $this->assertNull(app(\App\Support\Planning\PlanningLock::class)->current());
    }

    public function testIdleLogoutAndRepeatedLoginRemindAboutUnresolvedOrdersEveryTime(): void
    {
        $this->order()->manualReviews()->create(['reason' => ManualReviewReason::MissingPrice]);
        $user = User::factory()->planner()->create(['password' => Hash::make('Sekret123')]);
        $this->actingAs($user);
        foreach (range(1, 2) as $attempt) {
            $this->post('/logout?idle=1')->assertRedirect(route('login', ['inactive' => 1]));
            $this->post('/login', ['login' => $user->login, 'password' => 'Sekret123'])
                ->assertRedirect('/orders/loading');
            $this->postJson('/orders/load')->assertOk()
                ->assertJsonPath('url', route('orders.review'))->assertSessionHas('reviewNotice', true);
            $this->get('/orders/review')->assertInertia(fn (AssertableInertia $page) => $page
                ->where('flash.reviewNotice', true));
        }
    }

    public function testOrderWithoutItemsAlsoLeadsToReview(): void
    {
        $this->order();

        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/load')
            ->assertJson(['url' => route('orders.review')]);
    }

    public function testArchivedOrderDoesNotBlock(): void
    {
        $order = $this->order();
        $order->archived_at = now();
        $order->save();

        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/load')
            ->assertJson(['url' => route('plan.show')]);
    }

    public function testIntendedPageIsKeptWhenNothingToReview(): void
    {
        $this->actingAs(User::factory()->planner()->create())
            ->withSession(['url.intended' => url('/seamstresses')])
            ->postJson('/orders/load')
            ->assertJson(['url' => url('/seamstresses')]);
    }

    public function testOneCFailureStillLetsInWithAnError(): void
    {
        config(['import.orders_since' => '2026-07-03']);

        $this->app->instance(ProductionOrderSource::class, new class extends FakeOrderSource {
            public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection
            {
                throw new RuntimeException('1С не отвечает');
            }
        });

        $this->actingAs(User::factory()->planner()->create())
            ->postJson('/orders/load')
            ->assertOk()
            ->assertJson(['url' => route('plan.show')])
            ->assertSessionHas('loadError', '1С не отвечает');
    }

    public function testLoadedOrdersAreImported(): void
    {
        config(['import.orders_since' => '2026-07-03']);

        $source = new FakeOrderSource();
        $this->app->instance(ProductionOrderSource::class, $source);

        $this->actingAs(User::factory()->planner()->create())->postJson('/orders/load')->assertOk();

        $this->assertSame('2026-07-03', $source->from?->format('Y-m-d'));
    }

    private function order(): ProductionOrder
    {
        return ProductionOrder::factory()
            ->for((new DepartmentMap())->distributionSection())
            ->create();
    }

    public function testManagerCannotReloadOrders(): void
    {
        $this->actingAs(User::factory()->manager()->create())->post('/orders/reload')->assertForbidden();
    }

    public function testManualReloadShowsTheResultAndRemainingReviewWarning(): void
    {
        $this->app->instance(ProductionOrderSource::class, new FakeOrderSource());
        $this->order()->manualReviews()->create(['reason' => ManualReviewReason::MissingPrice]);
        $this->actingAs(User::factory()->planner()->create())->post('/orders/reload')
            ->assertRedirect('/orders/review')
            ->assertSessionHas('orderReload.tone', 'success')
            ->assertSessionHas('orderReload.text', fn ($text) => str_contains($text, 'Заказов на разбор: 1'));
    }

    public function testManualReloadShowsSuccessWhenThereIsNothingToReview(): void
    {
        $this->app->instance(ProductionOrderSource::class, new FakeOrderSource());
        $this->actingAs(User::factory()->planner()->create())->post('/orders/reload')
            ->assertRedirect('/orders/review')->assertSessionHas('orderReload.tone', 'success');
    }

    public function testReloadReturnsSuccessDirectlyEveryTimeDespiteBackgroundPolling(): void
    {
        $this->app->instance(ProductionOrderSource::class, new FakeOrderSource());
        $this->actingAs(User::factory()->planner()->create());
        $this->order()->manualReviews()->create(['reason' => ManualReviewReason::MissingPrice]);

        foreach (range(1, 2) as $attempt) {
            $this->postJson('/orders/reload')->assertOk()
                ->assertJsonPath('result.title', 'Заказы успешно перезагружены')
                ->assertJsonPath('result.tone', 'success')
                ->assertJsonPath('url', route('orders.review'))
                ->assertSessionMissing('orderReload');
            $this->getJson('/planning/state')->assertOk();
        }
    }

    public function testManualReloadIsBlockedDuringPlanningIncludingMyOwn(): void
    {
        $user = User::factory()->planner()->create();
        app(\App\Support\Planning\PlanningLock::class)->start($user);
        $this->actingAs($user)->from('/basePlan')->post('/orders/reload')
            ->assertRedirect('/basePlan')->assertSessionHas('orderReload.title', 'Обновление заказов недоступно');
        $this->actingAs(User::factory()->planner()->create())->from('/basePlan')->post('/orders/reload')
            ->assertRedirect('/basePlan')->assertSessionHas('orderReload.title', 'Обновление заказов недоступно');
    }

    public function testManualReloadFailureIsReportedWithoutSuccess(): void
    {
        config(['import.orders_since' => '2026-06-01']);
        $this->app->instance(ProductionOrderSource::class, new class extends FakeOrderSource {
            public function openOrders(CarbonImmutable $from, CarbonImmutable $to): Collection
            {
                throw new RuntimeException('1С недоступна');
            }
        });
        $this->actingAs(User::factory()->planner()->create())->post('/orders/reload')
            ->assertRedirect('/orders/review')->assertSessionHas('orderReload.title', 'Не удалось полностью обновить заказы');
    }
}
