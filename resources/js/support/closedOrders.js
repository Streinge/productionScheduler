import { shortMoment, toIso } from './timeline';

/**
 * Закрытые заказы на диаграмме (решения пользователя 2026-09-30): факты
 * подгружаются с сервера по мере того, как открываются даты, — при открытии
 * экрана, прокрутке и смене масштаба.
 *
 * Спрашиваем с запасом в ширину окна по обе стороны: лента тащится мышью, и
 * без запаса каждое движение упиралось бы в новый запрос. Загруженный отрезок
 * один и сплошной; окно ушло далеко («Сегодня» после долгой прокрутки) —
 * отрезок начинается заново, уже полученные факты остаются.
 */

/** Какие дни нужны окну: само окно и по его ширине слева и справа. */
export function wantedRange(view) {
    return {
        from: toIso(view.axis.fromUnits(view.start - view.length)),
        to: toIso(view.axis.fromUnits(view.start + 2 * view.length))
    };
}

/**
 * Что догрузить, чтобы `wanted` был покрыт, и каким станет загруженный отрезок.
 *
 * @param {?{from: string, to: string}} loaded
 * @param {{from: string, to: string}} wanted
 * @return {{fetch: Array<{from: string, to: string}>, loaded: {from: string, to: string}}}
 */
export function missingRanges(loaded, wanted) {
    if (loaded === null || wanted.to < dayBefore(loaded.from) || wanted.from > dayAfter(loaded.to)) {
        return { fetch: [wanted], loaded: wanted };
    }

    const fetch = [];

    if (wanted.from < loaded.from) {
        fetch.push({ from: wanted.from, to: dayBefore(loaded.from) });
    }

    if (wanted.to > loaded.to) {
        fetch.push({ from: dayAfter(loaded.to), to: wanted.to });
    }

    return {
        fetch,
        loaded: {
            from: wanted.from < loaded.from ? wanted.from : loaded.from,
            to: wanted.to > loaded.to ? wanted.to : loaded.to
        }
    };
}

/**
 * Добавить полученные факты к уже загруженным без повторов: соседние запросы
 * отдают один и тот же факт, если его пошив лежит на их стыке.
 */
export function mergeClosed(list, incoming) {
    const keys = new Set(list.map(keyOf));

    return list.concat(incoming.filter((row) => ! keys.has(keyOf(row)) && keys.add(keyOf(row))));
}

/**
 * Подпись закрытия в подсказке: кто закрыл либо отметка «Заказ исполнен» в
 * 1С — тогда закрывшего человека нет (решение пользователя 2026-09-30).
 */
export function closedLabel(order) {
    const who = order.closedByName ? `закрыл ${order.closedByName}` : 'по отметке в 1С';

    return `Исполнен ${shortMoment(order.closedAt)} · ${who}`;
}

function keyOf(row) {
    return `${row.productionOrderId}|${row.sewingStartAt}`;
}

function dayBefore(iso) {
    return shiftDay(iso, -1);
}

function dayAfter(iso) {
    return shiftDay(iso, 1);
}

function shiftDay(iso, days) {
    const [year, month, day] = iso.split('-').map(Number);

    return toIso(new Date(Date.UTC(year, month - 1, day + days)));
}
