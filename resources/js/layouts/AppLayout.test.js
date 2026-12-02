import { describe, expect, it, vi } from 'vitest';
import { createSSRApp, h } from 'vue';
import { renderToString } from '@vue/server-renderer';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
    ...await importOriginal(),
    usePage: () => ({ component: 'BasePlan', url: '/basePlan', props: { auth: { user: { isPlanner: true } } } })
}));
vi.mock('../support/planning', async (importOriginal) => {
    const { ref } = await import('vue');
    return {
        ...await importOriginal(),
        isPlanning: ref(true),
        hasUnsavedChanges: ref(false),
        syncPlanning: vi.fn()
    };
});

import AppLayout from './AppLayout.vue';
import { hasUnsavedChanges } from '../support/planning';

describe('выход из планирования', () => {
    it('после сохранения зелёный, после новых правок снова предупреждает', async () => {
        const render = () => renderToString(createSSRApp({ render: () => h(AppLayout) }));
        hasUnsavedChanges.value = false;
        const saved = await render();
        expect(saved).toContain('text-emerald-700');
        expect(saved).not.toContain('Выйти без сохранения');

        hasUnsavedChanges.value = true;
        const changed = await render();
        expect(changed).toContain('Выйти без сохранения');
        expect(changed).toContain('text-red-600');
        hasUnsavedChanges.value = false;
    });
});
