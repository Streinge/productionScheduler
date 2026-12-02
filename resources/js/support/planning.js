import { computed, ref } from 'vue';

/**
 * Режим планирования.
 *
 * Состояние живёт на сервере: режим занят одним человеком на всё приложение,
 * и остальные видят, кто планирует и с какого времени. Здесь — только то, что
 * обязано жить в браузере: подтверждение «я жив», счётчик бездействия и
 * накопленные правки, которые до кнопки «Сохранить» никуда не уходят.
 */

/** Кто планирует: {userId, userName, startedAt, isMine} либо null. */
const session = ref(null);

/** Через сколько минут молчания сервер отпустит режим сам. */
const timeoutMinutes = ref(10);

const changedOrders = ref(0);
const failure = ref(null);
let parkedDraft = null;

export function parkPlanDraft(sessionId, planId, changes) {
    parkedDraft = { sessionId, planId, changes };
}

export function takePlanDraft(planning, planId) {
    const draft = parkedDraft;
    parkedDraft = null;
    if (draft === null) return {};
    if (! planning?.isMine || planning.id !== draft.sessionId) {
        return { error: 'Черновик не восстановлен: сессия планирования завершилась или сменилась.' };
    }
    if (draft.planId !== planId) {
        return { error: 'Черновик не восстановлен: версия действующего плана изменилась.' };
    }
    return { changes: draft.changes };
}

let heartbeatTimer = null;
let idleTimer = null;
let pollTimer = null;

/** Как часто все экраны спрашивают, кто планирует: решение 2026-09-24. */
const POLL_MS = 10000;

/** Признак жизни отправляем втрое чаще таймаута: одна потеря не фатальна. */
function heartbeatMs() {
    return Math.max(20000, (timeoutMinutes.value * 60000) / 3);
}

export const planningSession = computed(() => session.value);

/** Планирую я: показываются кнопки «Табель», «Сохранить», «Выйти». */
export const isPlanning = computed(() => session.value?.isMine === true);

/** Планирует кто-то другой: режим занят, войти нельзя. */
export const isBusyByOther = computed(() => session.value !== null && ! session.value.isMine);

/** Плашка о неактуальности данных нужна всем, пока режим занят кем угодно. */
export const bannerShown = computed(() => session.value !== null);

export const planningFailure = computed(() => failure.value);

/**
 * В своём режиме есть несохранённые правки — переносы, закрытия, обновления
 * из 1С. Возможные заказы сюда не входят: планом они не являются (решение
 * пользователя 2026-10-03).
 */
export const hasUnsavedChanges = computed(() => isPlanning.value && changedOrders.value > 0);

export const startedLabel = computed(() => session.value?.startedAt ?? '');

export const changedLabel = computed(() => {
    const count = changedOrders.value;

    if (count === 0) {
        return 'правок нет';
    }

    const one = count % 10 === 1 && count % 100 !== 11;

    return `изменен${one ? '' : 'о'} ${count} ${one ? 'заказ' : 'заказа'}`;
});

/**
 * Состояние с сервера: приходит общим свойством на каждом экране.
 *
 * Если планирую я — заводим таймеры: страницу могли просто перезагрузить,
 * а режим при этом остался за мной.
 */
export function syncPlanning(state) {
    session.value = state ?? null;

    if (isPlanning.value) {
        startTimers();

        return;
    }

    stopTimers();
}

async function send(url, body = {}) {
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? ''
        },
        body: JSON.stringify(body)
    });

    const payload = await response.json().catch(() => ({}));

    return { ok: response.ok, payload };
}

export async function startPlanning() {
    const { ok, payload } = await send('/planning/start');

    // Занято другим — сервер называет, кем именно; состояние оттуда же.
    session.value = payload.planning ?? null;

    if (! ok) {
        failure.value = payload.message ?? 'Не удалось войти в режим планирования';

        return false;
    }

    timeoutMinutes.value = payload.timeoutMinutes ?? timeoutMinutes.value;
    changedOrders.value = 0;
    failure.value = null;

    startTimers();

    return true;
}

/**
 * Выход из режима.
 *
 * Причина различает два случая: вышли, сохранив план, или бросили правки.
 * Третью — бездействие — ставит сервер сам, когда сессия протухает.
 */
export async function stopPlanning(reason = 'cancelled') {
    stopTimers();

    const { payload } = await send('/planning/stop', { reason });

    session.value = payload.planning ?? null;
    changedOrders.value = 0;

    return true;
}

