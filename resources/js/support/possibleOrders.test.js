import { describe, expect, it } from 'vitest';
import { formError, movedPossible, newKey, rowKey, toPayload, withoutPossible, withPossible } from './possibleOrders';

const product = { productId: 7, name: 'Костюм Дока', sku: 'КОС066', sewingCost: 176 };

const form = {
    product,
    quantity: '12',
    workshopSectionId: '3',
    desiredReadyAt: '2026-10-15',
    counterparty: '  ООО «Ромашка» ',
    comment: ''
};

describe('rowKey', () => {
    it('различает настоящий и возможный заказ', () => {
        expect(rowKey({ isPossible: false, productionOrderId: 12 })).toBe('o12');
        expect(rowKey({ isPossible: true, productionOrderId: null, possibleKey: 'abc' })).toBe('pabc');
    });

    it('у двух возможных заказов ключи разные', () => {
        const first = rowKey({ isPossible: true, productionOrderId: null, possibleKey: 'a' });
        const second = rowKey({ isPossible: true, productionOrderId: null, possibleKey: 'b' });

        expect(first).not.toBe(second);
    });
});

describe('newKey', () => {
    it('подходит под правило сервера', () => {
        expect(newKey()).toMatch(/^[A-Za-z0-9_-]{1,40}$/);
    });

    it('разный при разном случайном числе', () => {
        expect(newKey(1000, () => 0.1)).not.toBe(newKey(1000, () => 0.9));
    });
});

describe('formError', () => {
    it('заполненная форма без ошибок', () => {
        expect(formError(form)).toBeNull();
    });

    it('без изделия', () => {
        expect(formError({ ...form, product: null })).toBe('Выберите изделие.');
    });

    it('дробное, нулевое и пустое количество', () => {
        expect(formError({ ...form, quantity: '2.5' })).not.toBeNull();
        expect(formError({ ...form, quantity: '0' })).not.toBeNull();
        expect(formError({ ...form, quantity: '' })).not.toBeNull();
    });

    it('без участка', () => {
        expect(formError({ ...form, workshopSectionId: '' })).toBe('Выберите участок.');
    });
});

describe('список', () => {
    it('добавляет с числами и пустыми строками как null', () => {
        const [order] = withPossible([], form, 'k1');

        expect(order).toMatchObject({
            key: 'k1',
            productId: 7,
            productName: 'Костюм Дока',
            quantity: 12,
            workshopSectionId: 3,
            counterparty: 'ООО «Ромашка»',
            comment: null
        });
    });

    it('без даты — null', () => {
        expect(withPossible([], { ...form, desiredReadyAt: '' }, 'k1')[0].desiredReadyAt).toBeNull();
    });

    it('убирает по ключу', () => {
        const list = withPossible(withPossible([], form, 'k1'), form, 'k2');

        expect(withoutPossible(list, 'k1').map((order) => order.key)).toEqual(['k2']);
    });

    it('перенесённый — с новым участком и местом, в конец списка', () => {
        const list = withPossible(withPossible([], form, 'k1'), form, 'k2');
        const moved = movedPossible(list, 'k1', 5, 2);

        expect(moved.map((order) => order.key)).toEqual(['k2', 'k1']);
        expect(moved[1]).toMatchObject({ workshopSectionId: 5, position: 2, productId: 7 });
        expect(toPayload(moved)[1].position).toBe(2);
    });

    it('неизвестный ключ — список как был', () => {
        const list = withPossible([], form, 'k1');

        expect(movedPossible(list, 'zz', 5, 0)).toBe(list);
    });

    it('на сервер уходит без названия и артикула', () => {
        const [payload] = toPayload(withPossible([], form, 'k1'));

        expect(payload).toEqual({
            key: 'k1',
            productId: 7,
            quantity: 12,
            workshopSectionId: 3,
            position: null,
            desiredReadyAt: '2026-10-15',
            counterparty: 'ООО «Ромашка»',
            comment: null
        });
    });
});
