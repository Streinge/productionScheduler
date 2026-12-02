import { describe, expect, it } from 'vitest';
import {
    momentAt,
    movedBy,
    openingWindow,
    pannedBy,
    placeInWindow,
    pointInWindow,
    ratioOf,
    rescaled,
    showsMoment,
    windowAt
} from './scaleWindow';

const SHIFT = { shift: { from: 8, to: 20 }, today: '2026-09-27' };
const NOW = '2026-09-27T13:30:00+05:00';

/** Окно дня с левым краем в заданный момент (стенные часы, UTC). */
function dayFrom(iso) {
    const units = openingWindow('day', NOW, SHIFT).axis.toUnits(new Date(iso));

    return windowAt('day', units, SHIFT);
}

const MONTH = windowAt('month', Date.UTC(2026, 8, 24) / 86400000, SHIFT);

describe('окно при открытии', () => {
    it('месяц — 31 день от линии «сейчас», прошлого слева нет', () => {
        const month = openingWindow('month', NOW, SHIFT);

        expect(month.length).toBe(31);
        expect(month.from.toISOString()).toBe('2026-09-27T13:30:00.000Z');
        expect(month.to.toISOString()).toBe('2026-10-28T13:30:00.000Z');
        expect(pointInWindow(month, NOW)).toBe(0);
        expect(month.columns[0].today).toBe(true);
        expect(month.title).toBe('27 сен — 28 окт 2026');
    });

    it('в конце месяца видно и следующий месяц — ради этого окно и плавающее', () => {
        const month = openingWindow('month', '2026-09-30T10:00:00+05:00', SHIFT);

        expect(month.columns.map((column) => column.key)).toContain('2026-10-20');
    });

    it('неделя — 7 дней от линии «сейчас»', () => {
        const week = openingWindow('week', NOW, SHIFT);

        expect(week.length).toBe(7);
        expect(week.columns[0].key).toBe('2026-09-27');
        expect(week.columns[0].label).toBe('вс 27');
        expect(week.columns[0].today).toBe(true);
    });

    it('день — одна смена, «сейчас» у левого края', () => {
        const day = openingWindow('day', NOW, SHIFT);

        expect(day.length).toBe(12);
        expect(day.from.toISOString()).toBe('2026-09-27T13:30:00.000Z');
        expect(pointInWindow(day, NOW)).toBe(0);
    });

    it('3 месяца — 90 дней, колонка — неделя с номером, сверху месяцы', () => {
        const quarter = openingWindow('quarter', NOW, SHIFT);

        expect(quarter.length).toBe(90);
        expect(pointInWindow(quarter, NOW)).toBe(0);
        expect(quarter.columns[0]).toMatchObject({
            key: '2026-09-21',
            label: '39 нед.',
            left: 0,
            today: true,
            past: false
        });
        expect(quarter.columns[1]).toMatchObject({ key: '2026-09-28', label: '40 нед.' });
        expect(quarter.columns.reduce((sum, column) => sum + column.width, 0)).toBeCloseTo(100, 5);
        expect(quarter.groups.map((group) => group.label)).toEqual([
            'сентябрь 2026', 'октябрь 2026', 'ноябрь 2026', 'декабрь 2026'
        ]);
        expect(quarter.groups.reduce((sum, group) => sum + group.width, 0)).toBeCloseTo(100, 5);
        expect(quarter.title).toBe('27 сен — 26 дек 2026');
    });
});

