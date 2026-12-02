<?php

namespace App\Support\OneC;

use App\Support\Exceptions\OneCComException;
use App\Support\Exceptions\OneCWriteRejectedException;

/**
 * Сессия записи в 1С: ставит «Подразделение» заказа и перепроводит его.
 *
 * Интерфейс, а не сразу COM-класс: писатель очереди проверяется тестами без
 * 1С, а COM-реализация подключается только на машине с платформой.
 *
 * Реализация обязана подключаться к 1С при первом вызове, а не при создании:
 * соединение стоит ~7 с и клиентскую лицензию, а при пустой очереди или когда
 * все заказы оказались уже верными, писать нечего.
 */
interface OneCDepartmentSession
{
    /**
     * @param  string  $department  наименование элемента справочника «Подразделения»
     *
     * @throws OneCWriteRejectedException  запись невозможна и повтор не поможет
     *                                     (нет подразделения, заказ не найден
     *                                     или найден дважды) — писатель сразу
     *                                     ставит `failed`
     * @throws OneCComException  прочая неудача — подключения, блокировки,
     *                           записи; писатель повторит попытку
     */
    public function setDepartment(string $orderNumber, int $orderYear, string $department): void;
}
