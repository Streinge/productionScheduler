import { ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';

/**
 * Ошибки и успехи, пришедшие с сервера после формы, — в окно сообщения
 * (решение пользователя 2026-10-05), а не плашкой на странице.
 *
 * Следим за объектами `errors` и `flash` целиком: Inertia присылает новые на
 * каждом ответе, поэтому одинаковая ошибка дважды подряд всё равно покажется,
 * а частичная перезагрузка их не трогает и окно не повторяет.
 *
 * @param {Record<string, string>} titles  заголовок окна по ключу ошибки;
 *     ключ со звёздочкой на конце — по началу (`costs*` ловит `costs.common.КУР319`)
 * @param {string} fallback  заголовок для ключей, которых нет в `titles`
 */
export function useServerMessages(titles = {}, fallback = 'Не сохранено') {
    const page = usePage();
    const error = ref(null);
    const success = ref(null);

    watch(() => page.props.errors, (errors) => {
        const keys = Object.keys(errors ?? {});

        if (keys.length === 0) {
            return;
        }

        const key = keys.find((name) => titleOf(titles, name) !== null) ?? keys[0];
        const others = keys.filter((name) => name !== key).map((name) => errors[name]);

        error.value = {
            key,
            title: titleOf(titles, key) ?? fallback,
            text: errors[key],
            items: others
        };
    }, { immediate: true });

    watch(() => page.props.flash, (flash) => {
        if (flash?.status) {
            success.value = flash.status;
        }
    }, { immediate: true });

    return { error, success };
}

function titleOf(titles, key) {
    if (key in titles) {
        return titles[key];
    }

    const prefix = Object.keys(titles).find((name) => name.endsWith('*') && key.startsWith(name.slice(0, -1)));

    return prefix === undefined ? null : titles[prefix];
}
