import { parseMoment } from './timeline';

/**
 * Последний заказ очереди участка — позже всех начинает пошив.
 *
 * Его хвост (фурнитура и упаковка) рисуется продолжением столбика (решение
 * пользователя 2026-09-30): у остальных хвост уходит под столбик следующего
 * заказа, и там по-прежнему пунктир с ромбом готовности.
 */
export function lastInQueue(orders) {
    return orders.reduce(
        (last, order) => (last === null || parseMoment(order.sewingStartAt) > parseMoment(last.sewingStartAt) ? order : last),
        null
    );
}

/** Составной столбик: у последнего заказа есть хвост. */
export function hasComposite(order, orders) {
    return Boolean(order.readyAt) && lastInQueue(orders) === order;
}
