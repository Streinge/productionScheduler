<?php

namespace App\Support\Exceptions;

use Exception;

/**
 * Участок из справочника подразделений не найден в базе.
 *
 * Это не ошибка данных 1С, а рассогласование кода и базы: либо не запускался
 * сидер цехов, либо участок переименовали в одном месте и забыли в другом.
 */
final class UnknownWorkshopSectionException extends Exception
{

}
