import { describe, expect, it } from 'vitest';
import { hasComposite, lastInQueue } from './queueTail';

const order = (start, readyAt = '2026-10-10T00:00:00+05:00') => ({ sewingStartAt: start, readyAt });

describe('lastInQueue', () => {
    it('позже всех начинает пошив — последний, как бы ни шёл список', () => {
        const first = order('2026-10-01T00:00:00+05:00');
        const last = order('2026-10-05T12:00:00+05:00');
        const middle = order('2026-10-03T00:00:00+05:00');

        expect(lastInQueue([first, last, middle])).toBe(last);
    });

    it('пустой участок — никого', () => {
        expect(lastInQueue([])).toBeNull();
    });
});

describe('hasComposite', () => {
    const first = order('2026-10-01T00:00:00+05:00');
    const last = order('2026-10-05T00:00:00+05:00');

    it('только у последнего', () => {
        expect(hasComposite(last, [first, last])).toBe(true);
        expect(hasComposite(first, [first, last])).toBe(false);
    });

    it('у последнего без хвоста (вышивка, логотипы) — нет', () => {
        const embroidery = order('2026-10-05T00:00:00+05:00', null);

        expect(hasComposite(embroidery, [first, embroidery])).toBe(false);
    });
});
