import { afterEach, expect, it, vi } from 'vitest';
import { requestOrderReload } from './orderReload';

afterEach(() => vi.unstubAllGlobals());

it('получает зелёный результат прямо из ответа при каждом повторном обновлении', async () => {
    const payload = { result: { title: 'Заказы успешно перезагружены', tone: 'success' }, url: '/orders/review' };
    const fetch = vi.fn().mockResolvedValue({ ok: true, json: async () => payload });
    vi.stubGlobal('fetch', fetch);
    expect(await requestOrderReload('token')).toEqual(payload);
    expect(await requestOrderReload('token')).toEqual(payload);
    expect(fetch).toHaveBeenCalledWith('/orders/reload', {
        method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': 'token' }
    });
});

it('не сообщает об успехе, если результат не получен', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ ok: false }));
    await expect(requestOrderReload('token')).rejects.toThrow('Не удалось получить результат');
});
