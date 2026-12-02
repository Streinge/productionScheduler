import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { createIdleLogout, IDLE_TIMEOUT_MS } from './idleLogout';

describe('выход по бездействию в окне приложения', () => {
    let window, document, storage, onLogout, tracker;
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-11-08T10:00:00Z'));
        window = new EventTarget();
        document = Object.assign(new EventTarget(), { visibilityState: 'visible', hasFocus: () => true });
        const saved = new Map();
        storage = { getItem: (key) => saved.get(key), setItem: (key, value) => saved.set(key, value), removeItem: (key) => saved.delete(key) };
        onLogout = vi.fn();
        tracker = createIdleLogout({ window, document, storage, onLogout });
        tracker.sync(1);
    });
    afterEach(() => { tracker.dispose(); vi.useRealTimers(); });

    it('выходит ровно через десять минут, несмотря на обновления страниц и опрос', () => {
        vi.advanceTimersByTime(IDLE_TIMEOUT_MS - 1);
        tracker.sync(1);
        expect(onLogout).not.toHaveBeenCalled();
        vi.advanceTimersByTime(1);
        expect(onLogout).toHaveBeenCalledTimes(1);
    });
    it('продлевает срок при действиях в активном окне', () => {
        vi.advanceTimersByTime(9 * 60 * 1000);
        window.dispatchEvent(new Event('keydown'));
        vi.advanceTimersByTime(9 * 60 * 1000);
        expect(onLogout).not.toHaveBeenCalled();
        vi.advanceTimersByTime(60 * 1000);
        expect(onLogout).toHaveBeenCalledTimes(1);
    });
    it('проверяет время после сна до обработки первого клика', () => {
        vi.setSystemTime(Date.now() + IDLE_TIMEOUT_MS);
        const click = new Event('pointerdown', { cancelable: true });
        window.dispatchEvent(click);
        expect(onLogout).toHaveBeenCalledTimes(1);
        expect(click.defaultPrevented).toBe(true);
    });
    it('выходит при возвращении в уснувшую вкладку', () => {
        vi.setSystemTime(Date.now() + 5 * 60 * 60 * 1000);
        document.dispatchEvent(new Event('visibilitychange'));
        window.dispatchEvent(new Event('focus'));
        expect(onLogout).toHaveBeenCalledTimes(1);
    });
    it('не сбрасывает срок при перезагрузке', () => {
        vi.advanceTimersByTime(9 * 60 * 1000);
        tracker.dispose();
        tracker = createIdleLogout({ window, document, storage, onLogout });
        tracker.sync(1);
        vi.advanceTimersByTime(60 * 1000);
        expect(onLogout).toHaveBeenCalledTimes(1);
    });
    it('начинает новый срок после повторного входа', () => {
        vi.advanceTimersByTime(IDLE_TIMEOUT_MS);
        tracker.sync(null);
        tracker.sync(1);
        vi.advanceTimersByTime(60 * 1000);
        expect(onLogout).toHaveBeenCalledTimes(1);
    });
    it('игнорирует действия в неактивном окне', () => {
        document.hasFocus = () => false;
        vi.advanceTimersByTime(9 * 60 * 1000);
        window.dispatchEvent(new Event('pointermove'));
        vi.advanceTimersByTime(60 * 1000);
        expect(onLogout).toHaveBeenCalledTimes(1);
    });
});
