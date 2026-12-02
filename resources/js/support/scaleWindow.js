import { MONTHS_FULL, isoWeek, parseMoment, shortDate, toIso } from './timeline';

/**
 * Окно шкалы: какой отрезок времени показывает диаграмма в режимах «День /
 * Неделя / Месяц».
 *
 * Окно плавающее (решение пользователя 2026-09-27): у него есть левый край и
 * постоянная длина — месяц всегда 31 день, неделя 7 дней, день — одна смена.
 * Экран можно тащить мышью, и край окна встаёт куда угодно, хоть посреди дня.
 * Прежние календарные окна («сентябрь с первого по тридцатое») отменены: в
 * конце месяца от них оставался кусок в несколько дней.
 *
 * Время внутри окна меряется «единицами оси»: в месяце и неделе это дни, в
 * режиме дня — часы смены. Ночь вырезана во всех режимах (решения
 * пользователя 2026-09-27 и 2026-10-02: день и смена — одно и то же, 08–20):
 * за 20:00 сразу идёт 08:00 следующего дня.
 *
 * Положение столбика — доля окна в процентах, а не пиксели: ширина экрана в
 * расчёт не входит. Даты и моменты разбираются в UTC, как в timeline.js.
 */

const MONTHS_GENITIVE = [
    'января', 'февраля', 'марта', 'апреля', 'мая', 'июня',
    'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря'
];

const WEEKDAYS_FULL = [
    'воскресенье', 'понедельник', 'вторник', 'среда', 'четверг', 'пятница', 'суббота'
];

const WEEKDAYS_SHORT = ['вс', 'пн', 'вт', 'ср', 'чт', 'пт', 'сб'];

const DAY_MS = 86400000;
const HOUR_MS = 3600000;

export const SCALES = [
    { key: 'day', title: 'День' },
    { key: 'week', title: 'Неделя' },
    { key: 'month', title: 'Месяц' },
    { key: 'quarter', title: '3 месяца' }
];

/** По умолчанию открывается месяц (указание пользователя 2026-09-22). */
export const DEFAULT_SCALE = 'month';

/** Границы смены по умолчанию; настоящие приходят с сервера из config/plan.php. */
const DEFAULT_SHIFT = { from: 8, to: 20 };

/** Длина окна в сутках для квартала, месяца и недели; у дня — длина смены в часах. */
const DAYS_IN_WINDOW = { quarter: 90, month: 31, week: 7 };

/**
 * Ось шкалы: перевод момента в единицы оси и обратно.
 *
 * В месяце и неделе единица — сутки. В режиме дня — час смены: сутки дают
 * столько единиц, сколько часов в смене, а время вне смены прижимается к её
 * границе, поэтому ночь занимает ноль ширины.
 */
export function axisOf(scale, shift) {
    const hours = shift.to - shift.from;

    if (scale !== 'day') {
        // День — это смена (решение пользователя 2026-10-02): колонка суток
        // показывает только часы смены, ночь занимает ноль ширины.
        return {
            length: DAYS_IN_WINDOW[scale],
            toUnits(moment) {
                const day = Math.floor(moment.getTime() / DAY_MS);
                const hour = (moment.getTime() - day * DAY_MS) / HOUR_MS;

                return day + Math.min(1, Math.max(0, (hour - shift.from) / hours));
            },
            fromUnits(units) {
                const day = Math.floor(units);

                return new Date(day * DAY_MS + (shift.from + (units - day) * hours) * HOUR_MS);
            }
        };
    }


    return {
        length: hours,
        toUnits(moment) {
            const day = Math.floor(moment.getTime() / DAY_MS);
            const hour = (moment.getTime() - day * DAY_MS) / HOUR_MS;

            return day * hours + Math.min(hours, Math.max(0, hour - shift.from));
        },
        fromUnits(units) {
            const day = Math.floor(units / hours);

            return new Date(day * DAY_MS + (shift.from + units - day * hours) * HOUR_MS);
        }
    };
}

