import { afterEach, expect, it, vi } from 'vitest';
import { requestOrderLoad } from './orderLoad';

afterEach(() => vi.unstubAllGlobals());
const response = (status, payload = {}) => ({ status, ok: status === 200, json: async () => payload });

it('после повторного входа получает новый токен и открывает разбор по ответу сервера', async () => {
    const meta = { content: 'before-login' };
    vi.stubGlobal('document', { querySelector: () => meta });
    const fetch = vi.fn().mockResolvedValueOnce(response(200, { token: 'after-login' }))
        .mockResolvedValueOnce(response(200, { url: '/orders/review' }));
    vi.stubGlobal('fetch', fetch);
    expect(await requestOrderLoad()).toBe('/orders/review');
    expect(meta.content).toBe('after-login');
    expect(fetch.mock.calls[1][1].headers['X-CSRF-TOKEN']).toBe('after-login');
});

it('не возвращает диаграмму вместо ошибки CSRF', async () => {
    vi.stubGlobal('document', { querySelector: () => null });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(response(200, { token: 'fresh' }))
        .mockResolvedValueOnce(response(419)));
    await expect(requestOrderLoad()).rejects.toThrow('Повторите загрузку заказов');
});

it('не пропускает загрузку при потере сессии', async () => {
    const fetch = vi.fn().mockResolvedValue(response(401));
    vi.stubGlobal('fetch', fetch);
    await expect(requestOrderLoad()).rejects.toThrow('Войдите в приложение заново');
    expect(fetch).toHaveBeenCalledTimes(1);
});

it('не подменяет отсутствующий результат переходом на диаграмму', async () => {
    vi.stubGlobal('document', { querySelector: () => null });
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(response(200, { token: 'fresh' }))
        .mockResolvedValueOnce(response(200)));
    await expect(requestOrderLoad()).rejects.toThrow('Не получен результат загрузки');
});
