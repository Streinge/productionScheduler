const MONTHS_SHORT = ['янв', 'фев', 'мар', 'апр', 'мая', 'июн', 'июл', 'авг', 'сен', 'окт', 'ноя', 'дек'];

export const MONTHS_FULL = [
    'январь', 'февраль', 'март', 'апрель', 'май', 'июнь',
    'июль', 'август', 'сентябрь', 'октябрь', 'ноябрь', 'декабрь'
];

// Дни считаем в UTC: даты приходят строками «ГГГГ-ММ-ДД», и переход на
// местное время сдвинул бы их на сутки в минус.
export function parseDay(iso) {
    const [year, month, day] = iso.split('-').map(Number);

    return new Date(Date.UTC(year, month - 1, day));
}

export function toIso(date) {
    return date.toISOString().slice(0, 10);
}

/**
 * Момент из документа плана («2026-09-22T12:21:49+05:00»).
 *
 * Берём стенные часы, а смещение пояса отбрасываем: сетка построена по
 * UTC-полуночам, и перевод «+05:00» в UTC сдвинул бы столбик на пять часов
 * влево от того времени, которое видит начальник производства.
 */
export function parseMoment(iso) {
    const [date, time = '00:00:00'] = iso.slice(0, 19).split('T');
    const [year, month, day] = date.split('-').map(Number);
    const [hours, minutes, seconds] = time.split(':').map(Number);

    return new Date(Date.UTC(year, month - 1, day, hours, minutes, seconds));
}

export function addDays(date, count) {
    return new Date(date.getTime() + count * 86400000);
}

function isWeekend(date) {
    const weekday = date.getUTCDay();

    return weekday === 0 || weekday === 6;
}

export function isoWeek(date) {
    const thursday = addDays(date, 4 - (date.getUTCDay() || 7));
    const firstDay = new Date(Date.UTC(thursday.getUTCFullYear(), 0, 1));

    return Math.ceil(((thursday - firstDay) / 86400000 + 1) / 7);
}

export function shortDate(date) {
    return `${date.getUTCDate()} ${MONTHS_SHORT[date.getUTCMonth()]}`;
}

export function shortDateOf(iso) {
    return shortDate(parseDay(iso.slice(0, 10)));
}

/** Момент для тултипа: «29 сен 17:50». */
export function shortMoment(iso) {
    const moment = parseMoment(iso);
    const hours = String(moment.getUTCHours()).padStart(2, '0');
    const minutes = String(moment.getUTCMinutes()).padStart(2, '0');

    return `${shortDate(moment)} ${hours}:${minutes}`;
}

/**
 * Сколько смен занимает отрезок: выходные не в счёт.
 *
 * Нужно для нераспределённых заказов — они посчитаны по средней
 * производительности пошивных участков, а «Распределение» работает по
 * пятидневке, и календарная разница дат завысила бы длительность на выходные.
 */
export function shiftsBetween(startIso, endIso) {
    const to = parseMoment(endIso);
    let from = parseMoment(startIso);
    let shifts = 0;

    while (from < to) {
        const midnight = new Date(Date.UTC(from.getUTCFullYear(), from.getUTCMonth(), from.getUTCDate() + 1));
        const until = midnight < to ? midnight : to;

        if (! isWeekend(from)) {
            shifts += (until - from) / 86400000;
        }

        from = until;
    }

    return shifts;
}