/**
 * Окно при открытии экрана и по кнопке «Сегодня»: левый край — линия «сейчас»
 * (решение пользователя 2026-09-28), прошлого слева нет ни в одном режиме.
 *
 * @param {string} scale  'day' | 'week' | 'month' | 'quarter'
 * @param {string} nowIso момент «сейчас» по часам сервера
 * @param {{shift?: {from: number, to: number}, today?: string}} options
 */
export function openingWindow(scale, nowIso, options = {}) {
    const shift = normalizeShift(options.shift);
    const axis = axisOf(scale, shift);

    return windowAt(scale, axis.toUnits(parseMoment(nowIso)), options);
}

/**
 * Окно с левым краем `start` (в единицах оси своего режима).
 */
export function windowAt(scale, start, options = {}) {
    const shift = normalizeShift(options.shift);
    const today = options.today ?? null;
    const axis = axisOf(scale, shift);
    const end = start + axis.length;

    const view = {
        scale,
        start,
        length: axis.length,
        from: axis.fromUnits(start),
        to: axis.fromUnits(end),
        options: { shift, today },
        axis
    };

    if (scale === 'quarter') {
        view.columns = weekColumns(view);
        view.groups = calendarMonthGroups(view);
        view.title = quarterTitle(view);

        return view;
    }

    view.columns = scale === 'day' ? hourColumns(view) : dayColumns(view);
    view.groups = scale === 'month' ? weekGroups(view) : scale === 'week' ? monthGroups(view) : dayGroups(view);
    view.title = titleOf(view);

    return view;
}

/** Окно, сдвинутое на `units` единиц оси: плюс — в будущее, минус — в прошлое. */
export function movedBy(view, units) {
    return windowAt(view.scale, view.start + units, view.options);
}

/**
 * Окно, сдвинутое на долю своей ширины: так перетаскивание мышью переводится
 * из пикселей во время. Тянут экран вправо — смотрят в прошлое, поэтому знак
 * обратный.
 */
export function pannedBy(view, fraction) {
    return movedBy(view, -fraction * view.length);
}

/**
 * Смена режима: левый край остаётся на том же моменте. Иначе переключение
 * «месяц → день» уносило бы в случайное место ленты.
 */
export function rescaled(view, scale) {
    const shift = view.options.shift;

    return windowAt(scale, axisOf(scale, shift).toUnits(view.from), view.options);
}

/**
 * Место отрезка в окне, в процентах его ширины.
 *
 * Заказ, начавшийся до окна или кончающийся после него, обрезается по краю —
 * и край помечается, чтобы на диаграмме было видно, что столбик продолжается
 * за границей. Отрезок целиком вне окна не рисуется вовсе.
 *
 * @return {?{left: number, width: number, clippedLeft: boolean, clippedRight: boolean}}
 */
export function placeInWindow(view, startIso, endIso) {
    if (! startIso || ! endIso) {
        return null;
    }

    const start = view.axis.toUnits(parseMoment(startIso));
    const end = view.axis.toUnits(parseMoment(endIso));
    const windowEnd = view.start + view.length;

    if (end <= view.start || start >= windowEnd) {
        return null;
    }

    const left = percentOf(view, start);

    return {
        left,
        width: percentOf(view, end) - left,
        clippedLeft: start < view.start,
        clippedRight: end > windowEnd
    };
}

/**
 * Место точки в окне (ромб готовности, линия «сейчас»), в процентах.
 *
 * Вне окна — null: обрезать точку по краю нельзя, иначе ромб готовности
 * прилипнет к границе и соврёт про срок.
 */
export function pointInWindow(view, iso) {
    if (! iso) {
        return null;
    }

    const units = view.axis.toUnits(parseMoment(iso));

    if (units < view.start || units > view.start + view.length) {
        return null;
    }

    return percentOf(view, units);
}

/**
 * Момент в точке окна: `ratio` — доля ширины от левого края, 0…1.
 * Нужен броску заказа: место в очереди ищется по времени, а не по пикселям.
 */
export function momentAt(view, ratio) {
    const clamped = Math.min(1, Math.max(0, ratio));

    return view.axis.fromUnits(view.start + clamped * view.length);
}

