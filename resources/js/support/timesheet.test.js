import { describe, expect, it } from 'vitest';
import { changedCells, dayTotal, draftOf, isAmount, matchesFilter, wrongCells } from './timesheet';

const seamstresses = [
    { id: 1, name: 'Иванова', days: { '2026-10-01': '2000.00', '2026-10-03': '0.00' } },
    { id: 2, name: 'Петрова', days: { '2026-10-01': '1500.50' } }
];

describe('draftOf', () => {
    it('показывает суммы без лишних нулей', () => {
        expect(draftOf(seamstresses)).toEqual({
            1: { '2026-10-01': '2000', '2026-10-03': '0' },
            2: { '2026-10-01': '1500.5' }
        });
    });
});

describe('isAmount', () => {
    it('ноль и запятая годятся', () => {
        expect(isAmount('0')).toBe(true);
        expect(isAmount('1500,5')).toBe(true);
    });

    it('пусто, минус и текст — нет', () => {
        expect(isAmount('')).toBe(false);
        expect(isAmount('-1')).toBe(false);
        expect(isAmount('много')).toBe(false);
    });
});

describe('changedCells', () => {
    it('отдаёт только изменённые ячейки', () => {
        const draft = draftOf(seamstresses);
        draft[1]['2026-10-01'] = '0';
        draft[2]['2026-10-01'] = '1500,50';

        expect(changedCells(seamstresses, draft)).toEqual([
            { seamstressId: 1, date: '2026-10-01', amount: 0 }
        ]);
    });

    it('ошибочные не отправляет', () => {
        const draft = draftOf(seamstresses);
        draft[1]['2026-10-01'] = 'x';

        expect(changedCells(seamstresses, draft)).toEqual([]);
        expect(wrongCells(draft)).toEqual(['1:2026-10-01']);
    });
});

describe('dayTotal', () => {
    it('складывает день по всем швеям', () => {
        expect(dayTotal(draftOf(seamstresses), '2026-10-01')).toBe(3500.5);
        expect(dayTotal(draftOf(seamstresses), '2026-10-02')).toBe(0);
    });
});

describe('matchesFilter', () => {
    const anna = { name: 'Семёнова Анна', position: 'Швея', sectionId: null };

    it('ищет по фамилии и должности, ё как е', () => {
        expect(matchesFilter(anna, 'семенова', false)).toBe(true);
        expect(matchesFilter(anna, 'ШВЕЯ', false)).toBe(true);
        expect(matchesFilter(anna, 'водитель', false)).toBe(false);
    });

    it('«только распределённые» прячет нераспределённых', () => {
        expect(matchesFilter(anna, '', true)).toBe(false);
        expect(matchesFilter({ ...anna, sectionId: 3 }, '', true)).toBe(true);
    });
});
