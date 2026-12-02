export async function requestOrderCard(number, year, signal) {
    const session = await fetch('/session/csrf-token', {
        headers: { Accept: 'application/json' }, cache: 'no-store', signal
    });
    if (session.status === 401) throw new Error('Сессия завершена. Войдите в приложение заново.');
    if (!session.ok) throw new Error('Не удалось обновить сессию. Повторите запрос карточки.');
    const { token } = await session.json();
    if (typeof token !== 'string' || !token) throw new Error('Не удалось получить токен сессии. Войдите в приложение заново.');
    const meta = document.querySelector('meta[name="csrf-token"]');
    if (meta) meta.content = token;

    const response = await fetch('/orders/card', {
        method: 'POST', cache: 'no-store', signal,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
        body: JSON.stringify({ number, year: Number(year) })
    });
    if (response.status === 401) throw new Error('Сессия завершена. Войдите в приложение заново.');
    if (response.status === 419) throw new Error('Сессия изменилась во время запроса. Повторите запрос карточки.');
    const payload = await response.json();
    if (!response.ok) throw new Error(Object.values(payload.errors ?? {}).flat().join('\n')
        || payload.message || 'Не удалось прочитать заказ из 1С.');
    return payload;
}