/**
 * Где момент относительно окна, в долях его ширины: 0 — левый край,
 * 1 — правый, меньше нуля и больше единицы — за краем.
 */
export function ratioOf(view, iso) {
    return (view.axis.toUnits(parseMoment(iso)) - view.start) / view.length;
}

/** Виден ли момент в окне: по нему кнопка «Сегодня» гаснет. */
export function showsMoment(view, iso) {
    const ratio = ratioOf(view, iso);

    return ratio >= 0 && ratio <= 1;
}

/**
 * Границы смены приходят с сервера из настройки, то есть из .env.
 *
 * Перевёрнутые или бессмысленные часы дали бы ось нулевой либо отрицательной
 * длины, а на неё делится положение каждого столбика — поэтому такие значения
 * заменяются значениями по умолчанию, а не «как-нибудь» исправляются.
 */
function normalizeShift(shift) {
    const from = clampHour(shift?.from, DEFAULT_SHIFT.from, 0, 23);
    const to = clampHour(shift?.to, DEFAULT_SHIFT.to, 1, 24);

    return to > from ? { from, to } : { ...DEFAULT_SHIFT };
}

function clampHour(value, fallback, min, max) {
    return Number.isInteger(value) ? Math.min(Math.max(value, min), max) : fallback;
}

/**
 * Колонки — целые единицы оси, задевающие окно. Крайние видны частично:
 * их место и ширина считаются так же, как у столбика, и обрезаются краем.
 */
function units(view) {
    const list = [];

    for (let unit = Math.floor(view.start); unit < view.start + view.length; unit++) {
        list.push(unit);
    }

    return list;
}

function slot(view, from, to) {
    const left = percentOf(view, from);

    return { left, width: percentOf(view, to) - left };
}

/** Месяц и неделя: колонка — сутки. */
function dayColumns(view) {
    const today = view.options.today;

    return units(view).map((unit) => {
        const day = new Date(unit * DAY_MS);
        const key = toIso(day);
        const weekday = day.getUTCDay();

        return {
            key,
            label: view.scale === 'week' ? `${WEEKDAYS_SHORT[weekday]} ${day.getUTCDate()}` : String(day.getUTCDate()),
            ...slot(view, unit, unit + 1),
            weekend: weekday === 0 || weekday === 6,
            past: today !== null && key < today,
            today: key === today
        };
    });
}

function weekColumns(view) {
    const today = view.options.today;
    const first = Math.floor(view.start);
    const firstMonday = first - ((new Date(first * DAY_MS).getUTCDay() + 6) % 7);
    const list = [];

    for (let monday = firstMonday; monday < view.start + view.length; monday += 7) {
        const from = new Date(monday * DAY_MS);
        const to = new Date((monday + 6) * DAY_MS);

        list.push({
            key: toIso(from),
            label: `${isoWeek(from)} нед.`,
            ...slot(view, monday, monday + 7),
            weekend: false,
            past: today !== null && toIso(to) < today,
            today: today !== null && toIso(from) <= today && today <= toIso(to)
        });
    }

    return list;
}

function calendarMonthGroups(view) {
    const end = view.start + view.length;
    const first = new Date(Math.floor(view.start) * DAY_MS);
    const list = [];

    for (
        let month = Date.UTC(first.getUTCFullYear(), first.getUTCMonth(), 1);
        month / DAY_MS < end;
        month = Date.UTC(new Date(month).getUTCFullYear(), new Date(month).getUTCMonth() + 1, 1)
    ) {
        const date = new Date(month);
        const next = Date.UTC(date.getUTCFullYear(), date.getUTCMonth() + 1, 1);

        list.push({
            key: toIso(date).slice(0, 7),
            label: `${MONTHS_FULL[date.getUTCMonth()]} ${date.getUTCFullYear()}`,
            ...slot(view, month / DAY_MS, next / DAY_MS)
        });
    }

    return list;
}

