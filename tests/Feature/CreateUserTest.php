<?php

namespace Tests\Feature;

use App\Enums\RoleCode;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateUserTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    public function testUserIsCreatedWithTheGivenRole(): void
    {
        $this->artisan('users:create', [
            'login' => 'ivanov',
            '--name' => 'Иванов',
            '--role' => 'head_of_production',
            '--password' => 'Sekret123'
        ])->assertExitCode(0);

        $user = User::where('login', 'ivanov')->sole();

        $this->assertSame('Иванов', $user->name);
        $this->assertSame(RoleCode::HeadOfProduction, $user->role->code);
        $this->assertTrue(Hash::check('Sekret123', $user->password));
        $this->assertTrue($user->isPlanner());
        $this->assertFalse($user->isSales());
    }

    public function testSalesHeadCountsAsSales(): void
    {
        $this->artisan('users:create', [
            'login' => 'nop',
            '--role' => 'sales_head'
        ])->assertExitCode(0);

        $user = User::where('login', 'nop')->sole();

        $this->assertTrue($user->isSales());
        $this->assertFalse($user->isPlanner());
    }

    public function testUnknownRoleIsRejected(): void
    {
        $this->artisan('users:create', [
            'login' => 'kto',
            '--role' => 'начальник'
        ])->assertExitCode(1);

        $this->assertSame(0, User::where('login', 'kto')->count());
    }

    public function testDuplicateLoginIsRejected(): void
    {
        User::factory()->manager()->create(['login' => 'lazurina']);

        $this->artisan('users:create', [
            'login' => 'lazurina',
            '--role' => 'manager'
        ])->assertExitCode(1);
    }

    public function testUserWithoutRoleCanDoNothing(): void
    {
        $user = User::factory()->create();

        $this->assertFalse($user->isPlanner());
        $this->assertFalse($user->isSales());
    }

    public function testSeederKeepsRolesOfTheCode(): void
    {
        $this->seed(RoleSeeder::class);

        $this->assertSame(count(RoleCode::cases()), \App\Models\Role::query()->count());
    }
}
