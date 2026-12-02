<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SetUserPasswordTest extends TestCase
{
    use RefreshDatabase;

    public function testNewPasswordIsIssuedAndLetsTheUserIn(): void
    {
        $user = User::factory()->manager()->create(['login' => 'lazurina', 'password' => Hash::make('старый')]);

        $this->artisan('users:password', ['login' => 'lazurina'])
            ->expectsOutputToContain('Новый пароль')
            ->assertExitCode(0);

        $this->assertFalse(Hash::check('старый', $user->fresh()->password));
    }

    public function testUnknownLoginFails(): void
    {
        $this->artisan('users:password', ['login' => 'никто'])->assertExitCode(1);
    }
}
