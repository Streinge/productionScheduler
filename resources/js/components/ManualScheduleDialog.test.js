import { describe, expect, it } from 'vitest';
import { createSSRApp, h } from 'vue';
import { renderToString } from '@vue/server-renderer';
import ManualScheduleDialog from './ManualScheduleDialog.vue';

const render = (manual = null) => renderToString(createSSRApp({ render: () => h(ManualScheduleDialog, {
    order: { orderNumber: 'TEST', counterparty: 'Тест', sewingStartAt: '2026-11-17T09:15:00+05:00', sewingEndAt: '2026-11-17T11:45:00+05:00', manualSchedule: manual },
    now: '2026-11-17T12:00:00+05:00', submit: async () => null,
}) }));

describe('окно ручных дат', () => {
    it('предлагает две границы пошива и отдельную дату готовности', async () => {
        const html = await render();
        expect(html.match(/type="datetime-local"/g)).toHaveLength(3);
        expect(html).toContain('2026-11-17T09:15');
        expect(html).toContain('2026-11-17T11:45');
        expect(html).toContain('пересечения запрещены');
        expect(html).toContain('Сохранить');
        expect(html).toContain('Очистите поле, чтобы вернуть расчётную готовность');
        expect(html).not.toContain('Вернуть расчётные даты');
    });
    it('показывает введённые границы и возврат к расчёту', async () => {
        const html = await render({ startAt: '2026-11-18T10:00:00+05:00', endAt: '2026-11-18T15:00:00+05:00' });
        expect(html).toContain('2026-11-18T10:00');
        expect(html).toContain('Вернуть расчётные даты');
    });
});
