import { describe, expect, it } from 'vitest';
import { orderTooltipPosition } from './orderTooltip';

const viewport = { width: 1200, height: 800 };
const card = { width: 320, height: 260 };

describe('карточка найденного заказа', () => {
    it('открывается справа рядом с заказом', () => {
        expect(orderTooltipPosition({ left: 200, right: 400, top: 200, bottom: 242 }, card, viewport))
            .toEqual({ x: 412, y: 200 });
    });

    it('открывается слева у правого края и остаётся выше нижнего края', () => {
        expect(orderTooltipPosition({ left: 900, right: 1180, top: 700, bottom: 742 }, card, viewport))
            .toEqual({ x: 568, y: 532 });
    });

    it('для длинного столбика выбирает место снизу либо сверху', () => {
        expect(orderTooltipPosition({ left: 200, right: 1190, top: 100, bottom: 142 }, card, viewport))
            .toEqual({ x: 200, y: 154 });
        expect(orderTooltipPosition({ left: 200, right: 1190, top: 700, bottom: 742 }, card, viewport))
            .toEqual({ x: 200, y: 428 });
    });

    it.each([
        { left: -400, right: 1400, top: -200, bottom: 42 },
        { left: -400, right: 1400, top: 780, bottom: 1000 },
        { left: 1180, right: 1400, top: 780, bottom: 1000 },
    ])('сохраняет всю карточку в окне при частично скрытом заказе: %j', (anchor) => {
        const { x, y } = orderTooltipPosition(anchor, card, viewport);
        expect(x).toBeGreaterThanOrEqual(8);
        expect(y).toBeGreaterThanOrEqual(8);
        expect(x + card.width).toBeLessThanOrEqual(viewport.width - 8);
        expect(y + card.height).toBeLessThanOrEqual(viewport.height - 8);
    });

    it('помещается в узкое окно с учётом ограниченного размера карточки', () => {
        expect(orderTooltipPosition({ left: 20, right: 300, top: 180, bottom: 222 },
            { width: 304, height: 260 }, { width: 320, height: 280 }))
            .toEqual({ x: 8, y: 8 });
    });
});
