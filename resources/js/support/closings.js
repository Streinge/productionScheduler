/**
 * «Заказ исполнен» от начальника производства: закрытия копятся на экране
 * списком, как переносы, и уходят на сервер с каждым пересчётом. Действующим
 * план становится по «Сохранить план» (решение пользователя 2026-09-29).
 */

function pad(value) {
    return String(value).padStart(2, '0');
}

/** Значение для `<input type="datetime-local">` в местном времени: «2026-09-29T15:00». */
export function localInputValue(date) {
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`
        + `T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

/** Что не так с введённым временем закрытия; `null` — годится. */
export function closingError(value, now = new Date()) {
    const moment = new Date(value);

    if (! value || Number.isNaN(moment.getTime())) {
        return 'Укажите дату и время.';
    }

    if (moment > now) {
        return 'Заказ нельзя закрыть будущим временем.';
    }

    return null;
}

/** Закрытие заказа в списке: повторное закрытие того же заказа заменяет прежнее. */
export function withClosing(list, productionOrderId, value) {
    return list
        .filter((closing) => closing.productionOrderId !== productionOrderId)
        .concat({ productionOrderId, closedAt: new Date(value).toISOString() });
}

/** Можно ли закрыть заказ с диаграммы: возможный — нечего, «выш»/«лог» — только с пошивным. */
export function canClose(order) {
    return ! order.isPossible && order.productionOrderId !== null && ! order.isInternal;
}