/**
 * Опрос «кто планирует» — вместо толчка с сервера.
 *
 * Надпись о чужом планировании видят все, кроме самого планирующего, и видят
 * без перезагрузки страницы. Скрытая вкладка не спрашивает: смотреть на
 * надпись там некому, а при возврате опрос догонит сам.
 */
export function startPolling() {
    if (pollTimer !== null) {
        return;
    }

    pollTimer = setInterval(poll, POLL_MS);
}

export function stopPolling() {
    clearInterval(pollTimer);

    pollTimer = null;
}

async function poll() {
    if (document.hidden) {
        return;
    }

    const response = await fetch('/planning/state', {
        headers: { Accept: 'application/json' }
    }).catch(() => null);

    if (! response?.ok) {
        return;
    }

    const payload = await response.json().catch(() => null);

    if (payload !== null) {
        syncPlanning(payload.planning);
    }
}

export function dismissFailure() {
    failure.value = null;
}

/** Сколько заказов сейчас сдвинуто относительно сохранённого плана. */
export function setChanges(count) {
    changedOrders.value = count;
}

/**
 * Сохранение плана живёт на экране диаграммы — там лежат накопленные
 * переносы, — а кнопка в шапке. Экран оставляет здесь свой обработчик.
 */
const saveHandler = ref(null);

// Сохранение пишет в 1С прямо сейчас (решение пользователя 2026-09-27) —
// подключение к 1С и запись занимают до десятков секунд. Пока идёт, второе
// нажатие «Сохранить» ничего не должно запускать.
const saving = ref(false);

export const isSaving = computed(() => saving.value);

/**
 * Сколько возможных заказов на экране. План с ними не сохраняется (решение
 * пользователя 2026-09-24): возможный заказ живёт только в варианте, а в
 * действующем плане его не бывает.
 */
const possibleOrders = ref(0);
const unresolvedOrders = ref(0);
const refreshingOrder = ref(false);

export function setRefreshingOrder(value) {
    refreshingOrder.value = value;
}

export function setUnresolvedOrders(count) {
    unresolvedOrders.value = count;
}

export function setPossibleOrders(count) {
    possibleOrders.value = count;
}

export const saveBlockedReason = computed(
    () => (possibleOrders.value > 0 ? 'Сохранение с возможным заказом невозможно' : '')
);

export const canSave = computed(
    () => saveHandler.value !== null && (changedOrders.value > 0 || unresolvedOrders.value > 0) && possibleOrders.value === 0 && ! saving.value && ! refreshingOrder.value
);

export function onSave(handler) {
    saveHandler.value = handler;
}

export async function savePlan() {
    if (saveHandler.value === null || saving.value) {
        return false;
    }

    saving.value = true;

    try {
        const saved = await saveHandler.value();

        if (saved) {
            changedOrders.value = 0;
        }

        return saved;
    } finally {
        saving.value = false;
    }
}

function startTimers() {
    if (heartbeatTimer !== null) {
        return;
    }

    heartbeatTimer = setInterval(beat, heartbeatMs());

    ['mousemove', 'keydown', 'click', 'wheel'].forEach(
        (event) => window.addEventListener(event, noteActivity, { passive: true })
    );

    noteActivity();
}

function stopTimers() {
    clearInterval(heartbeatTimer);
    clearTimeout(idleTimer);

    heartbeatTimer = null;
    idleTimer = null;

    ['mousemove', 'keydown', 'click', 'wheel'].forEach(
        (event) => window.removeEventListener(event, noteActivity)
    );
}

async function beat() {
    const { ok, payload } = await send('/planning/heartbeat');

    if (ok) {
        return;
    }

    // Режим потерян: сессия протухла, пока за экраном никого не было, и его
    // мог занять другой. Планировать дальше вслепую нельзя.
    stopTimers();

    session.value = payload.planning ?? null;
    failure.value = payload.message ?? 'Режим планирования потерян';
}

/**
 * Бездействие: десять минут без движения мыши — выходим из режима, сохранив
 * то, что есть (постановка от 2026-08-31). Закрытая вкладка сюда не попадает
 * вовсе — там сессию отпустит сервер по таймауту.
 */
function noteActivity() {
    clearTimeout(idleTimer);

    idleTimer = setTimeout(leaveByIdle, timeoutMinutes.value * 60000);
}

async function leaveByIdle() {
    if (! isPlanning.value) {
        return;
    }

    const saved = changedOrders.value > 0 ? await savePlan() : true;

    await stopPlanning(saved ? 'saved' : 'cancelled');

    failure.value = saved && changedOrders.value === 0
        ? 'Режим планирования закрыт по бездействию, план сохранён'
        : 'Режим планирования закрыт по бездействию';
}
