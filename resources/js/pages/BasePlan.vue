<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import OneCChangesPanel from '../components/OneCChangesPanel.vue';
import {
    addDays,
    parseDay,
    parseMoment,
    shiftsBetween,
    shortDate,
    shortDateOf,
    shortMoment,
    toIso
} from '../support/timeline';
import {
    DEFAULT_SCALE,
    SCALES,
    momentAt,
    movedBy,
    openingWindow,
    pannedBy,
    placeInWindow,
    pointInWindow,
    ratioOf,
    rescaled
} from '../support/scaleWindow';
import { usePage, router } from '@inertiajs/vue3';
import { bannerShown, isBusyByOther, isPlanning, isSaving, planningSession, onSave, parkPlanDraft, takePlanDraft, setChanges, setPossibleOrders, setUnresolvedOrders, setRefreshingOrder, startPlanning } from '../support/planning';
import { withInitials } from '../support/personName';
import { movedPossible, newKey, rowKey, toPayload, withoutPossible, withPossible } from '../support/possibleOrders';
import { canClose, withClosing } from '../support/closings';
import { isRefreshed, toRefreshPayload, withRefresh } from '../support/refreshes';
import { closedLabel, mergeClosed, missingRanges, wantedRange } from '../support/closedOrders';
import { moveRefusal } from '../support/moveRules';
import { hasComposite } from '../support/queueTail';
import CloseOrderDialog from '../components/CloseOrderDialog.vue';
import ManualScheduleDialog from '../components/ManualScheduleDialog.vue';
import { withManualSchedule } from '../support/manualSchedules';
import MessageDialog from '../components/MessageDialog.vue';
import { useServerMessages } from '../support/serverMessages';
import AppLayout from '../layouts/AppLayout.vue';
import PossibleOrderForm from '../components/PossibleOrderForm.vue';
import { findPlanOrders } from '../support/orderSearch';
import { orderTooltipPosition } from '../support/orderTooltip';

defineOptions({ layout: AppLayout });

/** Самый узкий столбик, который ещё виден: короткие заказы иначе исчезают. */
const MIN_BAR_WIDTH = 6;

/** Сколько держится подсветка заказа после переноса или его отмены. */
const HIGHLIGHT_MS = 2200;

/** Полоса у края ленты, в которой перенос заказа прокручивает ленту, px. */
const AUTOSCROLL_EDGE = 48;

/** Скорость у самой кромки: доля ширины окна за кадр (~60 кадров в секунду). */
const AUTOSCROLL_STEP = 0.015;

/** Размеры всплывающих окон — по ним они разворачиваются у края экрана. */
const TOOLTIP_WIDTH = 320;
const TOOLTIP_HEIGHT = 190;
const MENU_WIDTH = 230;

const FROZEN_MOVE = 'Заказ уже запущен в работу — переносить его нельзя';
const BEFORE_FROZEN = 'Перед заказами, запущенными в работу, ставить нельзя';
const MENU_HEIGHT = 200;
const WORKSHOP_HEADER_REFUSAL = 'Выберите участок этого цеха. На заголовок цеха нельзя распределить заказ.';

/**
 * Пункты меню заказа.
 *
 * Пока неактивны: закрытие заказа и перенос между участками — действия над
 * планом, серверных ручек под них ещё нет.
 */
const MENU_ACTIONS = ['Переместить в цех…', 'Открыть карточку'];

/**
 * Цвет столбика — по менеджеру заказа, по кругу.
 *
 * У каждого столбика своя рамка: без неё соседние заказы одного менеджера
 * сливаются в одну полосу, и границу между ними не видно.
 */
const PALETTE = [
    'bg-emerald-100 text-emerald-950 border-emerald-400',
    'bg-orange-100 text-orange-950 border-orange-400',
    'bg-violet-100 text-violet-950 border-violet-400',
    'bg-amber-100 text-amber-950 border-amber-400',
    'bg-sky-100 text-sky-950 border-sky-400'
];

const PALETTE_DOTS = ['bg-emerald-300', 'bg-orange-300', 'bg-violet-300', 'bg-amber-300', 'bg-sky-300'];

const props = defineProps({
    productivityMode: { type: String, default: 'average' },
    workshops: {
        type: Array,
        required: true
    },
    timeline: {
        type: Object,
        required: true
    },
    orders: {
        type: Array,
        required: true
    },
    unallocated: {
        type: Array,
        required: true
    },
    distributionSectionId: {
        type: Number,
        required: true
    },
    typedSections: {
        type: Object,
        default: () => ({ embroidery: null, logo: null })
    },
    // Действующий план на момент загрузки экрана: с ним уходит каждый перенос.
    currentPlanId: {
        type: Number,
        default: null
    },
    // Заказы плана, изменённые в 1С и ждущие НПР, с их «выш»/«лог».
    changedOrderIds: {
        type: Array,
        default: () => []
    },
    changedOrders: { type: Array, default: () => [] },
    frozenOrderIds: {
        type: Array,
        default: () => []
    },
    // Заполнен, когда экран открыт по ссылке на вариант плана.
    variant: {
        type: Object,
        default: null
    }
});

// Перетаскивание правит раскладку до сохранения, поэтому списки заказов живут
// в своих переменных: props меняются только при перезагрузке страницы.
const rows = ref([...props.orders]);
const queue = ref([...props.unallocated]);
const orderQuery = ref('');
const searchOpen = ref(false);
const searchResults = computed(() => findPlanOrders([...rows.value, ...queue.value], orderQuery.value));

async function showSearchResult(order) {
    const selection = ++searchSelection;
    searchOpen.value = false;
    tooltip.value = null;
    menu.value = null;
    const key = rowKey(order);
    if (rows.value.some((row) => rowKey(row) === key)) {
        collapsed.value = { ...collapsed.value, [order.workshopSectionId]: false };
    }
    showWhereItWent(key);
    await nextTick();
    if (selection !== searchSelection) return;
    const element = orderElement(key);
    element?.scrollIntoView({ block: 'center', inline: 'nearest', behavior: 'instant' });
    tooltip.value = { order, pinned: true, x: 8, y: 8 };
    await nextTick();
    if (selection === searchSelection) positionPinnedTooltip();
}
const moves = ref([]);
// «Заказ исполнен» от НПР: копятся рядом с переносами и уходят на сервер с
// каждым пересчётом; в план — по «Сохранить план» (решение 2026-09-29).
const closings = ref([]);
const closing = ref(null);
const manualEditing = ref(null);
const manualSchedules = ref([]);
// «Обновить заказ из 1С»: как закрытия — уходят с каждым пересчётом, в базу —
// только вместе с «Сохранить план» (решения пользователя 2026-09-30).
const refreshes = ref([]);
const changedOrders = ref([...props.changedOrders]);
const showingChanges = ref(changedOrders.value.length > 0);
const refreshingId = ref(null);
const unresolvedCount = computed(() => changedOrders.value.filter((order) => ! isRefreshed(refreshes.value, order.id)).length);
watch(unresolvedCount, (count) => setUnresolvedOrders(props.variant ? 0 : count), { immediate: true });
watch(() => props.changedOrders, (orders) => {
    changedOrders.value = [...orders];
    showingChanges.value = orders.length > 0;
});
onBeforeUnmount(() => { setUnresolvedOrders(0); setRefreshingOrder(false); });
const changedIds = ref([...props.changedOrderIds]);
const frozenIds = ref([...props.frozenOrderIds]);
// Возможные заказы автора (пункт I задания): живут только здесь и уходят на
// сервер с каждым пересчётом, как переносы.
const possible = ref([]);
const formOpen = ref(false);
const basePlanId = ref(props.currentPlanId);

watch(() => possible.value.length, (count) => setPossibleOrders(count), { immediate: true });

watch(() => props.currentPlanId, (value) => {
    basePlanId.value = value;
});
// Стопка прежних состояний для Ctrl+Z; сохранение плана её обнуляет.
const history = ref([]);
const shifts = ref([]);
const calculationMode = ref(props.productivityMode);
const failure = ref(null);
const page = usePage();
let diagramMounted = true;
let draftSessionId = page.props.planning?.isMine ? page.props.planning.id : null;
const restoringDraft = ref(false);
const draftNeedsPreview = ref(false);
let removeNavigationGuard;
let reloadingStalePlan = false;

// Отказы 1С при сохранении: по строке на заказ — «номер/год: причина». Пока
// они на экране, переносы не сброшены: НПР договаривается с менеджером и жмёт
// «Сохранить» снова (решение пользователя 2026-09-27).
const oneCRefusals = ref(null);
// Ошибки форм Inertia (утверждение варианта, режим планирования) — в окно
// сообщения (решение пользователя 2026-10-05).
const { error: serverError, success: serverSuccess } = useServerMessages({
    variant: 'Вариант не утверждён',
    planning: 'Действие не выполнено'
}, 'Действие не выполнено');
const saved = ref(null);
const dragged = ref(null);
const dropTarget = ref(null);
// Заказ, за которым сейчас следит глаз: столбик мигает, карточка прилетает
// обратно. Держится пару секунд после переноса или его отмены.
const highlighted = ref(null);
let highlightTimer = null;

watch(() => props.orders, (value) => {
    rows.value = [...value];
    queue.value = [...props.unallocated];
    moves.value = [];
    closings.value = [];
    manualSchedules.value = [];
    refreshes.value = [];
    changedIds.value = [...props.changedOrderIds];
    frozenIds.value = [...props.frozenOrderIds];
    possible.value = [];
    history.value = [];
    shifts.value = [];
    closedPending.value = [];
    setChanges(0);
    draftNeedsPreview.value = false;
    onSave(props.variant ? null : save);
    resetClosed();
});

/** Выбросить всё несохранённое и вернуть диаграмму к плану с сервера. */
function discardLocal() {
    clearDrag();
    rows.value = [...props.orders];
    queue.value = [...props.unallocated];
    moves.value = [];
    closings.value = [];
    manualSchedules.value = [];
    manualEditing.value = null;
    refreshes.value = [];
    changedIds.value = [...props.changedOrderIds];
    frozenIds.value = [...props.frozenOrderIds];
    closedPending.value = [];
    closing.value = null;
    possible.value = [];
    formOpen.value = false;
    history.value = [];
    shifts.value = [];
    failure.value = null;
    oneCRefusals.value = null;
    variantLink.value = null;
    setChanges(0);
    draftNeedsPreview.value = false;
    onSave(props.variant ? null : save);
}

/**
 * Чужое планирование (решение пользователя 2026-09-24): несохранённые переносы
 * сбрасываются — план всё равно поменяется, и беречь их незачем, — а когда
 * планирование кончилось, диаграмма перечитывается с новым планом.
 */
watch(isBusyByOther, (busy, wasBusy) => {
    if (busy) {
        discardLocal();

        return;
    }

    if (wasBusy) {
        router.reload();
    }
});

/**
 * Свой вход в режим планирования (решение пользователя 2026-09-27): всё, что
 * НПР натаскал до входа, сбрасывается. Иначе переносы остаются на экране, а
 * режим о них не знает — ни штриховки, ни счётчика правок, и «Сохранить» их не
 * отправит. Планирование начинается с действующего плана, перечитанного с
 * сервера: пока экран был открыт, его мог сменить другой.
 */
watch(() => isPlanning.value ? planningSession.value.id : null, (sessionId, previousId) => {
    draftSessionId = sessionId;
    if (previousId != null && previousId !== sessionId) {
        const hadDraft = moves.value.length || closings.value.length || refreshes.value.length
            || manualSchedules.value.length || possible.value.length;
        discardLocal();
        if (hadDraft) failure.value = 'Сессия планирования завершилась. Открыт действующий план.';
    }
    if (sessionId != null && previousId == null) {
        discardLocal();
        router.reload();
    }
});

