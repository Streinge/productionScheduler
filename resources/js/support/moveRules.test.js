import { describe, expect, it } from 'vitest';
import { CLOSED_SECTION, EMBROIDERY_ONLY, EMBROIDERY_TO_SEWING, LOGO_ONLY, moveRefusal, SEWING_TO_EMBROIDERY } from './moveRules';

const sections = { embroidery: 10, logo: 11 };
const sewing = 3;
const distribution = 1;

describe('moveRefusal', () => {
    it('не принимает заказ на закрытый нулём участок, включая старые планы без типа', () => {
        const closed = { ...sections, closed: [sewing] };
        expect(moveRefusal({ orderType: 'workwear' }, sewing, closed)).toBe(CLOSED_SECTION);
        expect(moveRefusal({}, sewing, closed)).toBe(CLOSED_SECTION);
        expect(moveRefusal({ orderType: 'workwear' }, distribution, closed)).toBeNull();
    });
    it('пошив — между пошивными можно, на вышивку и логотипы нельзя', () => {
        const order = { orderType: 'workwear' };

        expect(moveRefusal(order, sewing, sections)).toBeNull();
        expect(moveRefusal(order, distribution, sections)).toBeNull();
        expect(moveRefusal(order, 10, sections)).toBe(SEWING_TO_EMBROIDERY);
        expect(moveRefusal(order, 11, sections)).toBe(SEWING_TO_EMBROIDERY);
    });

    it('тип не определён — как пошив', () => {
        expect(moveRefusal({ orderType: null }, 11, sections)).toBe(SEWING_TO_EMBROIDERY);
        expect(moveRefusal({ orderType: null }, sewing, sections)).toBeNull();
    });

    it('план сохранён до появления типа — экран не отказывает, решает сервер', () => {
        expect(moveRefusal({}, 10, sections)).toBeNull();
        expect(moveRefusal({}, sewing, sections)).toBeNull();
    });

    it('вышивка — только в своей очереди', () => {
        const order = { orderType: 'embroidery' };

        expect(moveRefusal(order, 10, sections)).toBeNull();
        expect(moveRefusal(order, 11, sections)).toBe(EMBROIDERY_ONLY);
        expect(moveRefusal(order, sewing, sections)).toBe(EMBROIDERY_TO_SEWING);
        expect(moveRefusal(order, distribution, sections)).toBe(EMBROIDERY_TO_SEWING);
    });

    it('логотип — только в своей очереди', () => {
        const order = { orderType: 'logo' };

        expect(moveRefusal(order, 11, sections)).toBeNull();
        expect(moveRefusal(order, 10, sections)).toBe(LOGO_ONLY);
        expect(moveRefusal(order, sewing, sections)).toBe(EMBROIDERY_TO_SEWING);
    });
});
