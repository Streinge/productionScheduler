<?php

namespace App\Enums;

/**
 * Роли, о которых знает код.
 *
 * Сам список ролей лежит в таблице `roles` — это позволяет добавить пятую роль
 * сидером, не трогая схему. Перечисление нужно там, где код принимает решение:
 * «этому можно сохранить план, а этому нет».
 */
enum RoleCode: string
{
    case HeadOfProduction = 'head_of_production';
    case Director = 'director';
    case Manager = 'manager';
    case SalesHead = 'sales_head';

    public function label(): string
    {
        return match ($this) {
            self::HeadOfProduction => 'Начальник производства',
            self::Director => 'Директор',
            self::Manager => 'Менеджер по продажам',
            self::SalesHead => 'Начальник отдела продаж',
        };
    }

    /**
     * Кто распоряжается действующим планом: входит в режим планирования,
     * закрывает заказы и сохраняет план.
     *
     * @return self[]
     */
    public static function planners(): array
    {
        return [self::HeadOfProduction, self::Director];
    }

    /**
     * Кто ведёт заказы и работает со слепками плана.
     *
     * Начальник отдела продаж — тот же менеджер: он подменяет менеджера в
     * отпуске, и его действия за другого человека записываются отдельно.
     *
     * @return self[]
     */
    public static function sales(): array
    {
        return [self::Manager, self::SalesHead];
    }
}