// Окно шкалы — плавающее: месяц 31 день, неделя 7, день одна смена, и ленту
// можно тащить мышью (решение пользователя 2026-09-27).
const windowOptions = { today: props.timeline.today, shift: props.timeline.shift };
const view = ref(openingWindow(DEFAULT_SCALE, props.timeline.now, windowOptions));
const scale = computed(() => view.value.scale);

// «Сегодня» гаснет, только пока окно стоит ровно там, куда кнопка его вернёт.
const atToday = computed(
    () => Math.abs(view.value.start - openingWindow(scale.value, props.timeline.now, windowOptions).start) < 1e-6
);
// Линия «сейчас» стоит по часам сервера: в режиме дня полночь в окно смены не
// попадает вовсе, и линии не было бы видно ни разу.
const todayLine = computed(() => pointInWindow(view.value, props.timeline.now));

// Закрытые заказы (решения пользователя 2026-09-30): сохранённые факты
// подгружаются под открытые даты, закрытые на экране приходят с пересчётом.
// Экран варианта их не показывает — там только открытые заказы.
const closedLoaded = ref([]);
const closedPending = ref([]);
const closedRows = computed(() => [...closedLoaded.value, ...closedPending.value]);
let closedSpan = null;
let closedGeneration = 0;
let closedTimer = null;

async function loadClosed() {
    if (props.variant) {
        return;
    }

    const plan = missingRanges(closedSpan, wantedRange(view.value));
    const generation = closedGeneration;

    closedSpan = plan.loaded;

    for (const range of plan.fetch) {
        const response = await fetch(`/plan/closed?from=${range.from}&to=${range.to}`, {
            headers: { Accept: 'application/json' }
        }).catch(() => null);

        if (generation !== closedGeneration) {
            return;
        }

        if (! response?.ok) {
            // Отрезок не догружен: при следующем движении ленты спросим снова.
            closedSpan = null;

            return;
        }

        closedLoaded.value = mergeClosed(closedLoaded.value, (await response.json()).closed);
    }
}

/** План сменился: факты могли добавиться, загруженное перечитывается. */
function resetClosed() {
    closedGeneration++;
    closedSpan = null;
    closedLoaded.value = [];
    loadClosed();
}

// Пока ленту тащат, окно меняется на каждом движении мыши: спрашиваем, когда
// оно остановилось.
watch(view, () => {
    clearTimeout(closedTimer);
    closedTimer = setTimeout(loadClosed, 200);
});

/** Колонка или группа шапки стоит в окне так же, как столбик: долей ширины. */
function slotStyle(item) {
    return { left: item.left + '%', width: item.width + '%' };
}

// Перетаскивание ленты. Окно считается от того, каким оно было в момент
// нажатия, а не прибавляется по кусочку на каждое движение мыши — иначе
// округления накапливаются и лента «уплывает» от курсора.
const timelineArea = ref(null);
const pan = ref(null);

function startPan(event) {
    // Левая кнопка и только по пустому месту: столбик берут для переноса заказа.
    if (event.button !== 0 || event.target.closest('[draggable="true"]')) {
        return;
    }

    pan.value = { x: event.clientX, width: timelineArea.value.clientWidth, view: view.value };
    event.currentTarget.setPointerCapture(event.pointerId);
}

function movePan(event) {
    if (! pan.value) {
        return;
    }

    view.value = pannedBy(pan.value.view, (event.clientX - pan.value.x) / pan.value.width);
}

function endPan() {
    pan.value = null;
}

const managers = computed(
    () => [...new Set(
        [...rows.value, ...queue.value].map((order) => order.managerName).filter(Boolean)
    )].sort()
);

/** Заказы по участкам; нераспределённые сюда не попадают — у них нет дат. */
const placed = computed(() => {
    const bySection = {};

    rows.value.forEach((order) => {
        if (! order.sewingStartAt || ! order.sewingEndAt) {
            return;
        }

        (bySection[order.workshopSectionId] ??= []).push(order);
    });

    return bySection;
});

const busyUntil = computed(() => {
    const dates = {};

    Object.entries(placed.value).forEach(([sectionId, orders]) => {
        const last = orders.map((order) => order.readyAt ?? order.sewingEndAt).sort().at(-1);

        dates[sectionId] = shortDate(parseMoment(last));
    });

    return dates;
});

function ordersOf(section) {
    return placed.value[section.id] ?? [];
}

/**
 * Столбики участка, попавшие в окно.
 *
 * Заказ, целиком лежащий за границами окна, не рисуется вовсе: место в окне у
 * него отсутствует, а не равно нулю.
 */
function barsOf(section) {
    return ordersOf(section)
        .map((order) => ({ order, place: placeInWindow(view.value, order.sewingStartAt, order.sewingEndAt) }))
        .filter((bar) => bar.place !== null);
}

/**
 * Закрытые заказы участка, попавшие в окно: столбик до момента закрытия, без
 * хвоста. В очередь они не входят, поэтому живут отдельно от `placed` — иначе
 * сбивали бы место вставки при броске.
 */
function closedBarsOf(section) {
    return closedRows.value
        .filter((order) => order.workshopSectionId === section.id)
        .map((order) => ({ order, place: placeInWindow(view.value, order.sewingStartAt, order.sewingEndAt) }))
        .filter((bar) => bar.place !== null);
}

// Закрытый заказ — серый с «✓» (решение пользователя 2026-09-30), темнее
// серого «без менеджера».
const CLOSED = 'bg-neutral-200 text-neutral-500 border-neutral-300';

/**
 * Хвост заказа: пунктир от конца пошива до ромба готовности. У последнего
 * заказа участка хвост — часть составного столбика, см. `compositeTailsOf`.
 */
function tailsOf(section) {
    return ordersOf(section)
        .filter((order) => order.readyAt && ! hasComposite(order, ordersOf(section)))
        .map((order) => ({
            order,
            place: placeInWindow(view.value, order.sewingEndAt, order.readyAt),
            diamond: pointInWindow(view.value, order.readyAt)
        }))
        .filter((tail) => tail.place !== null || tail.diamond !== null);
}

/** Хвост последнего заказа участка: продолжение столбика до готовности. */
function compositeTailsOf(section) {
    return ordersOf(section)
        .filter((order) => hasComposite(order, ordersOf(section)))
        .map((order) => ({ order, place: placeInWindow(view.value, order.sewingEndAt, order.readyAt) }))
        .filter((tail) => tail.place !== null);
}

function isComposite(order, section) {
    return hasComposite(order, ordersOf(section));
}

function barStyle(place) {
    return {
        left: place.left + '%',
        width: place.width + '%',
        minWidth: MIN_BAR_WIDTH + 'px'
    };
}

function tailStyle(place) {
    return { left: place.left + '%', width: place.width + '%' };
}

function diamondStyle(percent) {
    return { left: `calc(${percent}% - 4px)` };
}

// Заказ без менеджера — серый, вне палитры менеджеров (решение пользователя
// 2026-09-27): раньше он получал первый цвет и сливался с первым менеджером.
const NO_MANAGER = 'bg-neutral-100 text-neutral-800 border-neutral-400';

const hasOrdersWithoutManager = computed(
    () => [...rows.value, ...queue.value].some((order) => ! order.managerName)
);

function colorOf(order) {
    const index = managers.value.indexOf(order.managerName);

    return index < 0 ? NO_MANAGER : PALETTE[index % PALETTE.length];
}

/**
 * Подпись столбика — тип изделия, а не номер заказа: номер ни о чём не говорит.
 */
function title(order) {
    const name = order.item?.name ?? '';

    if (name.toLowerCase().startsWith('нанесение')) {
        return 'Логотип';
    }

    return name.split(' ')[0] || order.orderNumber;
}

/** Готовность позже желаемого срока: хвост не успевает к сроку заказчика. */
function isLate(order) {
    return Boolean(order.desiredReadyAt && order.readyAt)
        && order.readyAt.slice(0, 10) > order.desiredReadyAt;
}

/** Сколько смен займёт нераспределённый заказ на средней мощности участков. */
function durationOf(order) {
    if (! order.sewingStartAt || ! order.sewingEndAt) {
        return null;
    }

    return shiftsBetween(order.sewingStartAt, order.sewingEndAt);
}

function durationLabel(order) {
    const value = durationOf(order);

    return value === null ? '' : `≈ ${value.toFixed(1).replace('.', ',')} смены`;
}

/**
 * Успеваем ли к желаемому сроку, если запустить заказ сегодня.
 *
 * Считаем грубо — сегодня плюс длительность: в очередь он ещё не поставлен, и
 * настоящей даты запуска у него нет.
 */
function isTight(order) {
    const value = durationOf(order);

    if (! order.desiredReadyAt || value === null) {
        return false;
    }

    return order.desiredReadyAt < toIso(addDays(parseDay(props.timeline.today), Math.ceil(value)));
}

function itemLabel(order) {
    return [order.item?.name, order.item?.characteristic]
        .filter(Boolean)
        .join(' · ');
}

function cellClass(column) {
    if (column.past) {
        return 'bg-neutral-100/70';
    }

    return column.weekend ? 'bg-neutral-50' : '';
}

const tooltip = ref(null);
const tooltipElement = ref(null);
let searchSelection = 0;
const menu = ref(null);

function orderElement(key) {
    return [...document.querySelectorAll('[data-order-key]')]
        .find((node) => node.dataset.orderKey === key);
}

function positionPinnedTooltip() {
    if (! tooltip.value?.pinned || ! tooltipElement.value) return;
    const element = orderElement(rowKey(tooltip.value.order));
    const anchor = element?.getBoundingClientRect() ?? {
        left: window.innerWidth / 2, right: window.innerWidth / 2,
        top: window.innerHeight / 2, bottom: window.innerHeight / 2
    };
    Object.assign(tooltip.value, orderTooltipPosition(anchor, tooltipElement.value.getBoundingClientRect(), {
        width: window.innerWidth, height: window.innerHeight
    }));
}

function dismissSearchTooltip() {
    ++searchSelection;
    if (tooltip.value?.pinned) tooltip.value = null;
}

/**
 * Двигать заказы может кто угодно, не только начальник производства.
 *
 * Менеджеру это песочница: пока он не сохранил свой вариант, правки живут
 * только у него в браузере и на действующий план не влияют (пункт 5 задания).
 */
function isFrozen(order) {
    return ! usePage().props.auth.user?.isDirector
        && order.productionOrderId !== null
        && order.productionOrderId !== undefined
        && frozenIds.value.includes(order.productionOrderId);
}

function frozenCount(sectionId) {
    return neighbours(sectionId).filter(isFrozen).length;
}

// Окно в момент, когда заказ взяли. После броска экран возвращается сюда, а не
// едет за заказом (решение пользователя 2026-10-03): автопрокрутка у края во
// время переноса — только чтобы дотянуться до места.
let dragStartView = null;

function restoreDragView() {
    if (dragStartView !== null) {
        view.value = dragStartView;
    }

    dragStartView = null;
}

function startDrag(order, event) {
    if (isBusyByOther.value) {
        event.preventDefault();

        return;
    }

    if (isFrozen(order)) {
        event.preventDefault();
        failure.value = FROZEN_MOVE;

        return;
    }

    tooltip.value = null;
    dragged.value = order;
    dragStartView = view.value;
    dragPointer = { x: event.clientX, y: event.clientY };
    autoScrollArmed = false;
    event.dataTransfer.effectAllowed = 'move';
    // Firefox не начинает перенос, пока в dataTransfer ничего не положили.
    event.dataTransfer.setData('text/plain', rowKey(order));

    // Карточку из «Не распределены» браузер тащил бы снимком всей карточки.
    // Даём ему вместо снимка столбик (решение пользователя 2026-09-27): его
    // двигает сам браузер, поэтому он не отстаёт от мыши. У столбиков
    // диаграммы снимок и так столбик.
    if (! placed.value[order.workshopSectionId]?.some((row) => rowKey(row) === rowKey(order))) {
        setBarDragImage(order, event.dataTransfer);
    }

    document.addEventListener('dragover', trackPointer);
    autoScrollFrame = requestAnimationFrame(autoScroll);
}

