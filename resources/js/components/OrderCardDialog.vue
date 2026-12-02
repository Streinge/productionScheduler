<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import MessageDialog from './MessageDialog.vue';
import { requestOrderCard } from '../support/orderCard';

const emit = defineEmits(['close']);
const number = ref('');
const year = ref(new Date().getFullYear());
const numberInput = ref(null);
const loading = ref(false);
const searched = ref(false);
const orders = ref([]);
const readAt = ref(null);
const error = ref(null);
let request = null;

const tables = [{ key: 'items', title: 'Продукция' }, { key: 'additionalWorks', title: 'Дополнительные работы' }];
const formatNumber = (value) => value === null || value === undefined ? '—'
    : Number(value).toLocaleString('ru-RU', { maximumFractionDigits: 6 });

async function search() {
    if (loading.value) return;
    loading.value = true;
    searched.value = false;
    orders.value = [];
    readAt.value = null;
    error.value = null;
    request = new AbortController();
    try {
        const payload = await requestOrderCard(number.value, year.value, request.signal);
        orders.value = payload.orders;
        readAt.value = payload.readAt;
        searched.value = true;
    } catch (exception) {
        if (exception.name !== 'AbortError') error.value = exception.message;
    } finally {
        loading.value = false;
    }
}

function onKey(event) {
    if (event.key === 'Escape' && !error.value) emit('close');
}
onMounted(() => { numberInput.value?.focus(); window.addEventListener('keydown', onKey); });
onBeforeUnmount(() => { request?.abort(); window.removeEventListener('keydown', onKey); });
</script>

