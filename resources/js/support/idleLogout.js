export const IDLE_TIMEOUT_MS = 10 * 60 * 1000;

// Только события этой вкладки. Запросы и переходы Inertia таймер не продлевают.
export function createIdleLogout({ window, document, storage, onLogout }) {
    let userId = null;
    let lastActivity = 0;
    let timer = null;
    let leaving = false;
    const key = 'production-plan:activity';
    const read = () => {
        try {
            const saved = JSON.parse(storage.getItem(key));
            return saved?.userId === userId && Number.isFinite(saved.lastActivity) ? saved.lastActivity : 0;
        } catch { return 0; }
    };
    const write = () => { try { storage.setItem(key, JSON.stringify({ userId, lastActivity })); } catch { /* storage disabled */ } };

    function check() {
        if (userId === null || leaving) return;
        clearTimeout(timer);
        const remaining = lastActivity + IDLE_TIMEOUT_MS - Date.now();
        if (remaining <= 0) {
            leaving = true;
            onLogout();
        } else {
            timer = setTimeout(check, remaining);
        }
    }

    function activity(event) {
        // Сначала проверяем срок: первый клик после сна не оживляет старую сессию.
        check();
        if (leaving) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        if (userId === null || document.visibilityState !== 'visible' || !document.hasFocus()) return;
        lastActivity = Date.now();
        write();
        check();
    }

    const events = ['pointerdown', 'pointermove', 'keydown', 'input', 'wheel', 'touchstart'];
    events.forEach((name) => window.addEventListener(name, activity, true));
    window.addEventListener('focus', check);
    window.addEventListener('pageshow', check);
    document.addEventListener('visibilitychange', check);

    return {
        sync(nextUserId) {
            if (nextUserId === null) {
                try { storage.removeItem(key); } catch { /* storage disabled */ }
            }
            if (nextUserId === userId) { check(); return; }
            clearTimeout(timer);
            userId = nextUserId;
            leaving = false;
            if (userId !== null) {
                lastActivity = read() || Date.now();
                write();
                check();
            }
        },
        dispose() {
            clearTimeout(timer);
            events.forEach((name) => window.removeEventListener(name, activity, true));
            window.removeEventListener('focus', check);
            window.removeEventListener('pageshow', check);
            document.removeEventListener('visibilitychange', check);
        }
    };
}

export async function submitIdleLogout() {
    let csrf;
    try {
        const response = await fetch('/session/csrf-token', {
            headers: { Accept: 'application/json' }, cache: 'no-store'
        });
        if (response.status === 401) {
            window.location.replace('/login?inactive=1');
            return;
        }
        if (!response.ok) throw new Error('Logout unavailable');
        csrf = (await response.json()).token;
    } catch {
        // При временной потере сети не возвращаем доступ к устаревшей странице.
        setTimeout(submitIdleLogout, 5000);
        return;
    }
    // Полная отправка завершает сессию на сервере и удаляет remember-cookie.
    const form = document.createElement('form');
    form.method = 'POST';
    form.action = '/logout?idle=1';
    const token = document.createElement('input');
    token.type = 'hidden';
    token.name = '_token';
    token.value = csrf;
    form.append(token);
    document.body.append(form);
    form.submit();
}