/**
 * Картинка для переноса — столбик: высотой со столбик диаграммы, длиной с заказ
 * в масштабе окна, но не шире трети ленты, в цвете менеджера.
 *
 * Браузер снимает картинку в момент `dragstart`, поэтому элемент живёт только
 * этот миг: он стоит за краем экрана и сразу после снимка удаляется.
 */
function setBarDragImage(order, dataTransfer) {
    const area = timelineArea.value;

    if (! area) {
        return;
    }

    const share = order.sewingStartAt && order.sewingEndAt
        ? ratioOf(view.value, order.sewingEndAt) - ratioOf(view.value, order.sewingStartAt)
        : 1 / view.value.length;
    const width = Math.max(MIN_BAR_WIDTH, Math.min(area.clientWidth / 3, share * area.clientWidth));

    const bar = document.createElement('div');
    bar.className = `fixed flex h-[42px] items-center overflow-hidden rounded-md border px-2 text-[13px] ${colorOf(order)}`;
    bar.style.top = '-1000px';
    bar.style.left = '-1000px';
    bar.style.width = `${width}px`;
    bar.innerHTML = '<span class="truncate font-semibold"></span>';
    bar.firstChild.textContent = title(order);

    document.body.appendChild(bar);
    dataTransfer.setDragImage(bar, 8, 21);
    setTimeout(() => bar.remove(), 0);
}

function clearDrag() {
    dragged.value = null;
    dropTarget.value = null;
    dragPointer = null;
    document.removeEventListener('dragover', trackPointer);
    cancelAnimationFrame(autoScrollFrame);
}

// Курсор во время переноса. Браузер сообщает его только событием `dragover`,
// а автопрокрутке он нужен и тогда, когда мышь стоит у края неподвижно.
// Не реактивный: экрану он не нужен, и перерисовывать его на каждое движение
// мыши незачем.
let dragPointer = null;
let autoScrollFrame = 0;
let autoScrollArmed = false;

function trackPointer(event) {
    dragPointer = { x: event.clientX, y: event.clientY };
}

/**
 * Автопрокрутка ленты при переносе: курсор в полосе у края — окно едет, и тем
 * быстрее, чем ближе к кромке.
 *
 * Включается, только когда курсор хоть раз побывал внутри ленты вдали от
 * краёв: карточку из колонки «Не распределены» несут через правую полосу, и
 * без этого лента уезжала бы в будущее при каждом переносе из колонки.
 */
function autoScroll() {
    const area = timelineArea.value;

    if (dragged.value && dragPointer && area) {
        const rect = area.getBoundingClientRect();
        const { x, y } = dragPointer;
        const inside = x >= rect.left && x <= rect.right && y >= rect.top && y <= rect.bottom;
        const fromLeft = x - rect.left;
        const fromRight = rect.right - x;

        if (inside && fromLeft > AUTOSCROLL_EDGE && fromRight > AUTOSCROLL_EDGE) {
            autoScrollArmed = true;
        }

        let speed = 0;

        if (inside && autoScrollArmed) {
            if (fromLeft < AUTOSCROLL_EDGE) {
                speed = -(1 - fromLeft / AUTOSCROLL_EDGE);
            } else if (fromRight < AUTOSCROLL_EDGE) {
                speed = 1 - fromRight / AUTOSCROLL_EDGE;
            }
        }

        if (speed !== 0) {
            view.value = movedBy(view.value, speed * AUTOSCROLL_STEP * view.value.length);

            // Мышь стоит, а лента под ней едет — место вставки меняется.
            if (dropTarget.value?.position !== null && dropTarget.value?.position !== undefined) {
                setDropTarget({
                    ...dropTarget.value,
                    position: dropPosition(dropTarget.value.sectionId, x)
                });
            }
        }
    }

    autoScrollFrame = requestAnimationFrame(autoScroll);
}

/** Взятый заказ бледнеет на своём старом месте. */
function isDragged(order) {
    return dragged.value !== null && rowKey(dragged.value) === rowKey(order);
}

/**
 * Конец перетаскивания.
 *
 * Если заказ дошёл до строки участка, его снял `drop`, и здесь уже пусто. А
 * оставшийся заказ означает бросок мимо цели — например, на серую полосу с
 * названием цеха: заказ остаётся там, где был, и это надо показать, иначе
 * непонятно, что с ним стало.
 */
function endDrag() {
    const order = dragged.value;

    clearDrag();

    if (order) {
        restoreDragView();
        showWhereItWent(rowKey(order), false);
    }
}

function overWorkshop(event) {
    if (! dragged.value) return;
    event.dataTransfer.dropEffect = 'move';
    setDropTarget(null);
    // Событие заголовка не всплывает: остановить автопрокрутку прежней цели.
    dragPointer = null;
}

function dropOnWorkshop() {
    if (! dragged.value) return;
    // Только отмена жеста: порядок очередей и список переносов не меняются.
    endDrag();
    failure.value = WORKSHOP_HEADER_REFUSAL;
}

/**
 * Уход курсора со строки.
 *
 * Событие всплывает и со столбиков внутри строки, а укладка плотная — курсор
 * почти всегда над каким-нибудь заказом. Без этой проверки метка вставки
 * гасла бы именно там, где она нужнее всего: между двумя соседними заказами.
 */
function leaveRow(event) {
    if (! event.currentTarget.contains(event.relatedTarget)) {
        setDropTarget(null);
    }
}

const collapsed = ref({});

function isCollapsed(sectionId) {
    return collapsed.value[sectionId] === true;
}

function toggleSection(sectionId) {
    collapsed.value = { ...collapsed.value, [sectionId]: ! isCollapsed(sectionId) };
}

function allowDropOnCollapsed(event) {
    if (dragged.value) {
        event.preventDefault();
    }
}

function dropOnCollapsed() {
    if (! dragged.value) {
        return;
    }

    clearDrag();
    restoreDragView();
    failure.value = 'Разверните участок, чтобы перенести в него заказ';
}

function allowDrop(sectionId, event) {
    if (! dragged.value) {
        return;
    }

    event.preventDefault();

    // Сюда этот заказ нельзя (правило типа заказа): места вставки не
    // рисуем, а бросок откажет сразу, без запроса к серверу.
    if (moveRefusal(dragged.value, sectionId, props.typedSections) !== null) {
        setDropTarget(null);

        return;
    }

    event.dataTransfer.dropEffect = 'move';

    const position = event.currentTarget.dataset.row === undefined ? null : dropPosition(sectionId, event.clientX);

    if (position !== null && position < frozenCount(sectionId)) {
        setDropTarget(null);

        return;
    }

    setDropTarget({ sectionId, position });
}

/**
 * Место вставки меняется только тогда, когда оно и правда другое.
 *
 * `dragover` приходит десятки раз в секунду, а каждая запись в `dropTarget`
 * перерисовывает всю диаграмму. Записывая одно и то же на каждое движение
 * мыши, экран не успевал перерисовываться: метка запаздывала на секунды, а
 * после броска доигрывалась накопленная автопрокрутка.
 */
function setDropTarget(target) {
    const current = dropTarget.value;

    if (current === target) {
        return;
    }

    if (current !== null && target !== null
        && current.sectionId === target.sectionId
        && current.position === target.position
    ) {
        return;
    }

    dropTarget.value = target;
}

/**
 * Заказы участка без перетаскиваемого, по порядку очереди.
 *
 * Сортировка обязательна: с сервера они приходят в порядке ключей документа
 * плана, и метка вставки считалась бы по чужому заказу.
 */
function neighbours(sectionId) {
    return (placed.value[sectionId] ?? [])
        .filter((order) => dragged.value === null || rowKey(order) !== rowKey(dragged.value))
        .slice()
        .sort((first, second) => first.sewingStartAt.localeCompare(second.sewingStartAt));
}

/**
 * Где рисовать метку вставки: у левого края заказа, перед которым встанем,
 * а в конце очереди — у правого края последнего.
 *
 * Соседа может не быть в окне — тогда метка прижимается к тому краю, за
 * которым он стоит: «вставляем левее того, что не видно» честнее пустоты.
 */
function indicatorLeft(sectionId) {
    const list = neighbours(sectionId);
    const position = dropTarget.value?.position ?? 0;

    if (list.length === 0) {
        return 0;
    }

    return position < list.length
        ? edgePercent(list[position].sewingStartAt)
        : edgePercent(list[list.length - 1].sewingEndAt);
}

/** Доля окна с прижатием к краю: для метки вставки, а не для столбика. */
function edgePercent(moment) {
    const inside = pointInWindow(view.value, moment);

    if (inside !== null) {
        return inside;
    }

    return ratioOf(view.value, moment) < 0 ? 0 : 100;
}

/**
 * Момент под курсором: доля ширины ленты от левого края окна. Строки участков
 * стоят ровно под лентой, поэтому меряем по ней — так место вставки можно
 * пересчитать и без события строки, когда лента едет под неподвижной мышью.
 */
function dropMoment(clientX) {
    const rect = timelineArea.value.getBoundingClientRect();

    return momentAt(view.value, (clientX - rect.left) / rect.width);
}

/**
 * Место в очереди: сколько заказов участка начинаются раньше точки, куда
 * бросили. Так «между вторым и третьим» получается само собой.
 *
 * Сравниваем моменты, а не пиксели: заказы очереди могут стоять за пределами
 * окна, и по экранным координатам они все слились бы в один край.
 */
function dropPosition(sectionId, clientX) {
    const moment = dropMoment(clientX);

    return neighbours(sectionId)
        .filter((order) => parseMoment(order.sewingStartAt) < moment)
        .length;
}

async function drop(sectionId, event) {
    const order = dragged.value;
    const position = event === undefined ? null : dropPosition(sectionId, event.clientX);

    clearDrag();

    if (! order) {
        return;
    }

    restoreDragView();

    const refusal = moveRefusal(order, sectionId, props.typedSections)
        ?? (position !== null && position < frozenCount(sectionId) ? BEFORE_FROZEN : null);

    if (refusal !== null) {
        failure.value = refusal;
        showWhereItWent(rowKey(order), false);

        return;
    }

    await move(order, sectionId, position);
}

/**
 * Пересчёт раскладки на сервере: расчёт живёт там, фронт его только рисует.
 *
 * Переносы копятся списком и отправляются целиком — сервер применяет их к
 * заказам в памяти, поэтому до кнопки «Сохранить» в базе ничего не меняется.
 */
async function applyMoves(
    list,
    possibleList = possible.value,
    closingList = closings.value,
    refreshList = refreshes.value,
    manualList = manualSchedules.value
) {
    const sessionId = planningSession.value?.id;
    const planId = basePlanId.value;
    const response = await fetch('/plan/preview', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? ''
        },
        body: JSON.stringify({
            basePlanId: basePlanId.value,
            moves: list,
            possibleOrders: toPayload(possibleList),
            closings: closingList,
            refreshes: toRefreshPayload(refreshList),
            manualSchedules: manualList
        })
    });

    const payload = await response.json().catch(() => ({}));
    if (! diagramMounted || sessionId !== planningSession.value?.id || planId !== basePlanId.value) {
        return false;
    }

    if (! response.ok) {
        if (payload.stale) {
            leaveStalePlan();

            return false;
        }

        failure.value = payload.message ?? 'Не удалось пересчитать план';

        return false;
    }

    rows.value = payload.orders;
    queue.value = payload.unallocated;
    frozenIds.value = payload.frozenOrderIds ?? frozenIds.value;
    shifts.value = payload.shifted;
    calculationMode.value = payload.productivityMode ?? props.productivityMode;
    closedPending.value = payload.closed ?? [];
    // Отпечатки 1С — те, что НПР видит сейчас: с ними уйдёт сохранение.
    refreshes.value = payload.refreshed ?? [];
    manualSchedules.value = payload.manualSchedules ?? manualList;
    failure.value = null;
    draftNeedsPreview.value = false;
    onSave(props.variant ? null : save);
    setChanges(list.length + closingList.length + refreshList.length + manualSchedules.value.length);

    return true;
}

