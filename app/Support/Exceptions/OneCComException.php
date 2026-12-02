<?php

namespace App\Support\Exceptions;

use RuntimeException;

/**
 * COM-соединение с 1С не поднялось или вызов через него не прошёл.
 *
 * Сообщение пишется для человека: причины почти всегда инфраструктурные
 * (нет com_dotnet, не та разрядность, нет лицензии, неверный пользователь),
 * и по тексту должно быть понятно, куда смотреть.
 */
class OneCComException extends RuntimeException
{
}
