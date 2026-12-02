<script setup>
import { computed, reactive, ref } from 'vue';
import { Link, router } from '@inertiajs/vue3';
import { shortDateOf } from '../support/timeline';
import { isBusyByOther } from '../support/planning';
import AppLayout from '../layouts/AppLayout.vue';
import MessageDialog from '../components/MessageDialog.vue';
import { useServerMessages } from '../support/serverMessages';

defineOptions({ layout: AppLayout });

const props = defineProps({
    waiting: {
        type: Array,
        required: true
    },
    stale: {
        type: Array,
        required: true
    },
    broken: {
        type: Array,
        required: true
    },
    archived: {
        type: Array,
        required: true
    },
    staleMonths: {
        type: Number,
        required: true
    },
    changedInOneC: {
        type: Array,
        required: true
    },
    canFinish: {
        type: Boolean,
        required: true
    }
});

/**
 * Месяцы по-русски: «3 месяцев» в заголовке читается как ошибка, а заголовок
 * здесь — единственное объяснение, почему заказ попал в список.
 */
const staleLabel = computed(() => {
    const count = props.staleMonths;
    const last = count % 10;
    const teen = count % 100 >= 11 && count % 100 <= 14;

    if (! teen && last === 1) {
        return `${count} месяца`;
    }

    return `${count} месяцев`;
});

const counted = computed(() => props.waiting.length + props.broken.length + props.changedInOneC.length);

function date(value) {
    return value ? shortDateOf(value) : '—';
}

// Заказ, по которому сейчас идёт запрос: кнопка гаснет, чтобы двойной щелчок
// не отправил то же решение дважды.
const busy = ref(null);

/**
 * Убрать заказ из работы или вернуть обратно.
 *
 * Ответ — редирект на этот же экран, поэтому списки перечитываются сами:
 * заказ переезжает из своего раздела в «Архив» и обратно.
 */
const finishing = ref(false);

/**
 * Конец разбора: план пересобирается и становится действующим.
 *
 * При успехе сервер уводит на диаграмму — там и видно, куда встали новые
 * заказы. Отказ билдера возвращается сюда же сообщением.
 */
function finish() {
    finishing.value = true;

    router.post('/orders/review/finish', {}, {
        onFinish: () => {
            finishing.value = false;
        }
    });
}

/**
 * Разовая стоимость пошива за единицу и количество — только для этого заказа.
 * Количество заполнено из 1С, НПР исправляет при необходимости.
 */
const oneTime = reactive({});

function oneTimeOf(order) {
    oneTime[order.id] ??= { sewingCost: '', quantity: order.oneTimeCost.quantity || '' };

    return oneTime[order.id];
}

function saveOneTimeCost(order) {
    const values = oneTimeOf(order);

    busy.value = order.id;

    router.post(`/orders/${order.id}/one-time-cost`, {
        sewing_cost: values.sewingCost,
        quantity: values.quantity
    }, {
        preserveScroll: true,
        onFinish: () => {
            busy.value = null;
        }
    });
}

/**
 * Цена пошива, которую не определили файлы цен: по артикулу и файлу
 * (`costs.common.КУР319`, `costs.amz.КУР319`).
 */
const checkedCosts = reactive({});

function checkedCostsOf(order) {
    if (!checkedCosts[order.id]) {
        checkedCosts[order.id] = {};

        for (const row of order.sewingCostCheck) {
            checkedCosts[order.id][row.table] ??= {};
            checkedCosts[order.id][row.table][row.sku] = '';
        }
    }

    return checkedCosts[order.id];
}

function saveSewingCost(order) {
    busy.value = order.id;

    router.post(`/orders/${order.id}/sewing-cost`, {
        costs: checkedCostsOf(order)
    }, {
        preserveScroll: true,
        onFinish: () => {
            busy.value = null;
        }
    });
}

