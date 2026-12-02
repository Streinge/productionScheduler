import { describe, expect, it } from 'vitest';
import { withInitials } from './personName';

describe('withInitials', () => {
    it('фамилия и инициалы', () => {
        expect(withInitials('Иванова Анна Петровна')).toBe('Иванова А. П.');
        expect(withInitials('Петров  Иван')).toBe('Петров И.');
    });

    it('одно слово — как есть', () => {
        expect(withInitials('Сидорова')).toBe('Сидорова');
    });
});