/**
 * Показать, что стало с заказом после переноса или его отмены.
 *
 * Заказ либо встал в очередь участка — тогда столбик мигает, а если он за
 * краем окна, окно переезжает к нему (решение пользователя 2026-09-23), — либо
 * вернулся в «Распределение», и карточка прилетает обратно. Без этого заказ
 * просто пропадает из колонки, и куда — не видно.
 *
 * `follow = false` — перенос мышкой: окно остаётся там, где заказ взяли
 * (решение пользователя 2026-10-03), столбик только мигает.
 */
function showWhereItWent(key, follow = true) {
    const bar = rows.value.find((order) => rowKey(order) === key);

    if (bar) {
        if (follow && bar.sewingStartAt && placeInWindow(view.value, bar.sewingStartAt, bar.sewingEndAt) === null) {
            // Начало заказа встаёт на десятую часть окна от левого края.
            view.value = movedBy(view.value, (ratioOf(view.value, bar.sewingStartAt) - 0.1) * view.value.length);
        }

        highlight(key);

        return;
    }

    if (queue.value.some((order) => rowKey(order) === key)) {
        highlight(key);
    }
}

/**
 * Подсветка заказа на пару секунд: и столбика на диаграмме, и карточки.
 *
 * Подсветка сперва снимается, и только следующим тиком ставится снова: браузер
 * не проигрывает анимацию заново, пока класс на элементе не менялся, — а
 * бросить мимо дважды подряд можно запросто.
 */
function highlight(key) {
    clearTimeout(highlightTimer);

    highlighted.value = null;

    nextTick(() => {
        highlighted.value = key;

        highlightTimer = setTimeout(() => {
            highlighted.value = null;
        }, HIGHLIGHT_MS);
    });
}

async function move(order, sectionId, position = null) {
    const previousManual = [...manualSchedules.value];
    if (order.isPossible) {
        await movePossible(order, sectionId, position);

        return;
    }

    const previous = [...moves.value];

    const next = moves.value
        .filter((item) => item.productionOrderId !== order.productionOrderId)
        .concat({
            productionOrderId: order.productionOrderId,
            workshopSectionId: sectionId,
            position
        });

    const refreshed = refreshes.value;

    if (await applyMoves(next)) {
        moves.value = next;
        history.value.push({ moves: previous, closings: closings.value, refreshes: refreshed, manual: previousManual, key: rowKey(order) });
    }

    showWhereItWent(rowKey(order), false);
}

async function movePossible(order, sectionId, position) {
    const previousManual = [...manualSchedules.value];
    const previous = possible.value;
    const next = movedPossible(previous, order.possibleKey, sectionId, position);

    if (await applyMoves(moves.value, next)) {
        possible.value = next;
        history.value.push({
            moves: moves.value,
            closings: closings.value,
            refreshes: refreshes.value,
            possible: previous,
            manual: previousManual,
            key: rowKey(order)
        });
    }

    showWhereItWent(rowKey(order), false);
}

function openClosing(order) {
    closeMenu();
    closing.value = order;
}

/** «Заказ исполнен»: заказ пропадает с диаграммы, очередь его участка сдвигается. */
async function closeOrder(order, value) {
    const previousManual = [...manualSchedules.value];
    const next = withClosing(closings.value, order.productionOrderId, value);

    closing.value = null;

    const refreshed = refreshes.value;

    if (await applyMoves(moves.value, possible.value, next, refreshes.value, previousManual.filter((row) => row.productionOrderId !== order.productionOrderId))) {
        history.value.push({ moves: moves.value, closings: closings.value, refreshes: refreshed, manual: previousManual, key: rowKey(order) });
        closings.value = next;
    }
}

/**
 * «Обновить заказ из 1С»: раскладка пересчитывается с новыми данными заказа,
 * в базе он обновится только вместе с «Сохранить план».
 */
async function refreshOrder(order) {
    const previousManual = [...manualSchedules.value];
    if (! isPlanning.value || isSaving.value || refreshingId.value !== null) return;
    closeMenu();

    const refreshed = refreshes.value;
    refreshingId.value = order.productionOrderId;
    setRefreshingOrder(true);
    try {
        if (await applyMoves(moves.value, possible.value, closings.value, withRefresh(refreshed, order.productionOrderId))) {
            history.value.push({ moves: moves.value, closings: closings.value, refreshes: refreshed, manual: previousManual, key: rowKey(order) });
            showWhereItWent(rowKey(order));
        }
    } catch {
        failure.value = 'Не удалось получить результат обновления заказа. Повторите попытку.';
    } finally {
        refreshingId.value = null;
        setRefreshingOrder(false);
    }
}

function refreshChangedOrder(order) {
    const placed = [...rows.value, ...queue.value].find((row) => row.productionOrderId === order.id);
    return refreshOrder(placed ?? { productionOrderId: order.id });
}

function openManualSchedule(order) {
    closeMenu();
    const pending = manualSchedules.value.find((entry) => entry.productionOrderId === order.productionOrderId);
    manualEditing.value = pending ? {
        ...order,
        manualSchedule: 'startAt' in pending ? (pending.startAt ? pending : null) : order.manualSchedule,
        manualReadyAt: 'readyAt' in pending ? pending.readyAt : order.manualReadyAt,
    } : order;
}

async function applyManualSchedule(order, start, end, offset, readyAt) {
    const previous = [...manualSchedules.value];
    const next = withManualSchedule(previous, order, start, end, offset, readyAt);
    if (! await applyMoves(moves.value, possible.value, closings.value, refreshes.value, next)) {
        const message = failure.value;
        failure.value = null;
        return message ?? 'Не удалось изменить ручные даты.';
    }
    history.value.push({ moves: moves.value, closings: closings.value, refreshes: refreshes.value, manual: previous, key: rowKey(order) });
    manualEditing.value = null;
    showWhereItWent(rowKey(order));
    return null;
}

/** Пункт меню «Обновить заказ из 1С» — только у заказов, изменённых в 1С. */
function refreshState(order) {
    if (! order.productionOrderId || ! changedIds.value.includes(order.productionOrderId)) {
        return null;
    }

    if (isRefreshed(refreshes.value, order.productionOrderId)) {
        return 'Обновлён — сохраните план';
    }

    return isPlanning.value ? 'ready' : 'Обновить заказ можно в режиме планирования';
}

/** Рабочие участки для формы: «Распределения» среди них нет. */
const formSections = computed(() => props.workshops.flatMap(
    (workshop) => workshop.sections
        .filter((section) => section.id !== props.typedSections.embroidery && section.id !== props.typedSections.logo)
        .map((section) => ({
            id: section.id,
            label: `${workshop.name} — ${section.fullName}`
        }))
));

/**
 * Добавить возможный заказ: сервер ставит его в конец очереди участка.
 * Возвращает текст ошибки для формы или null, если заказ встал.
 */
async function addPossible(form) {
    const key = newKey();
    const next = withPossible(possible.value, form, key);

    if (! await applyMoves(moves.value, next)) {
        const message = failure.value;

        failure.value = null;

        return message ?? 'Не удалось добавить возможный заказ';
    }

    possible.value = next;
    formOpen.value = false;
    showWhereItWent(`p${key}`);

    return null;
}

async function removePossible(key) {
    const next = withoutPossible(possible.value, key);

    if (await applyMoves(moves.value, next)) {
        possible.value = next;
    }
}

/** Название участка возможного заказа — для списка в правой колонке. */
function sectionLabel(sectionId) {
    return formSections.value.find((section) => section.id === sectionId)?.label ?? '';
}

/**
 * Отмена последнего переноса: возвращаем предыдущий список и просим сервер
 * пересчитать по нему. Пустой список — это сохранённый план как он есть.
 */
async function undo() {
    if (history.value.length === 0 || isBusyByOther.value) {
        return;
    }

    const previous = history.value.pop();

    const previousPossible = previous.possible ?? possible.value;

    if (await applyMoves(previous.moves, previousPossible, previous.closings, previous.refreshes ?? [], previous.manual ?? [])) {
        moves.value = previous.moves;
        closings.value = previous.closings;
        possible.value = previousPossible;
        showWhereItWent(previous.key);

        return;
    }

    history.value.push(previous);
}

/**
 * План сменили, пока экран был открыт (решение пользователя 2026-09-24):
 * двигать заказы по неактуальному плану нельзя — экран перечитывается на
 * действующий, несохранённые переносы пропадают.
 */
function leaveStalePlan() {
    discardLocal();
    failure.value = 'План уже неактуален — открыт действующий';
    reloadingStalePlan = true;
    router.reload({ onFinish: () => { reloadingStalePlan = false; } });
}

/**
 * Пометки правок.
 *
 * На экране варианта, пока в нём ничего не двигали, — из его раскладки
 * (п. 5 задания): перенесённый автором — серая штриховка, сдвинувшийся —
 * пунктирная рамка. На обычной диаграмме — несохранённые правки этого экрана
 * (переносы из `moves`, сдвиги из последнего пересчёта): готовность раньше —
 * зелёная штриховка, позже — красная. Сохранили план — пометки пропадают.
 */
function changeMark(order) {
    if (props.variant && moves.value.length === 0) {
        if (order.movedByAuthor) {
            return 'hatched';
        }

        return order.shiftedFromBase ? 'shifted' : '';
    }

    if (order.productionOrderId === null) {
        return '';
    }

    // Решения пользователя 2026-09-27: сдвинувшаяся готовность — косая
    // штриховка, раньше — зелёная, позже — красная. Перенесённый руками —
    // по сдвигу его собственной готовности; не сдвинулся — зелёная.
    const shift = shifts.value.find((row) => row.productionOrderId === order.productionOrderId);
    const moved = moves.value.some((move) => move.productionOrderId === order.productionOrderId);

    // Из «Распределения»: заказ не был запланирован, а теперь запланирован —
    // всегда зелёный, какой бы ни вышла дата против прикидки по средней.
    if (moved && props.unallocated.some((row) => row.productionOrderId === order.productionOrderId)) {
        return 'hatched-early';
    }

    if (shift && shift.days > 0) {
        return 'hatched-late';
    }

    if (shift || moved) {
        return 'hatched-early';
    }

    return '';
}

/** Ссылка на сохранённый вариант: её менеджер и отправляет остальным. */
const variantLink = ref(null);

/**
 * «Сохранить как вариант» — предложение менеджера (пункт 5 задания).
 *
 * Действующий план не меняется: вариант живёт отдельной версией и станет
 * основным только рукой начальника производства.
 */
async function saveVariant() {
    if (manualSchedules.value.length > 0) {
        failure.value = 'Ручные даты фиксируются через «Сохранить план». Сначала сохраните план.';
        return;
    }
    if (closings.value.length > 0) {
        failure.value = 'Закрытие заказа в вариант не входит — сохраните план или отмените закрытие';

        return;
    }

    if (refreshes.value.length > 0) {
        failure.value = 'Обновление заказа из 1С в вариант не входит — сохраните план или отмените обновление';

        return;
    }

    const response = await fetch('/plan/variant', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? ''
        },
        body: JSON.stringify({
            basePlanId: basePlanId.value,
            moves: moves.value,
            possibleOrders: toPayload(possible.value)
        })
    });

    const payload = await response.json().catch(() => ({}));

    if (! response.ok) {
        if (payload.stale) {
            leaveStalePlan();

            return false;
        }

        failure.value = payload.message ?? 'Не удалось сохранить вариант';

        return;
    }

    failure.value = null;
    variantLink.value = payload;
}

async function copyLink() {
    await navigator.clipboard?.writeText(variantLink.value.url).catch(() => {});
}

/**
 * «Согласен» — отметка менеджера на чужом варианте (пункт 6 задания).
 *
 * Ответ — тот же экран с обновлённой шапкой: видно, кого ещё ждать.
 */
function agree() {
    router.post(`/plan/variant/${props.variant.id}/agree`, {}, { preserveScroll: true });
}

