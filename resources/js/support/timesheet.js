export function draftOf(seamstresses) {
    const draft = {};

    seamstresses.forEach((seamstress) => {
        draft[seamstress.id] = {};

        Object.entries(seamstress.days).forEach(([date, amount]) => {
            draft[seamstress.id][date] = String(Number(amount));
        });
    });

    return draft;
}

export function isAmount(value) {
    const text = String(value).trim().replace(',', '.');

    return text !== '' && Number.isFinite(Number(text)) && Number(text) >= 0;
}

export function amountOf(value) {
    return Number(String(value).trim().replace(',', '.'));
}

export function changedCells(seamstresses, draft) {
    const cells = [];

    seamstresses.forEach((seamstress) => {
        Object.entries(draft[seamstress.id] ?? {}).forEach(([date, value]) => {
            if (! isAmount(value)) {
                return;
            }

            const before = seamstress.days[date];

            if (before !== undefined && Number(before) === amountOf(value)) {
                return;
            }

            cells.push({ seamstressId: seamstress.id, date, amount: amountOf(value) });
        });
    });

    return cells;
}

export function wrongCells(draft) {
    const wrong = [];

    Object.entries(draft).forEach(([seamstressId, days]) => {
        Object.entries(days).forEach(([date, value]) => {
            if (! isAmount(value)) {
                wrong.push(`${seamstressId}:${date}`);
            }
        });
    });

    return wrong;
}

export function dayTotal(draft, date) {
    return Object.values(draft).reduce(
        (sum, days) => sum + (isAmount(days[date]) ? amountOf(days[date]) : 0),
        0
    );
}

export function matchesFilter(seamstress, text, onlyDistributed) {
    if (onlyDistributed && seamstress.sectionId === null) {
        return false;
    }

    const needle = text.trim().toLowerCase().replaceAll('ё', 'е');

    if (needle === '') {
        return true;
    }

    return `${seamstress.name} ${seamstress.position ?? ''}`.toLowerCase().replaceAll('ё', 'е').includes(needle);
}
