import { describe, expect, it } from 'vitest';
import { canClose, closingError, localInputValue, withClosing } from './closings';

describe('localInputValue', () => {
    it('даёт местное время без секунд', () => {
        expect(localInputValue(new Date(2026, 8, 29, 9, 5, 42))).toBe('2026-09-29T09:05');
    });
});

describe('closingError', () => {
    const now = new Date(2026, 8, 29, 12, 0);

    it('прошлое и «сейчас» годятся', () => {
        expect(closingError('2026-09-28T15:00', now)).toBeNull();
        expect(closingError('2026-09-29T12:00', now)).toBeNull();
    });

    it('будущее — нет', () => {
        expect(closingError('2026-09-29T12:01', now)).toBe('Заказ нельзя закрыть будущим временем.');
    });

    it('пусто — просит указать', () => {
        expect(closingError('', now)).toBe('Укажите дату и время.');
    });
});

describe('withClosing', () => {
    it('добавляет закрытие в UTC', () => {
        const list = withClosing([], 7, '2026-09-28T15:00');

        expect(list).toEqual([{ productionOrderId: 7, closedAt: new Date('2026-09-28T15:00').toISOString() }]);
    });

    it('повторное закрытие заменяет прежнее, чужие остаются', () => {
        const first = withClosing([{ productionOrderId: 3, closedAt: 'x' }], 7, '2026-09-28T15:00');
        const second = withClosing(first, 7, '2026-09-28T16:00');

        expect(second).toHaveLength(2);
        expect(second[1].closedAt).toBe(new Date('2026-09-28T16:00').toISOString());
    });
});

describe('canClose', () => {
    it('настоящий заказ — можно', () => {
        expect(canClose({ isPossible: false, productionOrderId: 5, isInternal: false })).toBe(true);
    });

    it('возможный и внутренний — нельзя', () => {
        expect(canClose({ isPossible: true, productionOrderId: null })).toBe(false);
        expect(canClose({ isPossible: false, productionOrderId: 5, isInternal: true })).toBe(false);
    });
});
