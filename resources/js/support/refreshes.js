/**
 * «Обновить заказ из 1С» в режиме планирования (решения пользователя
 * 2026-09-30).
 *
 * Список обновлённых заказов живёт на экране рядом с переносами и уходит на
 * сервер с каждым пересчётом. Сервер отвечает, что пересчитал: пошивной заказ
 * (обновляется всегда он, даже если щёлкнули по «выш»), отпечаток данных 1С и
 * заказы тройки. С отпечатками список уходит и в «Сохранить план»: 1С
 * изменилась снова — план не сохранится.
 */

/** Добавить заказ к обновлению; отпечаток придёт с пересчётом. */
export function withRefresh(list, orderId) {
    if (isRefreshed(list, orderId)) {
        return list;
    }

    return [...list, { productionOrderId: orderId, signature: null, orderIds: [orderId] }];
}

/** Заказ уже обновлён — сам или вместе со своим пошивным. */
export function isRefreshed(list, orderId) {
    return list.some((row) => row.productionOrderId === orderId || (row.orderIds ?? []).includes(orderId));
}

/** Что уходит на сервер. */
export function toRefreshPayload(list) {
    return list.map((row) => ({ productionOrderId: row.productionOrderId, signature: row.signature }));
}
