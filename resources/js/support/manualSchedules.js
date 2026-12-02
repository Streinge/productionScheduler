export function serverOffset(now) {
    return now?.match(/([+-]\d{2}:\d{2}|Z)$/)?.[1] ?? 'Z';
}

export function scheduleInput(value, offset) {
    if (!value) return '';
    const sign = offset.startsWith('-') ? -1 : 1;
    const minutes = offset === 'Z' ? 0 : sign * (Number(offset.slice(1, 3)) * 60 + Number(offset.slice(4, 6)));
    const time = new Date(value).getTime();
    return Number.isNaN(time) ? '' : new Date(time + minutes * 60000).toISOString().slice(0, 16);
}

export function scheduleError(start, end) {
    if (!start || !end || Number.isNaN(Date.parse(start)) || Number.isNaN(Date.parse(end))) return 'Укажите дату и время начала и окончания.';
    return end <= start ? 'Окончание должно быть позже начала.' : null;
}

export function withManualSchedule(list, order, start, end, offset, readyAt) {
    const previous = list.find((row) => row.productionOrderId === order.productionOrderId);
    const edit = {
        ...previous,
        productionOrderId: order.productionOrderId,
        version: order.manualScheduleVersion ?? 0,
        ...(start === undefined ? {} : {
            startAt: start === null ? null : `${start}:00${offset}`,
            endAt: end === null ? null : `${end}:00${offset}`,
        }),
        ...(readyAt === undefined ? {} : { readyAt: readyAt ? `${readyAt}:00${offset}` : null }),
    };
    if (start === undefined && previous !== undefined) {
        return list.map((row) => row === previous ? edit : row);
    }
    return [...list.filter((row) => row !== previous), edit];
}