function quarterTitle(view) {
    const first = new Date(Math.floor(view.start) * DAY_MS);
    const last = new Date((Math.ceil(view.start + view.length) - 1) * DAY_MS);
    const firstYear = first.getUTCFullYear() === last.getUTCFullYear() ? '' : ` ${first.getUTCFullYear()}`;

    return `${shortDate(first)}${firstYear} — ${shortDate(last)} ${last.getUTCFullYear()}`;
}

/** День: колонка — час смены. */
function hourColumns(view) {
    const today = view.options.today;

    return units(view).map((unit) => {
        const moment = view.axis.fromUnits(unit);
        const key = toIso(moment);
        const weekday = moment.getUTCDay();

        return {
            key: `${key}T${moment.getUTCHours()}`,
            label: label(moment.getUTCHours()),
            ...slot(view, unit, unit + 1),
            weekend: weekday === 0 || weekday === 6,
            past: today !== null && key < today,
            today: key === today
        };
    });
}

/**
 * Верхняя строка шапки собирается из колонок: подряд идущие колонки с одним
 * ключом группы склеиваются в одну.
 */
function groupsBy(columns, keyOf, labelOf) {
    const groups = [];

    columns.forEach((column) => {
        const key = keyOf(column);
        const previous = groups[groups.length - 1];

        if (previous && previous.key === key) {
            previous.width += column.width;

            return;
        }

        groups.push({ key, label: labelOf(column), firstDay: column.key.slice(0, 10), left: column.left, width: column.width });
    });

    return groups;
}

/** Месяц: сверху недели. */
function weekGroups(view) {
    return groupsBy(
        view.columns,
        (column) => String(isoWeek(dayOf(column))),
        (column) => `${isoWeek(dayOf(column))} неделя`
    ).map((group) => {
        const monday = new Date(Date.parse(group.firstDay) - ((new Date(group.firstDay).getUTCDay() + 6) % 7) * DAY_MS);
        const sunday = new Date(monday.getTime() + 6 * DAY_MS);

        const mondayYear = monday.getUTCFullYear() === sunday.getUTCFullYear() ? '' : ` ${monday.getUTCFullYear()}`;

        return {
            ...group,
            dates: `${shortDate(monday)}${mondayYear} — ${shortDate(sunday)}`,
            year: String(sunday.getUTCFullYear())
        };
    });
}

/** Неделя: сверху месяцы. */
function monthGroups(view) {
    return groupsBy(
        view.columns,
        (column) => column.key.slice(0, 7),
        (column) => `${MONTHS_FULL[dayOf(column).getUTCMonth()]} ${dayOf(column).getUTCFullYear()}`
    );
}

/** День: сверху даты смен. */
function dayGroups(view) {
    return groupsBy(
        view.columns,
        (column) => column.key.slice(0, 10),
        (column) => {
            const day = dayOf(column);

            return `${WEEKDAYS_SHORT[day.getUTCDay()]} ${day.getUTCDate()} ${MONTHS_GENITIVE[day.getUTCMonth()]} · смена ${label(view.options.shift.from)} — ${label(view.options.shift.to)}`;
        }
    );
}

/** Заголовок — первый и последний дни, хоть частично попавшие в окно. */
function titleOf(view) {
    const first = dayOf(view.columns[0]);
    const last = dayOf(view.columns[view.columns.length - 1]);

    if (toIso(first) === toIso(last)) {
        return `${WEEKDAYS_FULL[first.getUTCDay()]}, ${first.getUTCDate()} ${MONTHS_GENITIVE[first.getUTCMonth()]} ${first.getUTCFullYear()}`;
    }

    const firstYear = first.getUTCFullYear() === last.getUTCFullYear() ? '' : ` ${first.getUTCFullYear()}`;

    return `${shortDate(first)}${firstYear} — ${shortDate(last)} ${last.getUTCFullYear()}`;
}

function dayOf(column) {
    const [year, month, day] = column.key.slice(0, 10).split('-').map(Number);

    return new Date(Date.UTC(year, month - 1, day));
}

function percentOf(view, units) {
    const value = (units - view.start) / view.length * 100;

    return Math.min(100, Math.max(0, value));
}

function label(value) {
    return String(value).padStart(2, '0') + ':00';
}