/** НОП отмечает за менеджера, который ещё не отметился. */
function agreeFor(person) {
    router.post(`/plan/variant/${props.variant.id}/agree-for/${person.userId}`, {}, { preserveScroll: true });
}

/**
 * «Утвердить как основной» — решение начальника производства (пункт 8).
 *
 * При успехе сервер уводит на действующий план: вариант им и стал.
 */
function approveVariant() {
    router.post(`/plan/variant/${props.variant.id}/approve`);
}

/**
 * «Сохранить план»: сервер применяет переносы к заказам и заводит новую
 * действующую версию. После этого накопленный список переносов пуст.
 */
async function save() {
    const response = await fetch('/plan/save', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            Accept: 'application/json',
            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content ?? ''
        },
        body: JSON.stringify({
            basePlanId: basePlanId.value,
            moves: moves.value,
            closings: closings.value,
            refreshes: toRefreshPayload(refreshes.value),
            manualSchedules: manualSchedules.value
        })
    });

    const payload = await response.json().catch(() => ({}));

    if (! response.ok) {
        if (payload.stale) {
            leaveStalePlan();

            return false;
        }

        if (payload.refusals) {
            oneCRefusals.value = { message: payload.message, refusals: payload.refusals };

            return false;
        }

        failure.value = payload.message ?? 'Не удалось сохранить план';

        return false;
    }

    oneCRefusals.value = null;
    manualSchedules.value = [];
    moves.value = [];
    closings.value = [];
    refreshes.value = [];
    changedIds.value = payload.changedOrderIds ?? [];
    changedOrders.value = payload.changedOrders ?? [];
    history.value = [];
    shifts.value = [];
    failure.value = null;
    rows.value = payload.orders;
    queue.value = payload.unallocated;
    frozenIds.value = payload.frozenOrderIds ?? frozenIds.value;
    saved.value = payload.planTitle + (changedOrders.value.length
        ? '\nПлан неактуален: остались непринятые изменения заказов из 1С. Они будут показаны при следующем входе.' : '');
    basePlanId.value = payload.planId;
    closedPending.value = [];
    resetClosed();

    return true;
}

onSave(props.variant ? null : save);

async function restoreDraft() {
    if (props.variant) return;
    const planning = page.props.planning;
    const { changes, error } = takePlanDraft(planning, basePlanId.value);
    if (! changes) {
        if (error) {
            setChanges(0);
            failure.value = error;
        }
        return;
    }

    moves.value = changes.moves;
    closings.value = changes.closings;
    refreshes.value = changes.refreshes;
    manualSchedules.value = changes.manualSchedules;
    possible.value = changes.possible;
    history.value = changes.history;
    setChanges(moves.value.length + closings.value.length + refreshes.value.length + manualSchedules.value.length);
    onSave(null);
    draftNeedsPreview.value = true;
    await previewDraft();
}

async function previewDraft() {
    restoringDraft.value = true;
    try {
        if (! await applyMoves(moves.value) && failure.value) {
            failure.value = `Черновик не пересчитан. ${failure.value}`;
        }
    } catch {
        if (diagramMounted) failure.value = 'Не удалось пересчитать черновик. Правки можно исправить или отменить на диаграмме.';
    } finally {
        restoringDraft.value = false;
    }
}

function shiftLabel(row) {
    const sign = row.days > 0 ? '+' : '−';

    return `${sign}${Math.abs(row.days).toFixed(1).replace('.', ',')} дн.`;
}

/** Тултип идёт за курсором, но не вылезает за правый и нижний край окна. */
function pointer(event, width, height) {
    return {
        x: Math.min(event.clientX + 14, window.innerWidth - width),
        y: Math.min(event.clientY + 14, window.innerHeight - height)
    };
}

function showTooltip(order, event) {
    if (menu.value || tooltip.value?.pinned) {
        return;
    }

    tooltip.value = { order, ...pointer(event, TOOLTIP_WIDTH, TOOLTIP_HEIGHT) };
}

function moveTooltip(event) {
    if (tooltip.value && ! tooltip.value.pinned) {
        Object.assign(tooltip.value, pointer(event, TOOLTIP_WIDTH, TOOLTIP_HEIGHT));
    }
}

function hideTooltip() {
    if (! tooltip.value?.pinned) tooltip.value = null;
}

function openMenu(order, event) {
    tooltip.value = null;
    menu.value = { order, ...pointer(event, MENU_WIDTH, MENU_HEIGHT) };
}

function closeMenu() {
    menu.value = null;
    exportOpen.value = false;
    searchOpen.value = false;
}

// Меню выгрузки плана участков для начальников цехов (пункт J): только НПР и
// директор. Выгружается действующий план, а не то, что на экране: несохранённые
// переносы и вариант менеджера начальнику цеха отдавать нельзя.
const exportOpen = ref(false);

function onKeydown(event) {
    if (restoringDraft.value) return;
    if (event.key === 'Escape') {
        closeMenu();
        dismissSearchTooltip();
        hideTooltip();

        return;
    }

    // Проверяем код клавиши, а не символ: на русской раскладке Ctrl+Z даёт
    // `key` = «я», и сравнение с 'z' не сработало бы.
    if ((event.ctrlKey || event.metaKey) && event.code === 'KeyZ') {
        event.preventDefault();
        undo();
    }
}

onMounted(() => {
    removeNavigationGuard = router.on('before', () => ! isSaving.value || reloadingStalePlan);
    restoreDraft();
    window.addEventListener('pointerdown', dismissSearchTooltip, true);
    window.addEventListener('click', dismissSearchTooltip, true);
    window.addEventListener('resize', positionPinnedTooltip);
    window.addEventListener('scroll', positionPinnedTooltip, true);
    window.addEventListener('click', closeMenu);
    window.addEventListener('keydown', onKeydown);
    loadClosed();
});

onBeforeUnmount(() => {
    diagramMounted = false;
    removeNavigationGuard?.();
    if (! props.variant && draftSessionId != null
        && (moves.value.length || closings.value.length || refreshes.value.length || manualSchedules.value.length || possible.value.length)) {
        parkPlanDraft(draftSessionId, basePlanId.value, {
            moves: moves.value,
            closings: closings.value,
            refreshes: refreshes.value,
            manualSchedules: manualSchedules.value,
            possible: possible.value,
            history: history.value
        });
    }
    onSave(null);
    window.removeEventListener('pointerdown', dismissSearchTooltip, true);
    window.removeEventListener('click', dismissSearchTooltip, true);
    window.removeEventListener('resize', positionPinnedTooltip);
    window.removeEventListener('scroll', positionPinnedTooltip, true);
    window.removeEventListener('click', closeMenu);
    window.removeEventListener('keydown', onKeydown);
    document.removeEventListener('dragover', trackPointer);
    cancelAnimationFrame(autoScrollFrame);
    clearTimeout(highlightTimer);
    clearTimeout(closedTimer);
    // Кнопка «Сохранить» живёт в шапке и переживает уход с экрана.
    setPossibleOrders(0);
});

/** «Сегодня»: вернуть окно в исходное положение — сейчас у левого края. */
function goToday() {
    view.value = openingWindow(scale.value, props.timeline.now, windowOptions);
}

/** Стрелки сдвигают окно на всю его ширину. */
function step(direction) {
    view.value = movedBy(view.value, direction * view.value.length);
}

function setScale(next) {
    view.value = rescaled(view.value, next);
}
</script>

