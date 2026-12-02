/**
 * Выбор изделия для возможного заказа.
 *
 * Сначала ищем у себя (автокомплит по мере ввода), не нашли — менеджер вводит
 * название, и сервер ищет в справочнике 1С. Выбранное в 1С изделие сервер
 * заводит у нас; цену менеджер вводит, только если её нет ни в 1С, ни у нас.
 */

export const MIN_LENGTH = 2;

const UNAVAILABLE = 'Сервер не ответил, попробуйте ещё раз.';

/**
 * Ответ на поздний запрос не должен затирать ответ на свежий: автокомплит
 * шлёт запрос на каждую паузу в наборе, а ответы приходят в любом порядке.
 * Возвращает null, если пока ждали, был отправлен запрос новее.
 */
export function latestOnly() {
    let last = 0;

    return async (request) => {
        const id = ++last;
        const result = await request();

        return id === last ? result : null;
    };
}

async function getJson(http, url) {
    let response;

    try {
        response = await http(url, { headers: { Accept: 'application/json' } });
    } catch {
        return { ok: false, payload: { message: UNAVAILABLE } };
    }

    const payload = await response.json().catch(() => ({}));

    return { ok: response.ok, payload };
}

export async function searchOurs(query, http = fetch) {
    if (query.trim().length < MIN_LENGTH) {
        return { items: [], error: null };
    }

    const { ok, payload } = await getJson(http, `/products/search?q=${encodeURIComponent(query.trim())}`);

    return ok
        ? { items: payload.items ?? [], error: null }
        : { items: [], error: payload.message ?? UNAVAILABLE };
}

export async function searchOneC(query, http = fetch) {
    if (query.trim().length < MIN_LENGTH) {
        return { items: [], byWords: false, error: `Введите не меньше ${MIN_LENGTH} символов.` };
    }

    const { ok, payload } = await getJson(http, `/products/search-1c?q=${encodeURIComponent(query.trim())}`);

    return ok
        ? { items: payload.items ?? [], byWords: payload.byWords === true, error: null }
        : { items: [], byWords: false, error: payload.message ?? UNAVAILABLE };
}

/**
 * Цена у изделия есть не всегда — но решает это сервер: у цены из 1С
 * приоритет, а однажды введённую менеджером цену повторно не спрашивают.
 * Поэтому выбор уходит без цены, и поле цены появляется, только если сервер
 * ответил needsCost.
 */
function withCost(body, enteredCost) {
    return enteredCost === null || enteredCost === undefined || enteredCost === ''
        ? body
        : { ...body, sewingCost: Number(enteredCost) };
}

export function pickOursRequest(item, enteredCost) {
    return { url: `/products/${item.productId}/pick`, body: withCost({}, enteredCost) };
}

export function takeFromOneCRequest(item, enteredCost) {
    return { url: '/products/from-1c', body: withCost({ ref: item.ref }, enteredCost) };
}

async function choose({ url, body }, http) {
    let response;

    try {
        response = await http(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': globalThis.document?.querySelector('meta[name="csrf-token"]')?.content ?? ''
            },
            body: JSON.stringify(body)
        });
    } catch {
        return { item: null, needsCost: false, error: UNAVAILABLE };
    }

    const payload = await response.json().catch(() => ({}));

    if (! response.ok) {
        const validation = payload.errors?.sewingCost?.[0];

        return {
            item: null,
            needsCost: payload.needsCost === true || validation !== undefined,
            error: validation ? 'Цена пошива должна быть больше нуля.' : (payload.message ?? UNAVAILABLE)
        };
    }

    return { item: payload.item, needsCost: false, error: null };
}

export function pickOurs(item, enteredCost, http = fetch) {
    return choose(pickOursRequest(item, enteredCost), http);
}

export function takeFromOneC(item, enteredCost, http = fetch) {
    return choose(takeFromOneCRequest(item, enteredCost), http);
}

export function costLabel(cost) {
    if (cost === null || cost === undefined) {
        return 'нет цены';
    }

    return `${Number(cost).toLocaleString('ru-RU')} ₽`;
}
