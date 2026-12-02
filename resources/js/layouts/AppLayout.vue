<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import LogoutDialog from '../components/LogoutDialog.vue';
import MessageDialog from '../components/MessageDialog.vue';
import OrderCardDialog from '../components/OrderCardDialog.vue';
import { orderReloadResult, requestOrderReload } from '../support/orderReload';
import {
    bannerShown,
    canSave,
    isSaving,
    changedLabel,
    dismissFailure,
    hasUnsavedChanges,
    isBusyByOther,
    isPlanning,
    planningFailure,
    planningSession,
    saveBlockedReason,
    savePlan,
    startPlanning,
    startPolling,
    startedLabel,
    stopPlanning,
    stopPolling,
    syncPlanning
} from '../support/planning';

const page = usePage();

const user = computed(() => page.props.auth?.user ?? null);

// Режим планирования — только у начальника производства и директора. Менеджер
// двигает заказы у себя в браузере, действующего плана это не касается.
const canPlan = computed(() => user.value?.isPlanner === true);
const reloadingOrders = ref(false);
const showingOrderCard = ref(false);

async function reloadOrders() {
    if (reloadingOrders.value || isPlanning.value || isBusyByOther.value) return;
    reloadingOrders.value = true;
    orderReloadResult.value = null;
    try {
        const payload = await requestOrderReload(document.querySelector('meta[name="csrf-token"]')?.content ?? '');
        orderReloadResult.value = payload.result;
        router.visit(payload.url, { preserveState: false });
    } catch (error) {
        orderReloadResult.value = { title: 'Результат обновления не получен', text: error.message, tone: 'error' };
    } finally {
        reloadingOrders.value = false;
    }
}

// Кто планирует, знает сервер, и знание это приходит с каждым ответом: режим
// мог занять другой, пока вкладка была открыта.
syncPlanning(page.props.planning);
watch(() => page.props.planning, (state) => syncPlanning(state));

onMounted(startPolling);
onBeforeUnmount(stopPolling);

/** Подсветка пункта меню: экранов стало больше одного. */
function menuClass(href) {
    return usePage().url.startsWith(href)
        ? 'rounded-lg bg-neutral-100 px-3 py-1.5 font-semibold text-neutral-900'
        : 'rounded-lg px-3 py-1.5 font-medium text-neutral-600 hover:bg-neutral-100';
}

// Выход отпускает режим планирования без сохранения — несохранённые правки
// пропадут, поэтому сначала спрашиваем (решение пользователя 2026-10-03).
const askingLogout = ref(false);

function logout() {
    if (hasUnsavedChanges.value) {
        askingLogout.value = true;

        return;
    }

    router.post('/logout');
}

function confirmLogout() {
    askingLogout.value = false;
    router.post('/logout');
}

// Заказы плана, изменённые в 1С: окно при входе НПР, пока заказ не обновлён
// (решение пользователя 2026-09-30). «Понятно» прячет его до следующего входа.
const oneCChanges = computed(() => page.component === 'BasePlan' || page.props.flash?.reviewNotice ? null : (page.props.oneCChanges ?? null));

function acknowledgeOneCChanges() {
    router.post('/orders/onec-changes/seen', {}, { preserveScroll: true, preserveState: true });
}

// Итог загрузки заказов при входе (решение пользователя 2026-10-05): сбой 1С
// и «есть заказы на разбор». Показываются после окна «Заказы изменены в 1С» —
// те касаются уже действующего плана. Следим за объектом flash целиком: он
// новый на каждом ответе и прежний при частичной перезагрузке.
const loginMessages = ref([]);

watch(() => page.props.flash, (flash) => {
    const found = [];

    if (flash?.orderReload) found.push(flash.orderReload);

    if (flash?.loadError) {
        found.push({
            title: 'Заказы из 1С не загружены',
            text: `${flash.loadError}
Открыто то, что уже было загружено: план может быть неактуален.`
        });
    }

    if (flash?.reviewNotice) {
        found.push({
            title: 'Есть заказы на разбор',
            text: 'Остались заказы, требующие разбора. Открыт экран разбора заказов. Без их разбора план обновлён не будет.'
        });
    }

    if (found.length) {
        loginMessages.value = found;
    }
}, { immediate: true });
</script>