<template>
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-neutral-900/30 p-4">
        <div class="flex max-h-[90vh] w-full max-w-[1100px] flex-col overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-2xl"
            role="dialog" aria-modal="true" aria-label="Карточка заказа из 1С">
            <div class="flex min-h-14 items-center gap-3 bg-blue-600 px-5 py-3 text-white">
                <h2 class="flex-1 text-[15px] font-semibold">Карточка заказа из 1С</h2>
                <button type="button" class="rounded-md px-1.5 py-1 text-[18px] leading-none hover:bg-white/20"
                    aria-label="Закрыть" @click="emit('close')">×</button>
            </div>

            <div class="overflow-y-auto p-5">
                <form class="flex flex-wrap items-end gap-3" @submit.prevent="search">
                    <label class="flex flex-col gap-1 text-neutral-600">
                        Номер заказа
                        <input ref="numberInput" v-model="number" required maxlength="32" placeholder="Например, Д720"
                            class="w-56 rounded-lg border border-neutral-200 px-3 py-2 text-neutral-900 outline-none focus:border-blue-400">
                    </label>
                    <label class="flex flex-col gap-1 text-neutral-600">
                        Год
                        <input v-model="year" required type="number" min="1900" max="2100" step="1"
                            class="w-28 rounded-lg border border-neutral-200 px-3 py-2 text-neutral-900 outline-none focus:border-blue-400">
                    </label>
                    <button type="submit" :disabled="loading" class="rounded-lg bg-blue-600 px-4 py-2 font-medium text-white hover:bg-blue-700 disabled:bg-neutral-300">
                        {{ loading ? 'Читаем 1С…' : 'Запросить из 1С' }}
                    </button>
                </form>
                <p class="mt-2 text-neutral-500">Укажите номер с буквой и год. Ведущие нули можно не вводить.</p>

                <p v-if="searched && !orders.length" class="mt-5 rounded-lg bg-neutral-50 px-4 py-3 text-neutral-700" role="status">
                    Заказ с таким номером и годом не найден. Проверьте номер, год, проведённость и пометку удаления документа в 1С.
                </p>
                <p v-if="orders.length > 1" class="mt-4 rounded-lg bg-amber-50 px-4 py-3 text-amber-900">
                    Найдено несколько документов с этим номером и годом. Ниже показаны все — проверьте даты документов.
                </p>

                <section v-for="(order, index) in orders" :key="index" class="mt-5 rounded-xl border border-neutral-200 p-4">
                    <div class="flex flex-wrap items-center gap-3">
                        <h3 class="text-[15px] font-semibold">{{ order.number }} / {{ order.year }}</h3>
                        <span class="rounded-md px-2 py-1 text-[12px]" :class="order.executed ? 'bg-emerald-50 text-emerald-800' : 'bg-blue-50 text-blue-800'">
                            {{ order.executed ? 'Исполнен в 1С' : 'Не исполнен в 1С' }}
                        </span>
                    </div>
                    <div class="mt-3 rounded-lg border border-blue-200 bg-blue-50 px-4 py-3">
                        <span class="text-blue-800">Цех / подразделение в 1С</span>
                        <div class="mt-1 text-[16px] font-semibold text-blue-950">{{ order.department || 'Не задано' }}</div>
                    </div>
                    <dl class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        <div><dt class="text-neutral-500">Дата заказа / заявки</dt><dd>{{ order.documentAt }}</dd></div>
                        <div><dt class="text-neutral-500">Контрагент</dt><dd>{{ order.counterparty || '—' }}</dd></div>
                        <div><dt class="text-neutral-500">Ответственный / менеджер</dt><dd>{{ order.manager || '—' }}</dd></div>
                        <div><dt class="text-neutral-500">Желаемая дата готовности</dt><dd>{{ order.desiredReadyAt || '—' }}</dd></div>
                        <div><dt class="text-neutral-500">Согласовано НОП</dt><dd>{{ order.approvedBySalesHeadAt || '—' }}</dd></div>
                    </dl>

                    <div class="mt-4 rounded-lg bg-neutral-50 px-4 py-3">
                        <div class="font-semibold">Стоимость пошива за единицу изделия:
                            {{ order.sewingUnitCost === null ? 'не определена' : `${formatNumber(order.sewingUnitCost)} ₽/шт.` }}</div>
                        <p v-for="problem in order.pricingProblems" :key="problem" class="mt-1 text-amber-800">{{ problem }}</p>
                    </div>

                    <div v-for="table in tables" :key="table.key" class="mt-5">
                        <h4 class="font-semibold">{{ table.title }}</h4>
                        <p v-if="!order[table.key].length" class="mt-2 text-neutral-400">Нет строк</p>
                        <div v-else class="mt-2 overflow-x-auto rounded-lg border border-neutral-200">
                            <table class="w-full text-left text-[12px]">
                                <thead class="bg-neutral-50 text-neutral-500"><tr>
                                    <th class="px-3 py-2">Номенклатура</th><th class="px-3 py-2">Артикул</th>
                                    <th class="px-3 py-2">Характеристика</th><th class="px-3 py-2 text-right">Количество</th>
                                    <th class="px-3 py-2 text-right">Цена пошива в 1С, ₽</th>
                                    <th class="px-3 py-2">Тип</th>
                                    <th class="px-3 py-2">Спецификация</th><th class="px-3 py-2 text-right">Стежков на изделие</th>
                                </tr></thead>
                                <tbody><tr v-for="(item, row) in order[table.key]" :key="row" class="border-t border-neutral-100 align-top">
                                    <td class="min-w-44 px-3 py-2">{{ item.name }}</td><td class="px-3 py-2">{{ item.sku || '—' }}</td>
                                    <td class="min-w-36 px-3 py-2">{{ item.characteristic || '—' }}</td>
                                    <td class="px-3 py-2 text-right">{{ formatNumber(item.quantity) }}</td>
                                    <td class="px-3 py-2 text-right">{{ formatNumber(item.sewingCost) }}</td>
                                    <td class="px-3 py-2">{{ item.service ? 'Услуга' : 'Изделие / материал' }}</td>
                                    <td class="min-w-36 px-3 py-2">{{ item.specification || '—' }}</td>
                                    <td class="px-3 py-2 text-right">{{ formatNumber(item.stitches) }}</td>
                                </tr></tbody>
                            </table>
                        </div>
                    </div>
                </section>
            </div>
            <div class="flex items-center justify-between gap-3 border-t border-neutral-100 bg-neutral-50 px-5 py-3">
                <span class="text-[12px] text-neutral-500">{{ readAt ? `Прочитано из 1С: ${readAt}` : 'Актуальные данные из 1С' }}</span>
                <button type="button" class="rounded-lg bg-blue-600 px-4 py-2 font-medium text-white hover:bg-blue-700" @click="emit('close')">Понятно</button>
            </div>
        </div>
        <MessageDialog v-if="error" title="Карточка заказа не загружена" :text="error" @close="error = null" />
    </div>
</template>
