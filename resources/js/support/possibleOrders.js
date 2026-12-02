/**
 * Возможные заказы: живут только в браузере автора, пока он не сохранил
 * вариант. На сервер уходят целиком с каждым пересчётом — как переносы, — и
 * сервер ставит их в конец очереди выбранного участка.
 */

/**
 * Ключ строки диаграммы. У возможного заказа нет `productionOrderId`, и без
 * своего ключа все возможные заказы получили бы один и тот же `null`.
 */
export function rowKey(order) {
    return order.isPossible ? `p${order.possibleKey}` : `o${order.productionOrderId}`;
}

/** Ключ нового возможного заказа: сервер принимает `[A-Za-z0-9_-]{1,40}`. */
export function newKey(now = Date.now(), random = Math.random) {
    return now.toString(36) + Math.floor(random() * 36 ** 4).toString(36);
}

/** Что не так с формой; `null` — всё заполнено. */
export function formError(form) {
    if (! form.product) {
        return 'Выберите изделие.';
    }

    const quantity = Number(form.quantity);

    if (! Number.isInteger(quantity) || quantity < 1) {
        return 'Количество — целое число, не меньше 1.';
    }

    if (! form.workshopSectionId) {
        return 'Выберите участок.';
    }

    return null;
}

export function withPossible(list, form, key) {
    return [...list, {
        key,
        productId: form.product.productId,
        productName: form.product.name,
        sku: form.product.sku,
        quantity: Number(form.quantity),
        workshopSectionId: Number(form.workshopSectionId),
        position: null,
        desiredReadyAt: form.desiredReadyAt || null,
        counterparty: blankToNull(form.counterparty),
        comment: blankToNull(form.comment)
    }];
}

export function movedPossible(list, key, sectionId, position) {
    const order = list.find((item) => item.key === key);

    if (! order) {
        return list;
    }

    return [...withoutPossible(list, key), { ...order, workshopSectionId: sectionId, position }];
}

export function withoutPossible(list, key) {
    return list.filter((order) => order.key !== key);
}

/** То, что принимает сервер: без названия и артикула — их он берёт у себя. */
export function toPayload(list) {
    return list.map((order) => ({
        key: order.key,
        productId: order.productId,
        quantity: order.quantity,
        workshopSectionId: order.workshopSectionId,
        position: order.position ?? null,
        desiredReadyAt: order.desiredReadyAt,
        counterparty: order.counterparty,
        comment: order.comment
    }));
}

function blankToNull(value) {
    const text = (value ?? '').trim();

    return text === '' ? null : text;
}
