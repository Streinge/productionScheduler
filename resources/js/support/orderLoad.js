export async function requestOrderLoad() {
    const session = await fetch('/session/csrf-token', {
        headers: { Accept: 'application/json' }, cache: 'no-store'
    });
    if (session.status === 401) throw new Error('Сессия завершена. Войдите в приложение заново.');
    if (!session.ok) throw new Error('Не удалось проверить сессию. Повторите загрузку.');
    const { token } = await session.json();
    if (typeof token !== 'string' || !token) throw new Error('Не удалось получить токен сессии. Войдите в приложение заново.');
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) meta.content = token;

    const response = await fetch('/orders/load', {
        method: 'POST',
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token }
    });
    if (response.status === 401) throw new Error('Сессия завершена. Войдите в приложение заново.');
    if (response.status === 419) throw new Error('Сессия изменилась. Повторите загрузку заказов.');
    if (!response.ok) throw new Error('Не удалось загрузить заказы. Повторите загрузку.');
    const payload = await response.json();
    if (typeof payload.url !== 'string' || !payload.url) throw new Error('Не получен результат загрузки. Повторите загрузку.');
    return payload.url;
}
