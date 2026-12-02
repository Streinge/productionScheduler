<?php

namespace App\Support\Import;

use App\Enums\RoleCode;
use App\Models\Role;
use App\Models\User;
use App\Support\Users\LoginFromName;
use Illuminate\Support\Str;

/**
 * Менеджер заказа — пользователь ПП, найденный по ответственному в 1С.
 *
 * Решение пользователя 2026-09-27: ответственного, которого в ПП ещё нет,
 * импорт заводит сам — роль «менеджер», логин из фамилии, случайный пароль.
 * Войти он сможет, когда НПР выдаст ему пароль командой `users:password`.
 * Директора и НПР заводят отдельно (`users:create`).
 */
final class OneCManagers
{
    /** Служебный элемент справочника «Пользователи» 1С — не человек. */
    public const NOBODY = '<Не указан>';

    public function __construct(private readonly LoginFromName $logins) {}

    /**
     * @return int|null  id пользователя; null — ответственного нет или он «<Не указан>»
     */
    public function idFor(SourceOrder $order): ?int
    {
        $name = trim((string) $order->responsibleName);

        if ($order->responsibleGuid === null || $name === '' || $name === self::NOBODY) {
            return null;
        }

        $id = User::where('user_binding_user_1c', $order->responsibleGuid)->value('id');

        return $id ?? $this->create($order->responsibleGuid, $name)->id;
    }

    private function create(string $guid, string $name): User
    {
        $user = new User([
            'name' => $name,
            // Пароль никто не знает: войти можно только после того, как НПР
            // выдаст новый. Каст `hashed` модели сам его захэширует.
            'password' => Str::password(24),
        ]);

        $user->login = $this->logins->pick($name, fn (string $login) => User::where('login', $login)->exists());
        $user->user_binding_user_1c = $guid;
        $user->role_id = Role::where('code', RoleCode::Manager)->value('id');
        $user->save();

        return $user;
    }
}
