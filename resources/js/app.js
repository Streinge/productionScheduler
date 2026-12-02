import { createInertiaApp, router } from '@inertiajs/vue3';
import { createApp, h } from 'vue';
import { createIdleLogout, submitIdleLogout } from './support/idleLogout';

// Макет задаётся каждым экраном через defineOptions({ layout }), а не общей
// настройкой: общая подставляется и там, где экран просит обойтись без макета
// (`layout: null` для неё то же самое, что «не задан»), и шапка вылезала на
// экране входа.
createInertiaApp({
    setup({ el, App, props, plugin }) {
        const idle = createIdleLogout({ window, document, storage: window.sessionStorage, onLogout: submitIdleLogout });
        const sync = (page) => idle.sync(page.props.auth?.user?.id ?? null);
        sync(props.initialPage);
        router.on('navigate', (event) => sync(event.detail.page));
        createApp({ render: () => h(App, props) }).use(plugin).mount(el);
    },
    resolve: (name) => {
        const pages = import.meta.glob('./pages/**/*.vue', { eager: true });
        return pages[`./pages/${name}.vue`];
    }
});
