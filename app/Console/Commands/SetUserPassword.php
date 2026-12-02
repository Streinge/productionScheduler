<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

#[Signature('users:password
    {login : Логин пользователя}')]
#[Description('Выдаёт пользователю новый случайный пароль и печатает его один раз')]
class SetUserPassword extends Command
{
    /**
     * Менеджеров импорт заводит сам, с паролем, которого никто не знает
     * (решение пользователя 2026-09-27): войти менеджер сможет, когда ему
     * выдадут новый пароль этой командой. Пароль в базе хранится только
     * хэшем — поэтому не «показать», а «выдать новый».
     */
    public function handle(): int
    {
        $login = trim((string) $this->argument('login'));
        $user = User::where('login', $login)->first();

        if ($user === null) {
            $this->error("Пользователь с логином {$login} не найден");

            return self::FAILURE;
        }

        $password = Str::password(12);

        $user->password = Hash::make($password);
        $user->save();

        $this->info("Новый пароль для {$user->name} ({$user->login}): {$password}");
        $this->line('Запишите его: больше он нигде не показывается.');

        return self::SUCCESS;
    }
}
