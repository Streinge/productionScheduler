/** Place a measured card beside the visible part of an order, inside the viewport. */
export function orderTooltipPosition(anchor, card, viewport) {
    const margin = 8;
    const gap = 12;
    const maxX = Math.max(margin, viewport.width - card.width - margin);
    const maxY = Math.max(margin, viewport.height - card.height - margin);
    const left = Math.max(margin, Math.min(anchor.left, viewport.width - margin));
    const right = Math.max(left, Math.min(anchor.right, viewport.width - margin));
    const top = Math.max(margin, Math.min(anchor.top, viewport.height - margin));
    const bottom = Math.max(top, Math.min(anchor.bottom, viewport.height - margin));
    let x = left;
    let y = bottom + gap;

    if (right + gap + card.width <= viewport.width - margin) {
        x = right + gap;
        y = top;
    } else if (left - gap - card.width >= margin) {
        x = left - gap - card.width;
        y = top;
    } else if (y + card.height > viewport.height - margin) {
        y = top - gap - card.height;
    }

    return { x: Math.max(margin, Math.min(x, maxX)), y: Math.max(margin, Math.min(y, maxY)) };
}
