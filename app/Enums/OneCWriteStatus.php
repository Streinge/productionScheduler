<?php

namespace App\Enums;

/**
 * Состояние строки журнала записи подразделения в 1С.
 *
 * Незакрытые — `pending` и `failed`: у заказа такая строка не больше одной,
 * новое решение НПР переписывает её (решение пользователя 2026-09-26).
 */
enum OneCWriteStatus: string
{
    /** Ждёт записи: попытка при следующем проходе, не раньше next_attempt_at. */
    case Pending = 'pending';

    /** Записано в 1С и перепроведено. */
    case Written = 'written';

    /** Писать не понадобилось: значение 1С и так ведёт на наш участок. */
    case Skipped = 'skipped';

    /** Попытки кончились — ждёт НПР: закрыть заказ у менеджера и нажать «Повторить». */
    case Failed = 'failed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Ждёт записи в 1С',
            self::Written => 'Записано в 1С',
            self::Skipped => 'В 1С уже верно',
            self::Failed => 'Не записано в 1С',
        };
    }

    /**
     * @return self[]
     */
    public static function open(): array
    {
        return [self::Pending, self::Failed];
    }
}