<template>
    <div class="min-h-screen bg-[#f6f7f9] text-[13px] text-neutral-800 antialiased">
        <header class="sticky top-0 z-30 flex h-14 items-center gap-6 border-b border-neutral-200 bg-white px-5">
            <Link href="/basePlan" class="flex items-center gap-2 text-[15px] font-semibold text-neutral-900">
                <span class="flex h-6 w-6 items-center justify-center rounded-md bg-blue-600 text-[11px] font-bold text-white">П</span>
                План производства
            </Link>

            <nav class="flex items-center gap-1">
                <Link href="/basePlan" :class="menuClass('/basePlan')">Диаграмма</Link>
                <Link href="/plan/history" :class="menuClass('/plan/history')">История согласований</Link>
                <Link
                    v-if="canPlan"
                    href="/orders/review"
                    :class="menuClass('/orders/review')"
                >Заказы на разбор</Link>
                <Link
                    v-if="canPlan"
                    href="/sections/productivity"
                    :class="menuClass('/sections/productivity')"
                >Производительность участков</Link>
                <Link
                    v-if="user?.isDirector"
                    href="/sections/adjustments"
                    :class="menuClass('/sections/adjustments')"
                >Поправки директора</Link>
                <Link
                    v-if="canPlan"
                    href="/seamstresses"
                    :class="menuClass('/seamstresses')"
                >Швеи</Link>
                <Link
                    v-if="canPlan"
                    href="/timesheet"
                    :class="menuClass('/timesheet')"
                >Табель</Link>
            </nav>

            <div class="ml-auto flex items-center gap-2">
                <button v-if="canPlan" type="button"
                    class="shrink-0 rounded-lg border border-blue-200 px-3 py-2 font-medium text-blue-700 hover:bg-blue-50"
                    @click="showingOrderCard = true">Карточка заказа</button>
                <button
                    v-if="canPlan"
                    type="button"
                    class="shrink-0 rounded-lg border border-blue-200 px-3 py-2 font-medium text-blue-700 hover:bg-blue-50 disabled:cursor-default disabled:border-neutral-200 disabled:text-neutral-400 disabled:hover:bg-transparent"
                    :disabled="reloadingOrders || isPlanning || isBusyByOther"
                    :title="isPlanning || isBusyByOther ? 'Завершите планирование перед обновлением заказов' : 'Перечитать активные заказы и загрузить новые из 1С'"
                    @click="reloadOrders"
                >{{ reloadingOrders ? 'Читаем 1С…' : 'Перезагрузить заказы' }}</button>
                <template v-if="isPlanning && canPlan">
                    <!-- Подсказка на обёртке: у выключенной кнопки браузеры её не всегда показывают. -->
                    <span :title="saveBlockedReason">
                        <button
                            type="button"
                            class="rounded-lg border px-3 py-2 font-medium"
                            :class="canSave
                                ? 'border-blue-200 text-blue-700 hover:bg-blue-50'
                                : 'cursor-default border-neutral-200 text-neutral-300'"
                            :disabled="! canSave"
                            @click="savePlan"
                        >{{ isSaving ? 'Записываем в 1С…' : 'Сохранить' }}</button>
                    </span>

                    <button
                        type="button"
                        class="rounded-lg border px-3 py-2 font-medium"
                        :class="hasUnsavedChanges ? 'border-red-200 text-red-600 hover:bg-red-50' : 'border-emerald-200 text-emerald-700 hover:bg-emerald-50'"
                        :disabled="isSaving"
                        @click="stopPlanning(hasUnsavedChanges ? 'cancelled' : 'saved')"
                    >{{ hasUnsavedChanges ? 'Выйти без сохранения' : 'Выйти' }}</button>
                </template>

                <button
                    v-if="canPlan"
                    type="button"
                    class="flex items-center gap-2 rounded-lg px-3.5 py-2 font-medium text-white"
                    :class="isBusyByOther || isPlanning
                        ? 'cursor-default bg-neutral-300'
                        : 'bg-blue-600 hover:bg-blue-700'"
                    :disabled="isBusyByOther || isPlanning || reloadingOrders"
                    :title="isBusyByOther
                        ? `Планирует ${planningSession.userName} с ${planningSession.startedAt}`
                        : ''"
                    @click="startPlanning"
                >
                    Планирование
                    <span v-if="isPlanning" class="h-2 w-2 rounded-full bg-emerald-300"></span>
                </button>

                <span v-else-if="user" class="rounded-lg bg-neutral-100 px-3 py-2 text-neutral-500">
                    Просмотр и разбор вариантов
                </span>

                <div v-if="user" class="ml-1 flex items-center gap-2">
                    <span class="flex h-7 w-7 items-center justify-center rounded-full bg-blue-50 text-[11px] font-semibold text-blue-700">
                        {{ user.initials }}
                    </span>

                    <span class="flex flex-col leading-tight">
                        <span class="font-medium text-neutral-800">{{ user.name }}</span>
                        <span class="text-[11px] text-neutral-400">{{ user.role }}</span>
                    </span>

                    <button
                        type="button"
                        class="ml-1 rounded-lg border border-neutral-200 px-2 py-1.5 text-neutral-500 hover:bg-neutral-50"
                        @click="logout"
                    >Выйти</button>
                </div>
            </div>
        </header>

        <div
            v-if="bannerShown"
            class="sticky top-14 z-20 flex h-9 items-center gap-2 border-b border-amber-200 bg-amber-50 px-5 text-amber-900"
        >
            <!-- Про неактуальность — только остальным: у планирующего данные свои. -->
            <span v-if="isPlanning" class="font-semibold">Режим планирования.</span>

            <template v-else>
                <span class="font-semibold">Идёт планирование.</span>
                <span class="text-amber-800">Данные могут быть неактуальны, изменения плана недоступны</span>
            </template>

            <span v-if="isPlanning" class="ml-auto text-amber-700">
                Начато в {{ startedLabel }} · {{ changedLabel }}
            </span>

            <!-- Планирует не я: блокировка не безымянная, видно, к кому идти. -->
            <span v-else class="ml-auto text-amber-700">
                {{ planningSession.userName }}, с {{ startedLabel }}
            </span>
        </div>

        <MessageDialog
            v-if="orderReloadResult"
            :title="orderReloadResult.title"
            :text="orderReloadResult.text"
            :tone="orderReloadResult.tone"
            :auto-close="false"
            @close="orderReloadResult = null"
        />

        <MessageDialog
            v-else-if="planningFailure && ! oneCChanges"
            title="Режим планирования"
            :text="planningFailure"
            @close="dismissFailure"
        />

        <MessageDialog
            v-else-if="loginMessages.length && ! oneCChanges"
            :key="loginMessages[0].title"
            :title="loginMessages[0].title"
            :text="loginMessages[0].text"
            :tone="loginMessages[0].tone ?? 'error'"
            :auto-close="false"
            @close="loginMessages.shift()"
        />

        <LogoutDialog v-if="askingLogout" @confirm="confirmLogout" @cancel="askingLogout = false" />
        <OrderCardDialog v-if="showingOrderCard" @close="showingOrderCard = false" />

        <div
            v-if="oneCChanges && ! orderReloadResult"
            class="fixed inset-0 z-50 flex items-center justify-center bg-neutral-900/30 px-4"
        >
            <div class="max-h-[80vh] w-[560px] overflow-y-auto rounded-xl bg-white p-5 shadow-xl">
                <h2 class="text-[15px] font-semibold text-neutral-900">Запланированные заказы изменены в 1С</h2>

                <p class="mt-1 text-neutral-600">
                    В плане они стоят по старым данным. Обновите их в режиме планирования —
                    правый клик по заказу, «Обновить заказ из 1С» — и сохраните план.
                </p>

                <div
                    v-for="order in oneCChanges"
                    :key="order.id"
                    class="mt-3 rounded-lg border border-neutral-200 px-3 py-2"
                >
                    <div class="flex items-baseline gap-2">
                        <span class="font-semibold text-neutral-900">{{ order.key }}</span>
                        <span class="truncate text-neutral-600">{{ order.counterparty }}</span>
                        <span class="ml-auto whitespace-nowrap text-neutral-400">{{ order.changedAt }}</span>
                    </div>

                    <div v-for="line in order.lines" :key="line" class="text-neutral-700">{{ line }}</div>
                </div>

                <div class="mt-4 flex justify-end">
                    <button
                        type="button"
                        class="rounded-lg bg-blue-600 px-3.5 py-2 font-medium text-white hover:bg-blue-700"
                        @click="acknowledgeOneCChanges"
                    >Понятно</button>
                </div>
            </div>
        </div>

        <div v-if="page.props.planOutdated && (page.component !== 'BasePlan' || ! canPlan)" class="border-b border-amber-200 bg-amber-50 px-5 py-2 text-amber-900">
            План неактуален: есть непринятые изменения заказов из 1С.
            <Link v-if="canPlan" href="/basePlan" class="font-semibold underline">Посмотреть расхождения</Link>
        </div>

        <main>
            <slot />
        </main>
    </div>
</template>