<template>
    <div
        class="flex flex-col overflow-hidden"
        :inert="restoringDraft"
        :aria-busy="restoringDraft"
        :class="bannerShown ? 'h-[calc(100vh-3.5rem-2.25rem)]' : 'h-[calc(100vh-3.5rem)]'"
    >
        <div v-if="draftNeedsPreview" class="flex shrink-0 items-center gap-3 border-b border-amber-200 bg-amber-50 px-5 py-2 text-amber-900" role="status">
            <span>{{ restoringDraft ? 'Пересчитываем черновик…' : 'Черновик сохранён в этой вкладке. На диаграмме показан действующий план, пока черновик не пересчитан.' }}</span>
            <button v-if="! restoringDraft" type="button" class="font-semibold underline" @click="previewDraft">
                Повторить пересчёт
            </button>
        </div>
        <div v-if="changedOrders.length && ! variant" class="flex shrink-0 items-center gap-3 border-b border-amber-200 bg-amber-50 px-5 py-2 text-amber-900">
            <span>План неактуален: есть непринятые изменения заказов из 1С.</span>
            <button type="button" class="font-semibold underline" @click="showingChanges = true">Посмотреть расхождения</button>
        </div>
        <OneCChangesPanel v-if="! variant && showingChanges"
            :orders="changedOrders" :refreshes="refreshes" :planning="isPlanning"
            :busy-by-other="isBusyByOther" :planner-name="planningSession?.userName"
            :saving="isSaving" :refreshing-id="refreshingId"
            @start="startPlanning" @refresh="refreshChangedOrder" @close="showingChanges = false" />

        <!-- Экран открыт по ссылке на вариант: это предложение, а не план. -->
        <div
            v-if="variant"
            class="flex min-h-10 shrink-0 flex-wrap items-center gap-3 border-b border-violet-200 bg-violet-50 px-5 py-1.5 text-violet-900"
        >
            <span class="font-semibold">{{ variant.title }}</span>
            <span v-if="variant.authorName" class="text-violet-800">
                предложил {{ variant.authorName }}
            </span>

            <span class="flex items-center gap-3 text-[12px] text-violet-800">
                <span class="flex items-center gap-1.5">
                    <span class="hatched h-3 w-5 rounded-sm border border-violet-400 bg-white"></span>
                    перенёс автор
                </span>
                <span class="flex items-center gap-1.5">
                    <span class="shifted h-3 w-5 rounded-sm border border-violet-400 bg-white"></span>
                    сдвинулся срок
                </span>
            </span>

            <span class="ml-auto flex flex-wrap items-center gap-2">
                <span class="text-[12px] text-violet-700">
                    согласны {{ variant.agreedCount }} из {{ variant.coordinators.length }}
                </span>

                <template v-for="person in variant.coordinators" :key="person.userId">
                    <button
                        v-if="! person.agreed && variant.canAgreeFor && person.userId !== $page.props.auth.user?.id"
                        type="button"
                        class="rounded-md border border-violet-300 bg-white px-2 py-0.5 text-[12px] text-violet-700 hover:bg-violet-100 disabled:cursor-default disabled:text-neutral-300"
                        :disabled="isBusyByOther"
                        :title="`Отметить согласие за ${person.name}`"
                        @click="agreeFor(person)"
                    >{{ person.name }} · отметить за него</button>
                    <span
                        v-else
                        class="rounded-md px-2 py-0.5 text-[12px]"
                        :class="person.agreed
                            ? 'bg-emerald-100 text-emerald-900'
                            : 'bg-white text-violet-700'"
                        :title="person.agreedAt ? `Отметка ${person.agreedAt}` : ''"
                    >{{ person.agreed ? '✓ ' : '' }}{{ person.name }}<template v-if="person.markedByName"> — отметил {{ person.markedByName }}, {{ person.agreedAt }}</template></span>
                </template>

                <button
                    v-if="variant.canAgree"
                    type="button"
                    class="rounded-lg px-3 py-1.5 font-medium text-white"
                    :class="isBusyByOther ? 'cursor-default bg-neutral-300' : 'bg-violet-600 hover:bg-violet-700'"
                    :disabled="isBusyByOther"
                    @click="agree"
                >Согласен</button>

                <span
                    v-else-if="variant.iAgreed"
                    class="rounded-lg bg-emerald-100 px-3 py-1.5 font-medium text-emerald-900"
                >Вы согласны</span>

                <button
                    v-if="variant.canApprove"
                    type="button"
                    class="rounded-lg px-3 py-1.5 font-medium text-white"
                    :class="isBusyByOther ? 'cursor-default bg-neutral-300' : 'bg-blue-600 hover:bg-blue-700'"
                    :disabled="isBusyByOther"
                    @click="approveVariant"
                >Утвердить как основной</button>
            </span>
        </div>

        <div
            v-if="variant?.isStale"
            class="flex shrink-0 items-center gap-2 border-b border-amber-200 bg-amber-50 px-5 py-2 text-amber-900"
        >
            <span class="font-semibold">Вариант устарел.</span>
            План изменился после его сохранения — согласовать и утвердить его нельзя.
        </div>

        <div
            v-else-if="variant?.hasPossible"
            class="flex shrink-0 items-center gap-2 border-b border-amber-200 bg-amber-50 px-5 py-2 text-amber-900"
        >
            <span class="font-semibold">В варианте есть возможный заказ.</span>
            Пока заказа нет, согласовать и утвердить вариант нельзя — вариант только для просмотра расклада.
        </div>

        <div class="flex min-h-12 shrink-0 items-center gap-3 border-b border-neutral-200 bg-white px-5 py-1.5">
            <div class="flex rounded-lg bg-neutral-100 p-0.5">
                <button
                    v-for="item in SCALES"
                    :key="item.key"
                    type="button"
                    class="rounded-md px-3 py-1 whitespace-nowrap text-neutral-500"
                    :class="{ 'bg-white font-semibold text-neutral-900 shadow-sm': item.key === scale }"
                    @click="setScale(item.key)"
                >{{ item.title }}</button>
            </div>

            <button
                type="button"
                class="rounded-lg border border-neutral-200 px-3 py-1.5 font-medium hover:bg-neutral-50"
                :class="atToday ? 'text-neutral-400' : 'text-neutral-700'"
                @click="goToday"
            >Сегодня</button>

            <div class="flex items-center gap-1">
                <button
                    type="button"
                    class="flex h-8 w-9 items-center justify-center rounded-lg border border-neutral-300 text-[22px] leading-none font-bold text-neutral-800 hover:bg-neutral-100"
                    title="Назад"
                    @click="step(-1)"
                >‹</button>
                <button
                    type="button"
                    class="flex h-8 w-9 items-center justify-center rounded-lg border border-neutral-300 text-[22px] leading-none font-bold text-neutral-800 hover:bg-neutral-100"
                    title="Вперёд"
                    @click="step(1)"
                >›</button>
            </div>

            <div class="flex min-w-0 flex-1 flex-wrap items-center gap-x-3 gap-y-1 text-neutral-700">
                <span
                    v-for="(manager, index) in managers"
                    :key="manager"
                    class="flex items-center gap-1.5 whitespace-nowrap"
                >
                    <span class="h-2.5 w-2.5 rounded-sm" :class="PALETTE_DOTS[index % PALETTE_DOTS.length]"></span>
                    <span :title="manager">{{ withInitials(manager) }}</span>
                </span>
                <span v-if="hasOrdersWithoutManager" class="flex items-center gap-1.5 whitespace-nowrap">
                    <span class="h-2.5 w-2.5 rounded-sm bg-neutral-300"></span>
                    Без менеджера
                </span>
            </div>

            <button
                type="button"
                class="ml-auto rounded-lg border border-neutral-200 px-3 py-1.5 font-medium whitespace-nowrap"
                :class="isBusyByOther ? 'cursor-default text-neutral-300' : 'text-neutral-700 hover:bg-neutral-50'"
                :disabled="isBusyByOther"
                @click="formOpen = true"
            >+ Возможный заказ</button>

            <div v-if="$page.props.auth.user?.isPlanner" class="relative">
                <button
                    type="button"
                    class="rounded-lg border border-neutral-200 px-3 py-1.5 font-medium whitespace-nowrap text-neutral-700 hover:bg-neutral-50"
                    @click.stop="exportOpen = ! exportOpen"
                >Выгрузить ▾</button>

                <div
                    v-if="exportOpen"
                    class="absolute top-full right-0 z-40 mt-1 w-80 rounded-xl border border-neutral-200 bg-white p-2 shadow-lg"
                    @click.stop
                >
                    <div class="px-2 pb-1 text-[12px] text-neutral-500">
                        Действующий план участка для начальника цеха
                    </div>

                    <template v-for="workshop in workshops" :key="workshop.id">
                        <div class="px-2 pt-2 text-[11px] font-semibold tracking-wide text-neutral-400 uppercase">
                            {{ workshop.name }}
                        </div>

                        <div
                            v-for="section in workshop.sections"
                            :key="section.id"
                            class="flex items-center gap-2 rounded-md px-2 py-1 hover:bg-neutral-50"
                        >
                            <span class="min-w-0 flex-1 truncate text-neutral-800">{{ section.fullName }}</span>
                            <a
                                :href="`/plan/export/${section.id}/pdf`"
                                class="rounded-md border border-neutral-200 px-2 py-0.5 text-[12px] font-medium text-neutral-700 hover:bg-white"
                            >PDF</a>
                            <a
                                :href="`/plan/export/${section.id}/xlsx`"
                                class="rounded-md border border-neutral-200 px-2 py-0.5 text-[12px] font-medium text-neutral-700 hover:bg-white"
                            >XLSX</a>
                        </div>
                    </template>
                </div>
            </div>

            <button
                type="button"
                class="rounded-lg border border-neutral-200 px-3 py-1.5 font-medium whitespace-nowrap"
                :class="isBusyByOther ? 'cursor-default text-neutral-300' : 'text-neutral-700 hover:bg-neutral-50'"
                :disabled="isBusyByOther"
                @click="saveVariant"
            >Сохранить как вариант</button>

            <div class="relative" @click.stop>
                <label class="flex items-center gap-2 rounded-lg border border-neutral-200 px-3 py-1.5 text-neutral-400">
                    <span>Поиск</span>
                    <input
                        v-model="orderQuery"
                        type="search"
                        placeholder="номер заказа или контрагент"
                        class="w-48 text-neutral-800 outline-none placeholder:text-neutral-400"
                        aria-label="Поиск заказа по номеру или контрагенту"
                        :aria-expanded="searchOpen && !!orderQuery.trim()"
                        aria-controls="plan-order-search"
                        @focus="searchOpen = true"
                        @input="searchOpen = true"
                        @keydown.enter.prevent="searchResults.length && showSearchResult(searchResults[0])"
                        @keydown.esc.stop="searchOpen = false"
                    >
                </label>
                <div
                    v-if="searchOpen && orderQuery.trim()"
                    id="plan-order-search"
                    class="absolute right-0 top-full z-40 mt-1 w-96 max-w-[90vw] overflow-hidden rounded-lg border border-neutral-200 bg-white shadow-xl"
                >
                    <div class="border-b border-neutral-100 px-3 py-2 text-[12px] text-neutral-500" role="status" aria-live="polite">
                        {{ searchResults.length ? `Найдено в открытом плане: ${searchResults.length}` : 'В открытом плане заказ не найден' }}
                    </div>
                    <div class="max-h-72 overflow-y-auto">
                        <button
                            v-for="order in searchResults"
                            :key="rowKey(order)"
                            type="button"
                            class="block w-full border-b border-neutral-100 px-3 py-2 text-left hover:bg-blue-50 focus:bg-blue-50"
                            @click="showSearchResult(order)"
                        >
                            <span class="block font-semibold text-neutral-900">{{ order.orderNumber }} <span v-if="order.orderYear" class="font-normal text-neutral-400">/ {{ order.orderYear }}</span></span>
                            <span class="block truncate text-neutral-600">{{ order.counterparty }}</span>
                            <span class="block text-[11px] text-neutral-400">{{ order.workshopSectionId === distributionSectionId ? 'Распределение' : sectionLabel(order.workshopSectionId) }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <div class="flex min-h-0 flex-1 overflow-hidden">
            <!-- Названия и лента прокручиваются вместе, независимо от правого списка. -->
            <div data-plan-scroll class="flex min-h-0 min-w-0 flex-1 overflow-x-hidden overflow-y-auto overscroll-y-contain">
            <aside class="sticky left-0 z-20 w-[192px] shrink-0 border-r border-neutral-200 bg-white">
                <div class="sticky top-0 z-10 flex h-16 items-end border-b border-neutral-400 bg-white px-4 pb-2 text-[11px] font-semibold tracking-wide text-neutral-400 uppercase">
                    Участки
                </div>

                <div v-for="workshop in workshops" :key="workshop.id">
                    <div class="flex h-9 items-center border-b border-neutral-100 bg-neutral-50 px-4 font-semibold text-neutral-800"
                        :data-workshop-header="workshop.id"
                        @dragover.prevent.stop="overWorkshop"
                        @drop.prevent.stop="dropOnWorkshop">
                        {{ workshop.name }}
                        <span class="ml-auto text-neutral-400">{{ workshop.sections.length }}</span>
                    </div>

                    <template v-for="section in workshop.sections" :key="section.id">
                        <div
                            v-if="isCollapsed(section.id)"
                            class="flex h-[18px] items-center gap-1 border-b border-neutral-100 pr-4 pl-1"
                        >
                            <button
                                type="button"
                                class="flex h-4 w-4 shrink-0 items-center justify-center text-[10px] leading-none text-neutral-500 hover:text-neutral-900"
                                title="Развернуть"
                                @click="toggleSection(section.id)"
                            >▶</button>
                            <span class="truncate text-[11px] leading-none font-semibold text-neutral-900">{{ section.name }}</span>
                        </div>

                        <div
                            v-else
                            class="flex h-13 items-center gap-1 border-b border-neutral-100 pr-4 pl-1"
                        >
                            <button
                                type="button"
                                class="flex h-4 w-4 shrink-0 items-center justify-center text-[10px] leading-none text-neutral-500 hover:text-neutral-900"
                                title="Свернуть"
                                @click="toggleSection(section.id)"
                            >▼</button>
                            <div class="flex min-w-0 flex-col justify-center">
                                <span class="font-semibold text-neutral-900">{{ section.name }}</span>
                                <span class="truncate text-[12px] text-neutral-600">
                                    {{ busyUntil[section.id] ? 'занят до ' + busyUntil[section.id] : section.fullName }}
                                </span>
                            </div>
                        </div>
                    </template>
                </div>
            </aside>

            <div
                ref="timelineArea"
                class="relative min-w-0 flex-1"
                :class="pan ? 'cursor-grabbing select-none' : 'cursor-grab'"
                @pointerdown="startPan"
                @pointermove="movePan"
                @pointerup="endPan"
                @pointercancel="endPan"
            >
                <div class="sticky top-0 z-10 bg-white">
                    <div class="relative h-8 overflow-hidden border-b border-neutral-300">
                        <div
                            v-for="group in view.groups"
                            :key="group.key"
                            class="absolute inset-y-0 flex items-center overflow-hidden border-r border-neutral-400 px-2 text-[12px] font-medium whitespace-nowrap text-neutral-700"
                            :style="slotStyle(group)"
                        >
                            <span class="shrink-0 truncate">{{ group.label }}</span>
                            <span
                                v-if="group.dates"
                                class="@container min-w-0 flex-1 truncate text-center font-normal text-neutral-500"
                            >{{ group.dates }}<span class="ml-1 hidden @min-[10rem]:inline">{{ group.year }}</span></span>
                        </div>
                    </div>

                    <div class="relative h-8 overflow-hidden border-b border-neutral-400">
                        <div
                            v-for="column in view.columns"
                            :key="column.key"
                            class="absolute inset-y-0 flex items-center justify-center overflow-hidden border-r border-neutral-300 text-[12px]"
                            :class="[cellClass(column), column.today ? 'font-semibold text-blue-600' : 'text-neutral-600']"
                            :style="slotStyle(column)"
                        >
                            <span class="truncate">{{ column.label }}</span>
                        </div>
                    </div>
                </div>

                <div
                    v-if="todayLine !== null"
                    class="pointer-events-none absolute bottom-0 z-10 w-px bg-blue-600"
                    :style="{ left: todayLine + '%', top: '64px' }"
                ></div>

                <div v-for="workshop in workshops" :key="workshop.id">
                    <div class="relative h-9 overflow-hidden border-b border-neutral-100 bg-neutral-50"
                        :data-workshop-header="workshop.id"
                        @dragover.prevent.stop="overWorkshop"
                        @drop.prevent.stop="dropOnWorkshop">
                        <div
                            v-for="column in view.columns"
                            :key="column.key"
                            class="absolute inset-y-0 border-r border-neutral-100"
                            :style="slotStyle(column)"
                        ></div>
                    </div>

                    <template v-for="section in workshop.sections" :key="section.id">
                    <div
                        v-if="isCollapsed(section.id)"
                        class="relative h-[18px] overflow-hidden border-b border-neutral-100"
                        @dragover="allowDropOnCollapsed"
                        @drop.prevent="dropOnCollapsed"
                    >
                        <div
                            v-for="column in view.columns"
                            :key="column.key"
                            class="absolute inset-y-0 border-r border-neutral-100"
                            :class="cellClass(column)"
                            :style="slotStyle(column)"
                        ></div>
                    </div>

                    <div
                        v-else
                        class="relative h-13 overflow-hidden border-b border-neutral-100"
                        :class="{ 'bg-blue-50/70': dropTarget?.sectionId === section.id }"
                        data-row="1"
                        @dragover="allowDrop(section.id, $event)"
                        @dragleave="leaveRow"
                        @drop.prevent="drop(section.id, $event)"
                    >
                        <div
                            v-if="dropTarget?.sectionId === section.id"
                            class="pointer-events-none absolute inset-y-0.5 z-30 w-[3px] rounded-full bg-blue-600 shadow-[0_0_0_1px_rgba(255,255,255,0.9)]"
                            :style="{ left: `calc(${indicatorLeft(section.id)}% - 1px)` }"
                        >
                            <span class="absolute -top-1 -left-[3.5px] h-2.5 w-2.5 rounded-full bg-blue-600"></span>
                            <span class="absolute -bottom-1 -left-[3.5px] h-2.5 w-2.5 rounded-full bg-blue-600"></span>
                        </div>
                        <div
                            v-for="column in view.columns"
                            :key="column.key"
                            class="absolute inset-y-0 border-r border-neutral-100"
                            :class="cellClass(column)"
                            :style="slotStyle(column)"
                        ></div>

                        <div
                            v-for="{ order, place } in closedBarsOf(section)"
                            :key="'closed-' + order.productionOrderId + order.sewingStartAt"
                            class="absolute top-1/2 flex h-[42px] -translate-y-1/2 cursor-default items-center overflow-hidden rounded-md border px-2"
                            :class="[
                                CLOSED,
                                place.clippedLeft ? 'rounded-l-none' : '',
                                place.clippedRight ? 'rounded-r-none' : ''
                            ]"
                            :style="barStyle(place)"
                            draggable="false"
                            @mouseenter="showTooltip(order, $event)"
                            @mousemove="moveTooltip($event)"
                            @mouseleave="hideTooltip"
                            @contextmenu.prevent.stop="openMenu(order, $event)"
                        >
                            <span v-if="place.clippedLeft" class="mr-1 shrink-0 opacity-60">‹</span>
                            <span class="mr-1 shrink-0">✓</span>
                            <span class="truncate font-semibold">{{ title(order) }}</span>
                            <span class="ml-1.5 truncate opacity-80">{{ order.counterparty }}</span>
                            <span v-if="place.clippedRight" class="ml-auto shrink-0 pl-1 opacity-60">›</span>
                        </div>

                        <template v-for="tail in tailsOf(section)" :key="'tail-' + rowKey(tail.order)">
                            <div
                                v-if="tail.place"
                                class="pointer-events-none absolute top-1/2 border-t border-dashed border-neutral-400"
                                :style="tailStyle(tail.place)"
                            ></div>

                            <div
                                v-if="tail.diamond !== null"
                                class="pointer-events-none absolute top-1/2 h-2 w-2 -translate-y-1/2 rotate-45 border"
                                :class="isLate(tail.order) ? 'border-red-500 bg-red-500' : 'border-neutral-400 bg-white'"
                                :style="diamondStyle(tail.diamond)"
                            ></div>
                        </template>

                        <div
                            v-for="{ order, place } in barsOf(section)"
                            :key="rowKey(order)"
                            :data-order-key="rowKey(order)"
                            class="absolute top-1/2 flex h-[42px] -translate-y-1/2 items-center overflow-hidden rounded-md border px-2"
                            :class="[
                                isBusyByOther || isFrozen(order) ? 'cursor-default' : 'cursor-grab',
                                order.isPossible ? 'possible-bar' : changeMark(order),
                                colorOf(order),
                                place.clippedLeft ? 'rounded-l-none' : '',
                                place.clippedRight || isComposite(order, section) ? 'rounded-r-none' : '',
                                isComposite(order, section) ? 'border-r-0' : '',
                                highlighted === rowKey(order) ? 'z-20 blink' : '',
                                isDragged(order) ? 'opacity-30' : ''
                            ]"
                            :style="barStyle(place)"
                            :draggable="! isBusyByOther"
                            @dragstart="startDrag(order, $event)"
                            @dragend="endDrag"
                            @mouseenter="showTooltip(order, $event)"
                            @mousemove="moveTooltip($event)"
                            @mouseleave="hideTooltip"
                            @contextmenu.prevent.stop="openMenu(order, $event)"
                        >
                            <span v-if="place.clippedLeft" class="mr-1 shrink-0 opacity-60">‹</span>
                            <span class="truncate font-semibold">{{ title(order) }}</span>
                            <span class="ml-1.5 truncate opacity-80">{{ order.counterparty }}</span>
                            <span v-if="place.clippedRight" class="ml-auto shrink-0 pl-1 opacity-60">›</span>

                            <span
                                v-if="isLate(order) && ! isComposite(order, section)"
                                class="absolute inset-y-0 right-0 w-[3px] bg-red-500"
                            ></span>
                        </div>

                        <div
                            v-for="{ order, place } in compositeTailsOf(section)"
                            :key="'composite-' + rowKey(order)"
                            class="@container absolute top-1/2 flex h-[42px] -translate-y-1/2 cursor-default items-center overflow-hidden rounded-r-md border px-1.5"
                            :class="[
                                colorOf(order),
                                place.clippedLeft ? '' : 'border-l-dashed',
                                place.clippedRight ? 'rounded-r-none' : '',
                                isDragged(order) ? 'opacity-20' : 'opacity-60'
                            ]"
                            :style="tailStyle(place)"
                            draggable="false"
                            @mouseenter="showTooltip(order, $event)"
                            @mousemove="moveTooltip($event)"
                            @mouseleave="hideTooltip"
                            @contextmenu.prevent.stop="openMenu(order, $event)"
                        >
                            <span class="hidden flex-col text-[10px] leading-tight @min-[4.5rem]:flex">
                                <span>Фурнитура</span>
                                <span>упаковка</span>
                            </span>

                            <span
                                v-if="isLate(order) && place.clippedRight === false"
                                class="absolute inset-y-0 right-0 w-[3px] bg-red-500"
                            ></span>
                        </div>
                    </div>
                    </template>
                </div>
            </div>

            </div>

            <aside
                data-unallocated-scroll
                class="z-20 min-h-0 w-[280px] shrink-0 overflow-x-hidden overflow-y-auto overscroll-y-contain border-l border-neutral-200 bg-white"
                :class="{ 'bg-blue-50/70': dropTarget?.sectionId === distributionSectionId }"
                @dragover="allowDrop(distributionSectionId, $event)"
                @dragleave="leaveRow"
                @drop.prevent="drop(distributionSectionId)"
            >
                <!-- Возможные заказы автора: убрать можно только отсюда. -->
                <div v-if="possible.length" class="border-b border-neutral-200 bg-white p-3">
                    <div class="mb-2 flex items-center">
                        <span class="font-semibold text-neutral-900">Возможные заказы</span>
                        <span class="ml-2 text-neutral-400">· {{ possible.length }}</span>
                    </div>

                    <div class="flex flex-col gap-2">
                        <article
                            v-for="order in possible"
                            :key="order.key"
                            class="possible rounded-xl border border-neutral-300 p-2.5 text-[12px]"
                        >
                            <div class="flex items-start gap-2">
                                <span class="min-w-0 flex-1 truncate font-medium text-neutral-900">{{ order.productName }}</span>
                                <button
                                    type="button"
                                    class="shrink-0 text-neutral-400 hover:text-red-600 disabled:text-neutral-200"
                                    title="Убрать возможный заказ"
                                    :disabled="isBusyByOther"
                                    @click="removePossible(order.key)"
                                >✕</button>
                            </div>
                            <div class="mt-0.5 truncate text-neutral-600">{{ order.quantity }} шт · {{ sectionLabel(order.workshopSectionId) }}</div>
                            <div v-if="order.counterparty" class="truncate text-neutral-500">{{ order.counterparty }}</div>
                        </article>
                    </div>
                </div>

                <div class="sticky top-0 z-10 flex h-16 items-end border-b border-neutral-200 bg-white px-4 pb-2">
                    <span class="font-semibold text-neutral-900">Не распределены</span>
                    <span class="ml-2 text-neutral-400">· {{ queue.length }}</span>
                </div>

                <div v-if="queue.length === 0" class="px-4 py-6 text-neutral-400">
                    Все заказы распределены
                </div>

                <div class="flex flex-col gap-2 p-3">
                    <article
                        v-for="order in queue"
                        :key="rowKey(order)"
                        :data-order-key="rowKey(order)"
                        class="rounded-xl border border-neutral-200 p-3"
                        :class="[
                            isBusyByOther ? 'cursor-default' : 'cursor-grab',
                            highlighted === rowKey(order) ? 'came-back border-blue-300' : '',
                            isDragged(order) ? 'opacity-40' : ''
                        ]"
                        :draggable="! isBusyByOther"
                        @dragstart="startDrag(order, $event)"
                        @dragend="endDrag"
                    >
                        <div class="flex items-start gap-2">
                            <span class="font-semibold text-neutral-900">{{ order.orderNumber }}</span>
                            <span
                                v-if="order.managerName"
                                class="ml-auto truncate rounded-md px-1.5 py-0.5 text-[11px]"
                                :class="colorOf(order)"
                            >{{ order.managerName }}</span>
                        </div>

                        <div class="mt-1 truncate text-neutral-800">{{ order.counterparty }}</div>
                        <div class="mt-0.5 truncate text-[12px] text-neutral-600">{{ itemLabel(order) }}</div>
                        <!-- Своей строкой: в конце строки изделия количество съедало многоточие. -->
                        <div v-if="order.item?.quantity" class="mt-0.5 text-[12px] font-semibold text-neutral-800">
                            {{ order.item.quantity }} шт
                        </div>

                        <div class="mt-2 flex items-center gap-2 text-[12px]">
                            <span
                                v-if="order.desiredReadyAt"
                                class="rounded-md px-1.5 py-0.5"
                                :class="isTight(order) ? 'bg-red-50 text-red-700' : 'bg-neutral-100 text-neutral-600'"
                            >Готовность к {{ shortDateOf(order.desiredReadyAt) }}</span>

                            <span class="ml-auto whitespace-nowrap text-neutral-600">{{ durationLabel(order) }}</span>
                        </div>
                    </article>
                </div>
            </aside>
        </div>

        <PossibleOrderForm
            v-if="formOpen"
            :sections="formSections"
            :submit="addPossible"
            @close="formOpen = false"
        />

        <MessageDialog
            v-if="oneCRefusals"
            title="План не сохранён — 1С отказала"
            :text="oneCRefusals.message"
            :items="oneCRefusals.refusals"
            @close="oneCRefusals = null"
        />

        <MessageDialog
            v-else-if="failure"
            title="Действие не выполнено"
            :text="failure"
            @close="failure = null"
        />

        <!-- Успех, но со ссылкой: само не закрывается, её надо успеть скопировать. -->
        <MessageDialog
            v-else-if="variantLink"
            tone="success"
            title="Вариант сохранён"
            :text="variantLink.planTitle"
            :auto-close="false"
            @close="variantLink = null"
        >
            <div class="mt-3 flex items-center gap-2">
                <input
                    :value="variantLink.url"
                    readonly
                    class="min-w-0 flex-1 rounded-lg border border-neutral-200 bg-neutral-50 px-2 py-1.5 text-[12px] text-neutral-800 outline-none"
                >
                <button
                    type="button"
                    class="rounded-lg bg-emerald-600 px-3 py-1.5 font-medium whitespace-nowrap text-white hover:bg-emerald-700"
                    @click="copyLink"
                >Копировать</button>
            </div>

            <div class="mt-2 text-[12px] text-neutral-500">
                Согласовать должны: {{ variantLink.coordinators.map((person) => person.name).join(', ') || '—' }}
            </div>
        </MessageDialog>

        <MessageDialog
            v-else-if="serverError"
            :title="serverError.title"
            :text="serverError.text"
            :items="serverError.items"
            @close="serverError = null"
        />

        <MessageDialog
            v-else-if="serverSuccess"
            tone="success"
            title="Готово"
            :text="serverSuccess"
            @close="serverSuccess = null"
        />

        <MessageDialog
            v-else-if="saved"
            tone="success"
            title="План сохранён"
            :text="saved"
            @close="saved = null"
        />

        <div
            v-if="shifts.length"
            class="fixed right-5 bottom-5 z-50 w-[360px] rounded-xl border border-neutral-200 bg-white p-3 shadow-lg"
        >
            <div class="flex items-center gap-2">
                <span class="font-semibold text-neutral-900">Сдвинулись заказы: {{ shifts.length }}</span>
                <button type="button" class="ml-auto text-neutral-400" @click="shifts = []">✕</button>
            </div>

            <p class="mt-1 text-[11px] text-neutral-500">
                Сдвиг срока готовности в календарных днях.
                Расчёт: {{ calculationMode === 'seamstresses' ? 'по швеям и табелю' : 'по средней производительности участка' }}.
            </p>

            <div class="mt-2 max-h-56 overflow-y-auto">
                <div
                    v-for="row in shifts"
                    :key="row.orderNumber"
                    class="flex items-center gap-2 border-t border-neutral-100 py-1.5 text-[12px] first:border-t-0"
                >
                    <span class="w-[110px] shrink-0 truncate text-neutral-700">{{ row.orderNumber }}</span>
                    <span class="truncate text-neutral-500">{{ row.name }}</span>
                    <span
                        class="ml-auto whitespace-nowrap"
                        :class="row.days > 0 ? 'text-red-600' : 'text-emerald-600'"
                    >{{ shiftLabel(row) }}</span>
                </div>
            </div>

            <div class="mt-2 flex items-center gap-2 border-t border-neutral-100 pt-2">
                <button
                    type="button"
                    class="rounded-lg border border-neutral-200 px-2.5 py-1.5 text-neutral-700 hover:bg-neutral-50 disabled:text-neutral-300"
                    :disabled="history.length === 0"
                    @click="undo"
                >Отменить</button>

                <span class="text-[11px] text-neutral-400">Ctrl+Z — отменить последний перенос</span>
            </div>
        </div>

        <div
            v-if="tooltip"
            ref="tooltipElement"
            class="fixed z-50 max-h-[calc(100vh-16px)] max-w-[calc(100vw-16px)] overflow-y-auto break-words rounded-xl border border-neutral-200 bg-white p-3 shadow-lg"
            :class="tooltip.pinned ? '' : 'pointer-events-none'"
            :style="{ left: tooltip.x + 'px', top: tooltip.y + 'px', width: TOOLTIP_WIDTH + 'px' }"
        >
            <div class="flex items-center gap-2">
                <template v-if="tooltip.order.isPossible">
                    <span class="font-semibold text-neutral-900">Возможный заказ</span>
                </template>
                <template v-else>
                    <span class="font-semibold text-neutral-900">{{ tooltip.order.orderNumber }}</span>
                    <span class="text-neutral-400">{{ tooltip.order.orderYear }}</span>
                </template>
                <span
                    v-if="tooltip.order.managerName"
                    class="ml-auto truncate rounded-md px-1.5 py-0.5 text-[11px]"
                    :class="colorOf(tooltip.order)"
                >{{ tooltip.order.managerName }}</span>
            </div>

            <div class="mt-1 text-neutral-700">{{ tooltip.order.counterparty }}</div>
            <div v-if="tooltip.order.comment" class="mt-0.5 text-[12px] text-neutral-500">{{ tooltip.order.comment }}</div>

            <div class="mt-2 border-t border-neutral-100 pt-2 text-[12px] text-neutral-600">
                <div><template v-if="tooltip.order.item?.sku">{{ tooltip.order.item.sku }} · </template>{{ tooltip.order.item?.name }}</div>
                <div class="text-neutral-500">
                    {{ [tooltip.order.item?.characteristic, tooltip.order.item?.quantity + ' шт'].filter(Boolean).join(' · ') }}
                </div>
            </div>

            <dl class="mt-2 border-t border-neutral-100 pt-2 text-[12px]">
                <div v-if="tooltip.order.manualSchedule || tooltip.order.manualReadyAt" class="mb-1 font-medium text-blue-700">Ручные даты</div>
                <div v-if="tooltip.order.isClosed" class="mb-1 font-medium text-neutral-800">{{ closedLabel(tooltip.order) }}</div>
                <div class="flex justify-between gap-2">
                    <dt class="text-neutral-500">Пошив</dt>
                    <dd class="text-neutral-800">
                        {{ shortMoment(tooltip.order.sewingStartAt) }} — {{ shortMoment(tooltip.order.sewingEndAt) }}
                    </dd>
                </div>
                <div v-if="tooltip.order.manualReadyAt || tooltip.order.readyAt" class="flex justify-between gap-2">
                    <dt class="text-neutral-500">Готовность</dt>
                    <dd :class="tooltip.order.manualReadyAt ? 'font-medium text-blue-700' : isLate(tooltip.order) ? 'font-semibold text-red-600' : 'text-neutral-800'">
                        {{ shortMoment(tooltip.order.manualReadyAt ?? tooltip.order.readyAt) }}
                    </dd>
                </div>
                <div v-if="tooltip.order.desiredReadyAt" class="flex justify-between gap-2">
                    <dt class="text-neutral-500">Желаемый срок</dt>
                    <dd class="text-neutral-800">{{ shortDateOf(tooltip.order.desiredReadyAt) }}</dd>
                </div>
            </dl>
        </div>

        <div
            v-if="menu"
            class="fixed z-50 overflow-hidden rounded-xl border border-neutral-200 bg-white py-1 shadow-lg"
            :style="{ left: menu.x + 'px', top: menu.y + 'px', width: MENU_WIDTH + 'px' }"
            @click.stop
            @contextmenu.prevent.stop
        >
            <div class="px-3 py-1.5 text-[11px] text-neutral-400">{{ menu.order.orderNumber ?? 'Возможный заказ' }}</div>

            <template v-if="menu.order.isClosed">
                <button
                    type="button"
                    disabled
                    class="block w-full cursor-default px-3 py-1.5 text-left text-neutral-300"
                >Открыть карточку</button>
            </template>

            <button
                v-else-if="isPlanning && canClose(menu.order)"
                type="button"
                class="block w-full px-3 py-1.5 text-left text-neutral-800 hover:bg-neutral-50"
                @click="openClosing(menu.order)"
            >Заказ исполнен…</button>
            <div
                v-else
                class="px-3 py-1.5 text-neutral-300"
                :title="menu.order.isInternal
                    ? 'Закрывается вместе со своим пошивным заказом'
                    : 'Закрыть заказ можно в режиме планирования'"
            >Заказ исполнен…</div>

            <template v-if="! menu.order.isClosed && refreshState(menu.order) !== null">
                <button
                    v-if="refreshState(menu.order) === 'ready'"
                    type="button"
                    class="block w-full px-3 py-1.5 text-left text-neutral-800 hover:bg-neutral-50"
                    @click="refreshOrder(menu.order)"
                >Обновить заказ из 1С</button>
                <div
                    v-else
                    class="px-3 py-1.5 text-neutral-300"
                    :title="refreshState(menu.order)"
                >Обновить заказ из 1С</div>
            </template>

            <button v-if="! variant && ! menu.order.isClosed && ! menu.order.isPossible && menu.order.workshopSectionId !== distributionSectionId && isPlanning"
                type="button" class="block w-full px-3 py-1.5 text-left text-neutral-800 hover:bg-neutral-50"
                :disabled="isSaving || refreshingId !== null" @click="openManualSchedule(menu.order)">Ручные даты…</button>

            <button
                v-for="action in menu.order.isClosed ? [] : MENU_ACTIONS"
                :key="action"
                type="button"
                disabled
                class="block w-full cursor-default px-3 py-1.5 text-left text-neutral-300"
            >{{ action }}</button>
        </div>

        <CloseOrderDialog
            v-if="closing"
            :order="closing"
            @confirm="closeOrder"
            @cancel="closing = null"
        />
        <ManualScheduleDialog v-if="manualEditing" :order="manualEditing" :now="timeline.now" :submit="applyManualSchedule" @cancel="manualEditing = null" />
    </div>
