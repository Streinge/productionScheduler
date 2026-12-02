function text(value) {
    return String(value ?? '').normalize('NFKC').toLowerCase().replaceAll('ё', 'е').trim().replace(/\s+/g, ' ');
}

function number(value) {
    return text(value).replace(/\s/g, '').replace(/^([a-zа-я]*)0+(?=\d)/u, '$1');
}

/** Поиск в открытом плане: точный номер первым, затем частичные совпадения. */
export function findPlanOrders(orders, query) {
    const needle = text(query);
    if (! needle) {
        return [];
    }

    const numberNeedle = number(query);
    return orders
        .map((order, index) => {
            const orderNumber = number(order.orderNumber);
            const exact = orderNumber !== '' && orderNumber === numberNeedle;
            const matches = exact || text(order.orderNumber).includes(needle)
                || (numberNeedle !== '' && orderNumber.includes(numberNeedle))
                || text(order.counterparty).includes(needle);
            return { order, index, exact, matches };
        })
        .filter((result) => result.matches)
        .sort((a, b) => Number(b.exact) - Number(a.exact) || a.index - b.index)
        .map((result) => result.order);
}
