import { describe, expect, it } from 'vitest';
import { serverOffset, scheduleInput, scheduleError, withManualSchedule } from './manualSchedules';

describe('ручные даты', () => {
    it('использует время сервера независимо от часового пояса браузера', () => {
        expect(serverOffset('2026-11-17T12:00:00+05:00')).toBe('+05:00');
        expect(scheduleInput('2026-11-17T04:15:00Z', '+05:00')).toBe('2026-11-17T09:15');
        expect(scheduleInput('2026-11-17T04:15:00Z', '-03:00')).toBe('2026-11-17T01:15');
    });
    it('проверяет обе границы и сохраняет пустые промежутки допустимыми', () => {
        expect(scheduleError('', '')).not.toBeNull();
        expect(scheduleError('2026-11-17T12:00', '2026-11-17T11:00')).not.toBeNull();
        expect(scheduleError('2026-11-17T12:00', '2026-11-17T12:00')).not.toBeNull();
        expect(scheduleError('2026-11-20T12:00', '2026-11-20T13:00')).toBeNull();
    });
    it('заменяет правку только выбранного заказа и поддерживает сброс', () => {
        const other = { productionOrderId: 2, version: 1, startAt: 'x', endAt: 'y' };
        const order = { productionOrderId: 1, manualScheduleVersion: 3 };
        const rows = withManualSchedule([other], order, '2026-11-17T09:15', '2026-11-17T11:45', '+05:00');
        expect(rows[0]).toEqual(other);
        expect(rows[1]).toEqual({ productionOrderId: 1, version: 3, startAt: '2026-11-17T09:15:00+05:00', endAt: '2026-11-17T11:45:00+05:00' });
        expect(withManualSchedule(rows, order, null, null, '+05:00')[1]).toEqual({ productionOrderId: 1, version: 3, startAt: null, endAt: null });
    });
    it('добавляет и очищает готовность отдельно от границ пошива', () => {
        const order = { productionOrderId: 1 };
        const readyOnly = withManualSchedule([], order, undefined, undefined, '+05:00', '2026-11-17T07:15');
        expect(readyOnly[0]).toEqual({ productionOrderId: 1, version: 0, readyAt: '2026-11-17T07:15:00+05:00' });
        const combined = withManualSchedule(readyOnly, order, null, null, '+05:00');
        expect(combined[0]).toEqual({ ...readyOnly[0], startAt: null, endAt: null });
        expect(withManualSchedule(combined, order, undefined, undefined, '+05:00', '')[0])
            .toEqual({ ...combined[0], readyAt: null });
    });
});
