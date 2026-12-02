import { ref } from 'vue';

// Переживает переход на другой экран и не зависит от одноразового flash.
export const orderReloadResult = ref(null);

export async function requestOrderReload(token) {
    const response = await fetch('/orders/reload', {
        method: 'POST',
        headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token }
    });
    if (!response.ok) throw new Error('Не удалось получить результат обновления. Повторите загрузку заказов.');
    return response.json();
}
