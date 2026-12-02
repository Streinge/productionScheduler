import { describe, expect, it } from 'vitest';
import {
    costLabel,
    latestOnly,
    pickOurs,
    pickOursRequest,
    searchOneC,
    searchOurs,
    takeFromOneC,
    takeFromOneCRequest
} from './productPicker';

function respond(status, payload) {
    const calls = [];
    const http = async (url, options = {}) => {
        calls.push({ url, options });

        return { ok: status >= 200 && status < 300, status, json: async () => payload };
    };

    return { http, calls };
}

describe('поиск у себя', () => {
    it('не спрашивает сервер, пока введено меньше двух символов', async () => {
        const { http, calls } = respond(200, { items: [{ name: 'x' }] });

        expect(await searchOurs(' д ', http)).toEqual({ items: [], error: null });
        expect(calls).toHaveLength(0);
    });

    it('кодирует кириллицу и пробелы в адресе', async () => {
        const { http, calls } = respond(200, { items: [] });

        await searchOurs('  Костюм Дока ', http);

        expect(calls[0].url).toBe('/products/search?q=%D0%9A%D0%BE%D1%81%D1%82%D1%8E%D0%BC%20%D0%94%D0%BE%D0%BA%D0%B0');
    });

    it('отдаёт найденное', async () => {
        const { http } = respond(200, { items: [{ productId: 1, name: 'Костюм Дока', sewingCost: 540 }] });

        expect((await searchOurs('дока', http)).items[0].name).toBe('Костюм Дока');
    });

    it('сеть упала — сообщение, а не исключение', async () => {
        const http = async () => { throw new TypeError('Failed to fetch'); };

        expect(await searchOurs('дока', http)).toEqual({ items: [], error: 'Сервер не ответил, попробуйте ещё раз.' });
    });
});

describe('поиск в 1С', () => {
    it('сообщает, что нашлось только по словам', async () => {
        const { http } = respond(200, { items: [{ ref: 'a1', name: 'Костюм Дока летний' }], byWords: true });

        const found = await searchOneC('Костюм мужской Дока', http);

        expect(found.byWords).toBe(true);
        expect(found.items).toHaveLength(1);
    });

    it('1С недоступна — показывает сообщение сервера', async () => {
        const { http } = respond(503, { message: 'База 1С сейчас недоступна, попробуйте позже.' });

        expect((await searchOneC('дока', http)).error).toBe('База 1С сейчас недоступна, попробуйте позже.');
    });

    it('короткий запрос не уходит на сервер и объясняет почему', async () => {
        const { http, calls } = respond(200, {});

        expect((await searchOneC('д', http)).error).toBe('Введите не меньше 2 символов.');
        expect(calls).toHaveLength(0);
    });
});

describe('выбор изделия', () => {
    it('наше изделие уходит на свой адрес и без цены', () => {
        expect(pickOursRequest({ productId: 7, sewingCost: null }, '')).toEqual({ url: '/products/7/pick', body: {} });
    });

    it('изделие из 1С уходит по ref и без цены: цену 1С сервер перечитает сам', () => {
        expect(takeFromOneCRequest({ ref: 'a1', sewingCost: 540 }, '')).toEqual({ url: '/products/from-1c', body: { ref: 'a1' } });
    });

    it('введённая цена уходит числом', () => {
        expect(takeFromOneCRequest({ ref: 'a1' }, '610.5').body).toEqual({ ref: 'a1', sewingCost: 610.5 });
        expect(pickOursRequest({ productId: 7 }, '610').body).toEqual({ sewingCost: 610 });
    });

    it('отдаёт изделие с ценой', async () => {
        const { http, calls } = respond(200, { item: { productId: 7, name: 'Костюм Дока', sewingCost: 540 } });

        const taken = await pickOurs({ productId: 7 }, '', http);

        expect(taken).toEqual({ item: { productId: 7, name: 'Костюм Дока', sewingCost: 540 }, needsCost: false, error: null });
        expect(calls[0].options.method).toBe('POST');
    });

    it('сервер просит цену — needsCost и его сообщение', async () => {
        const { http } = respond(422, { message: 'Нужна цена пошива: в 1С её нет — укажите цену за единицу.', needsCost: true });

        const taken = await takeFromOneC({ ref: 'a1' }, '', http);

        expect(taken.needsCost).toBe(true);
        expect(taken.error).toBe('Нужна цена пошива: в 1С её нет — укажите цену за единицу.');
    });

    it('отказ сервера без цены — только сообщение', async () => {
        const { http } = respond(422, { message: 'У изделия в 1С нет артикула — заведите артикул в 1С.', needsCost: false });

        expect(await takeFromOneC({ ref: 'a1' }, '', http)).toEqual({
            item: null,
            needsCost: false,
            error: 'У изделия в 1С нет артикула — заведите артикул в 1С.'
        });
    });

    it('неверная цена — понятное сообщение, и поле цены остаётся', async () => {
        const { http } = respond(422, { message: 'The sewing cost field must be greater than 0.', errors: { sewingCost: ['...'] } });

        const taken = await pickOurs({ productId: 7 }, '0', http);

        expect(taken.error).toBe('Цена пошива должна быть больше нуля.');
        expect(taken.needsCost).toBe(true);
    });

    it('сеть упала — сообщение, а не исключение', async () => {
        const http = async () => { throw new TypeError('Failed to fetch'); };

        expect((await pickOurs({ productId: 7 }, '', http)).error).toBe('Сервер не ответил, попробуйте ещё раз.');
    });
});

describe('ответ на устаревший запрос', () => {
    it('выбрасывается, если за это время ушёл запрос новее', async () => {
        const latest = latestOnly();
        let releaseSlow;
        const slow = latest(() => new Promise((resolve) => { releaseSlow = () => resolve('старый'); }));
        const fresh = latest(async () => 'свежий');

        expect(await fresh).toBe('свежий');
        releaseSlow();
        expect(await slow).toBeNull();
    });
});

describe('подпись цены', () => {
    it('рубли с разрядами, пустая цена — «нет цены»', () => {
        expect(costLabel(1540)).toBe('1 540 ₽');
        expect(costLabel(null)).toBe('нет цены');
    });
});
