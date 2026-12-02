import { describe, expect, it } from 'vitest';
import { isRefreshed, toRefreshPayload, withRefresh } from './refreshes';

describe('обновление заказа из 1С', () => {
    it('добавляет заказ без отпечатка', () => {
        expect(withRefresh([], 5)).toEqual([{ productionOrderId: 5, signature: null, orderIds: [5] }]);
    });

    it('не добавляет обновлённый заказ второй раз', () => {
        const list = [{ productionOrderId: 5, signature: 'a', orderIds: [5, 7] }];

        expect(withRefresh(list, 5)).toBe(list);
        expect(withRefresh(list, 7)).toBe(list);
    });

    it('узнаёт «выш» обновлённого пошивного', () => {
        const list = [{ productionOrderId: 5, signature: 'a', orderIds: [5, 7] }];

        expect(isRefreshed(list, 7)).toBe(true);
        expect(isRefreshed(list, 8)).toBe(false);
    });

    it('отправляет на сервер только заказ и отпечаток', () => {
        expect(toRefreshPayload([{ productionOrderId: 5, signature: 'a', orderIds: [5, 7] }]))
            .toEqual([{ productionOrderId: 5, signature: 'a' }]);
    });
});
