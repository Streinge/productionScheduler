import { afterEach, expect, it, vi } from 'vitest';
import { requestOrderCard } from './orderCard';

afterEach(() => vi.unstubAllGlobals());
const response = (status, payload = {}) => ({ status, ok: status === 200, json: async () => payload });

it('перед каждым чтением получает свежий CSRF и обновляет устаревший meta', async () => {
    const meta = { content: 'old' };
    vi.stubGlobal('document', { querySelector: () => meta });
    const fetch = vi.fn()
        .mockResolvedValueOnce(response(200, { token: 'fresh' }))
        .mockResolvedValueOnce(response(200, { orders: [], readAt: 'now' }))
        .mockResolvedValueOnce(response(200, { token: 'new-session' }))
        .mockResolvedValueOnce(response(200, { orders: [] }));
    vi.stubGlobal('fetch', fetch);
    const signal = new AbortController().signal;
    expect(await requestOrderCard('И1215', '2026', signal)).toEqual({ orders: [], readAt: 'now' });
    expect(meta.content).toBe('fresh');
    expect(fetch.mock.calls[1][1].headers['X-CSRF-TOKEN']).toBe('fresh');
    expect(fetch.mock.calls[0][1].signal).toBe(signal);
    expect(fetch.mock.calls[1][1].signal).toBe(signal);
    await requestOrderCard('И1215', 2026, signal);
    expect(fetch.mock.calls[3][1].headers['X-CSRF-TOKEN']).toBe('new-session');
});

it('при истекшей авторизации объясняет необходимость входа и не запрашивает 1С', async () => {
    const fetch = vi.fn().mockResolvedValue(response(401));
    vi.stubGlobal('fetch', fetch);
    await expect(requestOrderCard('И1215', 2026)).rejects.toThrow('Войдите в приложение заново');
    expect(fetch).toHaveBeenCalledTimes(1);
});

it('не отправляет карточку без токена', async () => {
    const fetch = vi.fn().mockResolvedValue(response(200));
    vi.stubGlobal('fetch', fetch);
    await expect(requestOrderCard('И1215', 2026)).rejects.toThrow('Не удалось получить токен');
    expect(fetch).toHaveBeenCalledTimes(1);
});

it('при смене сессии во время запроса показывает понятную ошибку вместо CSRF mismatch', async () => {
    vi.stubGlobal('document', { querySelector: () => null });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(response(200, { token: 'fresh' })).mockResolvedValueOnce(response(419)));
    await expect(requestOrderCard('И1215', 2026)).rejects.toThrow('Повторите запрос карточки');
});
