import { describe, expect, it } from 'vitest';
import { closedLabel, mergeClosed, missingRanges, wantedRange } from './closedOrders';
import { openingWindow } from './scaleWindow';

describe('wantedRange', () => {
    it('месяц: окно и по 31 дню с каждой стороны', () => {
        const view = openingWindow('month', '2026-09-30T10:00:00+05:00');

        expect(wantedRange(view)).toEqual({ from: '2026-08-30', to: '2026-12-01' });
    });

    it('день: три смены подряд, ночь вырезана', () => {
        const view = openingWindow('day', '2026-09-30T10:00:00+05:00', { shift: { from: 8, to: 20 } });

        expect(wantedRange(view)).toEqual({ from: '2026-09-29', to: '2026-10-02' });
    });
});

describe('missingRanges', () => {
    const loaded = { from: '2026-09-01', to: '2026-09-30' };

    it('ничего не загружено — берём всё', () => {
        const wanted = { from: '2026-09-10', to: '2026-10-10' };

        expect(missingRanges(null, wanted)).toEqual({ fetch: [wanted], loaded: wanted });
    });

    it('внутри загруженного — ничего не спрашиваем', () => {
        expect(missingRanges(loaded, { from: '2026-09-05', to: '2026-09-20' })).toEqual({ fetch: [], loaded });
    });

    it('ушли вправо — догружаем только хвост', () => {
        expect(missingRanges(loaded, { from: '2026-09-15', to: '2026-10-15' })).toEqual({
            fetch: [{ from: '2026-10-01', to: '2026-10-15' }],
            loaded: { from: '2026-09-01', to: '2026-10-15' }
        });
    });

    it('ушли влево через границу года', () => {
        expect(missingRanges({ from: '2026-01-01', to: '2026-01-31' }, { from: '2025-12-20', to: '2026-01-10' })).toEqual({
            fetch: [{ from: '2025-12-20', to: '2025-12-31' }],
            loaded: { from: '2025-12-20', to: '2026-01-31' }
        });
    });

    it('окно шире загруженного — догружаем с обеих сторон', () => {
        expect(missingRanges(loaded, { from: '2026-08-25', to: '2026-10-05' }).fetch).toEqual([
            { from: '2026-08-25', to: '2026-08-31' },
            { from: '2026-10-01', to: '2026-10-05' }
        ]);
    });

    it('вплотную к загруженному — отрезок продолжается', () => {
        expect(missingRanges(loaded, { from: '2026-10-01', to: '2026-10-10' })).toEqual({
            fetch: [{ from: '2026-10-01', to: '2026-10-10' }],
            loaded: { from: '2026-09-01', to: '2026-10-10' }
        });
    });

    it('далеко от загруженного — отрезок начинается заново', () => {
        const wanted = { from: '2026-12-01', to: '2026-12-31' };

        expect(missingRanges(loaded, wanted)).toEqual({ fetch: [wanted], loaded: wanted });
    });
});

describe('mergeClosed', () => {
    const fact = (id, start) => ({ productionOrderId: id, sewingStartAt: start });

    it('факт со стыка двух запросов не дублируется', () => {
        const list = [fact(1, '2026-09-01T00:00:00+05:00')];

        expect(mergeClosed(list, [fact(1, '2026-09-01T00:00:00+05:00'), fact(2, '2026-09-03T00:00:00+05:00')]))
            .toEqual([fact(1, '2026-09-01T00:00:00+05:00'), fact(2, '2026-09-03T00:00:00+05:00')]);
    });

    it('повтор внутри одного ответа тоже отбрасывается', () => {
        expect(mergeClosed([], [fact(1, 'a'), fact(1, 'a')])).toEqual([fact(1, 'a')]);
    });

    it('два отрезка одного заказа — оба остаются', () => {
        expect(mergeClosed([fact(1, 'a')], [fact(1, 'b')])).toHaveLength(2);
    });
});

describe('closedLabel', () => {
    it('закрыл человек', () => {
        expect(closedLabel({ closedAt: '2026-09-29T15:00:00+05:00', closedByName: 'Иванов' }))
            .toBe('Исполнен 29 сен 15:00 · закрыл Иванов');
    });

    it('закрыто отметкой 1С', () => {
        expect(closedLabel({ closedAt: '2026-09-29T15:00:00+05:00', closedByName: null }))
            .toBe('Исполнен 29 сен 15:00 · по отметке в 1С');
    });
});