// Ошибки и успехи — в окно сообщения (решение пользователя 2026-10-05).
// Ошибка цены пошива бывает общей либо по полю артикула (`costs.common.КУР319`).
const { error: serverError, success: serverSuccess } = useServerMessages({
    finish: 'План не собран',
    productivity: 'План не собран',
    planning: 'План не собран',
    refresh: 'Заказ не перечитан',
    oneTimeCost: 'Стоимость пошива не сохранена',
    sewing_cost: 'Стоимость пошива не сохранена',
    quantity: 'Стоимость пошива не сохранена',
    sewingCost: 'Цена не сохранена',
    'costs*': 'Цена не сохранена'
});

function decide(order, action) {
    busy.value = order.id;

    router.post(`/orders/${order.id}/${action}`, {}, {
        preserveScroll: true,
        onFinish: () => {
            busy.value = null;
        }
    });
}
</script>

<template>
    <div class="mx-auto min-w-0 w-full max-w-[1400px] px-6 py-6">
        <header class="flex flex-wrap items-center gap-3">
            <h1 class="text-[17px] font-semibold text-neutral-900">Заказы на разбор</h1>

            <span
                v-if="canFinish"
                class="rounded-lg bg-emerald-50 px-2.5 py-1 font-medium text-emerald-800"
            >Разбирать нечего — заказы можно вносить в план</span>

            <span
                v-else
                class="rounded-lg bg-amber-50 px-2.5 py-1 font-medium text-amber-900"
            >Ждут решения: {{ counted }} — пока они не разобраны, план не пересобрать</span>

            <button
                type="button"
                class="ml-auto rounded-lg px-3.5 py-2 font-medium text-white"
                :class="canFinish && ! finishing && ! isBusyByOther
                    ? 'bg-blue-600 hover:bg-blue-700'
                    : 'cursor-default bg-neutral-300'"
                :disabled="! canFinish || finishing || isBusyByOther"
                @click="finish"
            >Внести заказы в план</button>
        </header>

        <section
            v-if="changedInOneC.length"
            class="mt-3 min-w-0 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-amber-900 [overflow-wrap:anywhere]"
        >
            <h2 class="font-semibold">Изменены в 1С — ждут обновления: {{ changedInOneC.length }}</h2>
            <p class="mt-1">
                Эти заказы уже есть в действующем плане. Их изменения показаны отдельно от причин разбора ниже.
                Откройте список обновления в плане, нажмите «Обновить» у нужных заказов, затем «Сохранить план».
                После обновления всех изменённых заказов вернитесь сюда, чтобы внести новые заказы в план.
            </p>
            <Link href="/basePlan" class="mt-3 inline-block rounded-lg bg-blue-600 px-3.5 py-2 font-semibold text-white hover:bg-blue-700">
                Открыть список обновления в плане
            </Link>
            <ul class="mt-3 divide-y divide-amber-200 rounded-lg border border-amber-200 bg-white">
                <li v-for="order in changedInOneC" :key="order.key" class="min-w-0 px-3 py-2">
                    <div class="flex flex-wrap gap-x-2">
                        <span class="font-semibold">{{ order.key }}</span>
                        <span v-if="order.counterparty">{{ order.counterparty }}</span>
                    </div>
                </li>
            </ul>
        </section>

        <MessageDialog
            v-if="serverError"
            :title="serverError.title"
            :text="serverError.text"
            :items="serverError.items"
            @close="serverError = null"
        >
            <Link
                v-if="serverError.key === 'productivity'"
                href="/sections/productivity"
                class="mt-2 inline-block font-semibold text-blue-700 underline underline-offset-2 hover:text-blue-900"
            >Открыть «Производительность участков»</Link>
        </MessageDialog>

        <MessageDialog
            v-else-if="serverSuccess"
            tone="success"
            title="Готово"
            :text="serverSuccess"
            @close="serverSuccess = null"
        />

        <p class="mt-2 max-w-[900px] text-neutral-600">
            Заказы последнего прихода из 1С не видит никто, пока начальник производства их не разобрал:
            в действующем плане их нет, а собрать план заново нельзя, пока хоть у одного заказа
            осталась причина разбора.
        </p>

        <section class="mt-6">
            <h2 class="flex items-center gap-2 font-semibold text-neutral-900">
                Ждут разбора
                <span class="text-neutral-400">{{ waiting.length }}</span>
            </h2>

            <div v-if="waiting.length === 0" class="mt-2 rounded-xl border border-neutral-200 bg-white px-4 py-5 text-neutral-500">
                Заказов с причинами разбора нет.
            </div>

            <div v-else class="mt-2 overflow-x-auto rounded-xl border border-neutral-200 bg-white">
                <table class="w-full border-collapse">
                    <thead>
                        <tr class="border-b border-neutral-200 text-left text-[11px] tracking-wide text-neutral-400 uppercase">
                            <th class="px-4 py-2 font-semibold">Заказ</th>
                            <th class="px-4 py-2 font-semibold">Контрагент</th>
                            <th class="px-4 py-2 font-semibold">Менеджер</th>
                            <th class="px-4 py-2 font-semibold">Участок</th>
                            <th class="px-4 py-2 font-semibold whitespace-nowrap">Создан в 1С</th>
                            <th class="px-4 py-2 font-semibold whitespace-nowrap">Желаемый срок</th>
                            <th class="px-4 py-2 font-semibold">Почему ждёт</th>
                            <th class="px-4 py-2"></th>
                        </tr>
                    </thead>

                    <tbody>
                        <tr
                            v-for="order in waiting"
                            :key="order.id"
                            class="border-b border-neutral-100 last:border-b-0"
                        >
                            <td class="px-4 py-2.5 align-top whitespace-nowrap">
                                <span class="font-semibold text-neutral-900">{{ order.orderNumber }}</span>
                                <span class="ml-1 text-neutral-400">{{ order.orderYear }}</span>
                                <!-- w-0 + min-w-full: название не раздвигает колонку, а занимает её ширину и обрезается -->
                                <div v-if="order.productName" class="w-0 min-w-full truncate text-neutral-600">{{ order.productName }}</div>
                            </td>
                            <td class="px-4 py-2.5 align-top text-neutral-800">{{ order.counterparty }}</td>
                            <td class="px-4 py-2.5 align-top" :class="order.managerName ? 'text-neutral-800' : 'text-red-600'">
                                {{ order.managerName ?? 'не назначен' }}
                            </td>
                            <td class="px-4 py-2.5 align-top text-neutral-600">
                                {{ order.workshopName }} · {{ order.sectionName }}
                            </td>
                            <td class="px-4 py-2.5 align-top whitespace-nowrap text-neutral-600">
                                {{ date(order.approvedByManagerAt) }}
                            </td>
                            <td class="px-4 py-2.5 align-top whitespace-nowrap text-neutral-600">
                                {{ date(order.desiredReadyAt) }}
                            </td>
                            <td class="px-4 py-2.5 align-top">
                                <span
                                    v-for="reason in order.reasons"
                                    :key="reason.code"
                                    class="mr-1.5 mb-1 inline-block rounded-md bg-amber-50 px-2 py-0.5 text-amber-900"
                                >{{ reason.label }}<span v-if="reason.details" class="mt-0.5 block whitespace-pre-line font-normal">{{ reason.details }}</span></span>

                                <form
                                    v-if="order.oneTimeCost"
                                    class="mt-1.5 flex flex-wrap items-center gap-2 text-neutral-700"
                                    @submit.prevent="saveOneTimeCost(order)"
                                >
                                    <label class="flex items-center gap-1.5">
                                        Стоимость пошива за ед., ₽
                                        <input
                                            v-model="oneTimeOf(order).sewingCost"
                                            type="number"
                                            min="0.01"
                                            step="0.01"
                                            required
                                            class="w-24 rounded-md border border-neutral-300 px-2 py-1"
                                        >
                                    </label>

                                    <label class="flex items-center gap-1.5">
                                        Количество
                                        <input
                                            v-model="oneTimeOf(order).quantity"
                                            type="number"
                                            min="1"
                                            step="1"
                                            required
                                            class="w-20 rounded-md border border-neutral-300 px-2 py-1"
                                        >
                                    </label>

                                    <button
                                        type="submit"
                                        class="rounded-lg bg-blue-600 px-2.5 py-1 font-medium text-white hover:bg-blue-700 disabled:bg-neutral-300"
                                        :disabled="busy === order.id"
                                    >Сохранить</button>
                                </form>

                                <form
                                    v-if="order.sewingCostCheck"
                                    class="mt-1.5 text-neutral-700"
                                    @submit.prevent="saveSewingCost(order)"
                                >
                                    <div
                                        v-for="row in order.sewingCostCheck"
                                        :key="row.table + row.sku"
                                        class="mb-1.5"
                                    >
                                        <div class="flex flex-wrap items-center gap-2">
                                            <span class="font-semibold text-neutral-900">{{ row.sku }}</span>
                                            <span class="text-neutral-500">{{ row.tableLabel }}</span>

                                            <label class="flex items-center gap-1.5">
                                                Цена за ед., ₽
                                                <input
                                                    v-model="checkedCostsOf(order)[row.table][row.sku]"
                                                    type="number"
                                                    min="0.01"
                                                    step="0.01"
                                                    required
                                                    class="w-24 rounded-md border border-neutral-300 px-2 py-1"
                                                >
                                            </label>
                                        </div>

                                        <div v-if="row.variants.length === 0" class="text-neutral-500">
                                            В файле не найден
                                        </div>
                                        <ul v-else class="list-disc pl-5 text-neutral-500">
                                            <li v-for="variant in row.variants" :key="variant">{{ variant }}</li>
                                        </ul>
                                    </div>

                                    <button
                                        type="submit"
                                        class="rounded-lg bg-blue-600 px-2.5 py-1 font-medium text-white hover:bg-blue-700 disabled:bg-neutral-300"
                                        :disabled="busy === order.id"
                                    >Сохранить цену</button>
                                </form>
                            </td>
                            <td class="px-4 py-2.5 align-top text-right whitespace-nowrap">
                                <button
                                    type="button"
                                    class="mr-1.5 rounded-lg border border-neutral-200 px-2.5 py-1.5 font-medium text-neutral-700 hover:bg-neutral-50 disabled:text-neutral-300"
                                    :disabled="busy === order.id"
                                    @click="decide(order, 'refresh')"
                                >Перечитать из 1С</button>

                                <button
                                    type="button"
                                    class="rounded-lg border border-neutral-200 px-2.5 py-1.5 font-medium text-neutral-700 hover:bg-neutral-50 disabled:text-neutral-300"
                                    :disabled="busy === order.id"
                                    @click="decide(order, 'archive')"
                                >Убрать из работы</button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section v-if="broken.length" class="mt-6">
            <h2 class="flex items-center gap-2 font-semibold text-neutral-900">
                Сбой импорта
                <span class="text-neutral-400">{{ broken.length }}</span>
            </h2>

            <p class="mt-1 text-neutral-600">
                Ни позиций, ни причины разбора — считать по такому заказу нечего. Это не решение
                начальника производства, а поломка: заказ нужно перечитать из 1С.
            </p>

            <ul class="mt-2 rounded-xl border border-red-200 bg-red-50/60">
                <li
                    v-for="order in broken"
                    :key="order.id"
                    class="flex items-center gap-3 border-b border-red-100 px-4 py-2.5 last:border-b-0"
                >
                    <span class="font-semibold text-neutral-900">{{ order.orderNumber }}</span>
                    <span class="text-neutral-400">{{ order.orderYear }}</span>
                    <span class="truncate text-neutral-700">{{ order.counterparty }}</span>
                    <span class="ml-auto whitespace-nowrap text-neutral-500">
                        создан {{ date(order.approvedByManagerAt) }}
                    </span>

                    <button
                        type="button"
                        class="rounded-lg border border-red-200 bg-white px-2.5 py-1.5 font-medium whitespace-nowrap text-neutral-700 hover:bg-red-50 disabled:text-neutral-300"
                        :disabled="busy === order.id"
                        @click="decide(order, 'refresh')"
                    >Перечитать из 1С</button>

                    <button
                        type="button"
                        class="rounded-lg border border-red-200 bg-white px-2.5 py-1.5 font-medium whitespace-nowrap text-neutral-700 hover:bg-red-50 disabled:text-neutral-300"
                        :disabled="busy === order.id"
                        @click="decide(order, 'archive')"
                    >Убрать из работы</button>
                </li>
            </ul>
        </section>

        <section class="mt-6">
            <h2 class="flex items-center gap-2 font-semibold text-neutral-900">
                Старые незакрытые заказы
                <span class="text-neutral-400">{{ stale.length }}</span>
            </h2>

            <p class="mt-1 text-neutral-600">
                Не закрыты в 1С дольше {{ staleLabel }}. Эти заказы находятся в работе и попадут в план наравне с новыми.
                Если они ещё актуальны, ничего делать не нужно. Если заказ больше не нужен, нажмите «Убрать из работы».
            </p>

            <div v-if="stale.length === 0" class="mt-2 rounded-xl border border-neutral-200 bg-white px-4 py-5 text-neutral-500">
                Старых незакрытых заказов нет.
            </div>

            <ul v-else class="mt-2 rounded-xl border border-neutral-200 bg-white">
                <li
                    v-for="order in stale"
                    :key="order.id"
                    class="flex items-center gap-3 border-b border-neutral-100 px-4 py-2.5 last:border-b-0"
                >
                    <span class="font-semibold text-neutral-900">{{ order.orderNumber }}</span>
                    <span class="text-neutral-400">{{ order.orderYear }}</span>
                    <span class="truncate text-neutral-700">{{ order.counterparty }}</span>
                    <span class="truncate text-neutral-500">{{ order.workshopName }} · {{ order.sectionName }}</span>
                    <span class="ml-auto whitespace-nowrap text-neutral-500">
                        создан {{ date(order.approvedByManagerAt) }}
                    </span>

                    <button
                        type="button"
                        class="rounded-lg border border-neutral-200 px-2.5 py-1.5 font-medium whitespace-nowrap text-neutral-700 hover:bg-neutral-50 disabled:text-neutral-300"
                        :disabled="busy === order.id"
                        @click="decide(order, 'archive')"
                    >Убрать из работы</button>
                </li>
            </ul>
        </section>

        <section v-if="archived.length" class="mt-6">
            <h2 class="flex items-center gap-2 font-semibold text-neutral-900">
                Архив
                <span class="text-neutral-400">{{ archived.length }}</span>
            </h2>

            <p class="mt-1 text-neutral-600">
                Эти заказы убраны из работы: в план они не попадают и импорт их больше не трогает.
            </p>

            <ul class="mt-2 rounded-xl border border-neutral-200 bg-white text-neutral-600">
                <li
                    v-for="order in archived"
                    :key="order.id"
                    class="flex items-center gap-3 border-b border-neutral-100 px-4 py-2.5 last:border-b-0"
                >
                    <span class="font-semibold text-neutral-700">{{ order.orderNumber }}</span>
                    <span class="text-neutral-400">{{ order.orderYear }}</span>
                    <span class="truncate">{{ order.counterparty }}</span>
                    <span class="ml-auto whitespace-nowrap text-neutral-500">
                        убрал {{ order.archivedByName ?? '—' }}, {{ date(order.archivedAt) }}
                    </span>

                    <button
                        type="button"
                        class="rounded-lg border border-neutral-200 px-2.5 py-1.5 font-medium whitespace-nowrap text-neutral-700 hover:bg-neutral-50 disabled:text-neutral-300"
                        :disabled="busy === order.id"
                        @click="decide(order, 'return')"
                    >Вернуть в работу</button>
                </li>
            </ul>
        </section>
    </div>
</template>
