/**
 * Куда можно бросить заказ — то же правило, что у сервера (`MoveRules`):
 * вышивку — только в очередь вышивки, логотипы — только в очередь логотипов;
 * пошивочный заказ (и из «Распределения») на вышивку и логотипы — нельзя.
 * Экран отказывает сразу, не дожидаясь ответа сервера.
 */

export const SEWING_TO_EMBROIDERY = 'Пошивочный заказ нельзя перенести на вышивку или логотипы';
export const EMBROIDERY_TO_SEWING = 'Заказ вышивки или логотипа нельзя перенести на пошивочный участок';
export const EMBROIDERY_ONLY = 'Заказ вышивки можно двигать только в очереди вышивки';
export const LOGO_ONLY = 'Заказ логотипа можно двигать только в очереди логотипов';
export const CLOSED_SECTION = 'Участок закрыт: производительность пошива равна нулю. Выберите другой участок';

/**
 * Почему заказ нельзя бросить на участок; `null` — можно.
 *
 * @param {{orderType?: string|null}} order
 * @param {number} sectionId
 * @param {{embroidery: number|null, logo: number|null}} sections
 */
export function moveRefusal(order, sectionId, sections) {
    if ((sections.closed ?? []).includes(sectionId)) return CLOSED_SECTION;
    // План сохранён до появления типа заказа: решает сервер.
    if (! ('orderType' in order)) {
        return null;
    }

    if (order.orderType === 'embroidery') {
        if (sectionId === sections.embroidery) {
            return null;
        }

        return sectionId === sections.logo ? EMBROIDERY_ONLY : EMBROIDERY_TO_SEWING;
    }

    if (order.orderType === 'logo') {
        if (sectionId === sections.logo) {
            return null;
        }

        return sectionId === sections.embroidery ? LOGO_ONLY : EMBROIDERY_TO_SEWING;
    }

    return sectionId === sections.embroidery || sectionId === sections.logo ? SEWING_TO_EMBROIDERY : null;
}