</template>

<style scoped>
/* Стык пошива и хвоста на составном столбике — пунктиром. */
.border-l-dashed {
    border-left-style: dashed;
}

.hatched {
    background-image: repeating-linear-gradient(
        45deg,
        rgb(0 0 0 / 0.16) 0 2px,
        transparent 2px 7px
    );
}

.shifted {
    border-style: dashed;
    opacity: 0.7;
}

/* Несохранённые правки на основной диаграмме: готовность раньше — зелёные
   полосы, позже — красные; цвет менеджера под полосами остаётся. */
.hatched-early {
    background-image: repeating-linear-gradient(
        45deg,
        rgb(0 200 0 / 0.9) 0 1px,
        transparent 1px 6px
    );
}

.hatched-late {
    background-image: repeating-linear-gradient(
        45deg,
        rgb(255 0 0 / 0.9) 0 1px,
        transparent 1px 6px
    );
}

/* Возможный заказ на диаграмме: красная рамка и тонкая красная штриховка крест-накрест. */
.possible-bar {
    border: 2px solid rgb(239 68 68);
    background-image:
        repeating-linear-gradient(45deg, rgb(239 68 68 / 0.6) 0 1px, transparent 1px 7px),
        repeating-linear-gradient(-45deg, rgb(239 68 68 / 0.6) 0 1px, transparent 1px 7px);
}

/* Карточка возможного заказа в правой колонке. */
.possible {
    border-style: dashed;
    opacity: 0.6;
}

/*
 * Куда делся заказ.
 *
 * Столбик, только что вставший в очередь, мигает синей рамкой; карточка,
 * вернувшаяся в «Распределение» — отменили перенос или бросили мимо строки, —
 * прилетает слева. Без этого заказ просто исчезает из колонки, и понять, что с
 * ним стало, нельзя.
 */
@keyframes blink {
    0%, 100% { box-shadow: 0 0 0 0 rgba(37, 99, 235, 0); }
    50% { box-shadow: 0 0 0 3px rgba(37, 99, 235, 0.65); }
}

.blink {
    animation: blink 0.7s ease-in-out 3;
}

@keyframes come-back {
    0% { transform: translateX(-56px); opacity: 0; }
    65% { transform: translateX(5px); opacity: 1; }
    100% { transform: translateX(0); }
}

.came-back {
    animation: come-back 0.45s ease-out, blink 0.7s ease-in-out 2 0.45s;
}

/* Анимация — подсказка, а не смысл: кому она мешает, тот видит результат и так. */
@media (prefers-reduced-motion: reduce) {
    .blink,
    .came-back {
        animation: none;
    }
}
</style>