describe('колонки и шапка', () => {
    it('помечают выходные, прошедшие дни и сегодня', () => {
        const month = MONTH;
        const columns = Object.fromEntries(month.columns.map((column) => [column.key, column]));

        expect(columns['2026-09-26'].weekend).toBe(true);
        expect(columns['2026-09-25'].weekend).toBe(false);
        expect(columns['2026-09-26'].past).toBe(true);
        expect(columns['2026-09-27'].past).toBe(false);
    });

    it('колонки на краях обрезаются, а вместе занимают ровно окно', () => {
        const month = movedBy(MONTH, 0.5);

        expect(month.columns).toHaveLength(32);
        expect(month.columns[0].left).toBe(0);
        expect(month.columns[0].width).toBeCloseTo(100 / 31 / 2, 5);
        expect(month.columns.reduce((sum, column) => sum + column.width, 0)).toBeCloseTo(100, 5);
    });

    it('месяц делит шапку на недели, неделя — на месяцы', () => {
        const month = MONTH;

        expect(month.groups[0]).toMatchObject({ label: '39 неделя', dates: '21 сен — 27 сен' });
        expect(month.groups[1]).toMatchObject({ label: '40 неделя', dates: '28 сен — 4 окт', year: '2026' });

        const newYear = openingWindow('month', '2025-12-20T10:00:00+05:00', SHIFT);
        const crossing = newYear.groups.find((group) => group.label === '1 неделя');

        expect(crossing).toMatchObject({ dates: '29 дек 2025 — 4 янв', year: '2026' });
        expect(month.groups.reduce((sum, group) => sum + group.width, 0)).toBeCloseTo(100, 5);

        const week = openingWindow('week', '2026-09-29T10:00:00+05:00', SHIFT);

        expect(week.groups.map((group) => group.label)).toEqual(['сентябрь 2026', 'октябрь 2026']);
    });

    it('день размечен часами смены, ночь пропущена', () => {
        const day = dayFrom('2026-09-27T16:00:00Z');

        expect(day.columns.map((column) => column.label)).toEqual([
            '16:00', '17:00', '18:00', '19:00',
            '08:00', '09:00', '10:00', '11:00', '12:00', '13:00', '14:00', '15:00'
        ]);
        expect(day.groups).toHaveLength(2);
        expect(day.groups[0].label).toBe('вс 27 сентября · смена 08:00 — 20:00');
        expect(day.title).toBe('27 сен — 28 сен 2026');
    });

    it('негодные границы смены заменяются значениями по умолчанию', () => {
        [{ from: 20, to: 8 }, { from: 8, to: 8 }, { from: '8', to: '20' }, {}, undefined].forEach((shift) => {
            const day = openingWindow('day', NOW, { shift });

            expect(day.length).toBe(12);
        });
    });
});

describe('движение окна', () => {
    it('тянут экран вправо — окно уходит в прошлое', () => {
        const month = MONTH;
        const moved = pannedBy(month, 0.1);

        expect(moved.start).toBeCloseTo(month.start - 3.1, 5);
    });

    it('смена режима оставляет левый край на месте', () => {
        const month = MONTH;

        expect(rescaled(month, 'week').from.toISOString()).toBe(month.from.toISOString());

        // В режиме дня полночь вне смены — край встаёт на начало смены того же дня.
        expect(rescaled(month, 'day').from.toISOString()).toBe('2026-09-24T08:00:00.000Z');
    });

    it('видит, показан ли момент', () => {
        const month = MONTH;

        expect(showsMoment(month, NOW)).toBe(true);
        expect(showsMoment(movedBy(month, 10), NOW)).toBe(false);
    });

    it('момент в точке окна и обратно', () => {
        const month = MONTH;
        const moment = momentAt(month, 0.5);

        // Середина 31 дня — полдень смены 08–20, то есть 14:00.
        expect(moment.toISOString()).toBe('2026-10-09T14:00:00.000Z');
        expect(ratioOf(month, '2026-10-09T14:00:00+05:00')).toBeCloseTo(0.5, 5);
        expect(ratioOf(month, '2026-11-30T00:00:00+05:00')).toBeGreaterThan(1);
    });
});

describe('место заказа в окне', () => {
    const month = MONTH;

    it('считается долей окна, а не пикселями', () => {
        const place = placeInWindow(month, '2026-09-24T00:00:00+05:00', '2026-10-09T14:00:00+05:00');

        expect(place.left).toBe(0);
        expect(place.width).toBeCloseTo(50, 5);
        expect(place.clippedLeft).toBe(false);
    });

    it('обрезается по краям окна и помечает обрезанный край', () => {
        const place = placeInWindow(month, '2026-09-20T00:00:00+05:00', '2026-11-20T00:00:00+05:00');

        expect(place.left).toBe(0);
        expect(place.width).toBe(100);
        expect(place.clippedLeft).toBe(true);
        expect(place.clippedRight).toBe(true);
    });

    it('заказ вне окна не рисуется вовсе', () => {
        expect(placeInWindow(month, '2026-11-02T00:00:00+05:00', '2026-11-05T00:00:00+05:00')).toBeNull();
        expect(placeInWindow(month, '2026-08-02T00:00:00+05:00', '2026-08-05T00:00:00+05:00')).toBeNull();
        expect(placeInWindow(month, null, null)).toBeNull();
    });

    it('точка готовности вне окна не прилипает к краю', () => {
        expect(pointInWindow(month, '2026-11-16T00:00:00+05:00')).toBeNull();
        expect(pointInWindow(month, null)).toBeNull();
    });

    it('в окне дня заказ через ночь рисуется сплошным: ночь занимает ноль ширины', () => {
        const day = dayFrom('2026-09-27T16:00:00Z');

        // 18:00 сегодня — 10:00 завтра: два часа до конца смены и два часа утром.
        const place = placeInWindow(day, '2026-09-27T18:00:00+05:00', '2026-09-28T10:00:00+05:00');

        expect(place.left).toBeCloseTo(100 * 2 / 12, 5);
        expect(place.width).toBeCloseTo(100 * 4 / 12, 5);
    });
});
