import { describe, expect, it } from 'vitest';
import { findPlanOrders } from './orderSearch';

const orders = [
    { productionOrderId: 1, orderNumber: 'И0000008180', counterparty: 'Тест Альфа' },
    { productionOrderId: 2, orderNumber: 'И0000000818', counterparty: 'Тест Берёза' },
    { productionOrderId: 3, orderNumber: 'И0000000818выш', counterparty: 'Тест Берёза' },
    { productionOrderId: 4, orderNumber: 'И0000000919', counterparty: null },
];

describe('поиск заказов плана', () => {
    it('находит номер из обращения, даже если в нём пропущен ведущий ноль', () => {
        expect(findPlanOrders(orders, 'И000000818').map((order) => order.productionOrderId)).toEqual([2, 1, 3]);
    });

    it('принимает регистр, пробелы и короткий номер', () => {
        for (const query of [' и0000000818 ', 'И 0000000818', 'и818', '818']) {
            expect(findPlanOrders(orders, query).some((order) => order.productionOrderId === 2)).toBe(true);
        }
    });

    it('ищет по контрагенту без учёта регистра и ё', () => {
        expect(findPlanOrders(orders, 'БЕРЕЗА').map((order) => order.productionOrderId)).toEqual([2, 3]);
    });

    it('не возвращает все заказы для пустой строки и не падает на пустых полях', () => {
        expect(findPlanOrders(orders, '  ')).toEqual([]);
        expect(findPlanOrders(orders, 'неизвестный')).toEqual([]);
        expect(findPlanOrders([{}], '818')).toEqual([]);
    });
});
