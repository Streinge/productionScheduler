<?php

namespace App\Console\Commands;

use App\Enums\RoleCode;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

#[Signature('users:create
    {login : Логин для входа}
    {--name= : Имя и фамилия}
    {--role= : Роль: head_of_production, director, manager, sales_head}
    {--password= : Пароль; без него будет выдан случайный}')]
#[Description('Заводит пользователя с ролью: публичной регистрации в приложении нет')]
class CreateUser extends Command
{
    public function handle(): int
    {
        $login = trim((string) $this->argument('login'));

        if (User::where('login', $login)->exists()) {
            $this->error("Пользователь с логином {$login} уже заведён");

            return self::FAILURE;
        }

        $role = $this->role();

        if ($role === null) {
            return self::FAILURE;
        }

        $password = (string) ($this->option('password') ?: Str::password(12));

        $user = new User([
            'name' => (string) ($this->option('name') ?: $login),
            'password' => Hash::make($password)
        ]);

        // Почта не нужна (решение пользователя 2026-09-27): вход по логину.
        $user->login = $login;
        $user->role_id = $role->id;
        $user->save();

        $this->info("Заведён: {$user->name}, логин {$user->login}, роль — {$role->name}");

        if (! $this->option('password')) {
            $this->line("Пароль: {$password}");
            $this->line('Запишите его: больше он нигде не показывается.');
        }

        return self::SUCCESS;
    }

    private function role(): ?Role
    {
        $value = (string) $this->option('role');

        $code = RoleCode::tryFrom($value);

        if ($code === null) {
            $this->error('Укажите роль: --role=' . implode(' | ', array_column(RoleCode::cases(), 'value')));

            return null;
        }

        $role = Role::ofCode($code);

        if ($role === null) {
            $this->error('Роли нет в справочнике: запустите php artisan db:seed --class=RoleSeeder');
        }

        return $role;
    }
}
