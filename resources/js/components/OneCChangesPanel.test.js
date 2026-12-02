import { describe, expect, it } from 'vitest';
import { createSSRApp, h } from 'vue';
import { renderToString } from '@vue/server-renderer';
import OneCChangesPanel from './OneCChangesPanel.vue';

const orders = [
    { id: 1, key: 'TEST-1/2026', counterparty: 'Тест', changedAt: '09.11.2026', lines: ['количество 10 → 20'] },
    { id: 2, key: 'TEST-2/2026', counterparty: 'Тест', changedAt: '09.11.2026', lines: ['подразделение: Цех А → Цех Б'] }
];
const render = (props = {}) => renderToString(createSSRApp({ render: () => h(OneCChangesPanel, { orders, ...props }) }));

describe('список расхождений с 1С', () => {
    it('сразу показывает изменения и отдельную доступную кнопку каждого заказа', async () => {
        const html = await render({ planning: true });
        expect(html).toContain('количество 10 → 20');
        expect(html).toContain('подразделение: Цех А → Цех Б');
        expect(html.match(/<button/g)).toHaveLength(3);
        expect(html).toContain('role="dialog"');
        expect(html).toContain('Перейти к плану');
        expect(html.match(/ disabled(?:="")?(?=[\s>])/g)).toBeNull();
    });
    it('при чужой блокировке показывает имя и отключает все обновления', async () => {
        const html = await render({ busyByOther: true, plannerName: 'Планировщик Тест' });
        expect(html).toContain('он заблокирован пользователем Планировщик Тест');
        expect(html.match(/ disabled(?:="")?(?=[\s>])/g)).toHaveLength(2);
        expect(html).not.toContain('Войти в режим планирования</button>');
    });
    it('обновлённый заказ ждёт сохранения, следующий остаётся доступен', async () => {
        const html = await render({ planning: true, refreshes: [{ productionOrderId: 1, orderIds: [1], signature: 'a' }] });
        expect(html).toContain('Обновлён — сохраните план');
        expect(html.match(/ disabled(?:="")?(?=[\s>])/g)).toHaveLength(1);
        expect(html).not.toContain('Обновить ещё раз');
        expect(html).toContain('disabled:bg-neutral-200');
        expect(html).toContain('План можно сохранить с оставшимися расхождениями');
    });
    it('на время чтения 1С отключает повторные обновления', async () => {
        const html = await render({ planning: true, refreshingId: 1 });
        expect(html).toContain('Обновляем…');
        expect(html.match(/ disabled(?:="")?(?=[\s>])/g)).toHaveLength(3);
    });
});
