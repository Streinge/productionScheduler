<script setup>
import { onBeforeUnmount, ref } from 'vue';
import {
    MIN_LENGTH,
    costLabel,
    latestOnly,
    pickOurs,
    searchOneC,
    searchOurs,
    takeFromOneC
} from '../support/productPicker';

const emit = defineEmits(['select']);

const DEBOUNCE_MS = 250;

const mode = ref('ours');
const query = ref('');
const ours = ref([]);
const listOpen = ref(false);

const oneCQuery = ref('');
const oneCItems = ref([]);
const byWords = ref(false);
const searched = ref(false);
const searching = ref(false);

/** Изделие, на которое сервер ответил «нужна цена»: {source, item, message}. */
const pending = ref(null);
const enteredCost = ref('');
const taking = ref(false);

const chosen = ref(null);
const error = ref(null);

const latest = latestOnly();
let timer = null;

function onType() {
    error.value = null;
    pending.value = null;
    clearTimeout(timer);

    if (query.value.trim().length < MIN_LENGTH) {
        ours.value = [];
        listOpen.value = false;

        return;
    }

    timer = setTimeout(async () => {
        const found = await latest(() => searchOurs(query.value));

        if (found === null) {
            return;
        }

        ours.value = found.items;
        error.value = found.error;
        listOpen.value = true;
    }, DEBOUNCE_MS);
}

async function choose(source, item, cost = '') {
    error.value = null;
    listOpen.value = false;
    taking.value = true;

    const taken = source === 'ours'
        ? await pickOurs(item, cost)
        : await takeFromOneC(item, cost);

    taking.value = false;

    if (taken.needsCost) {
        if (pending.value?.item !== item) {
            enteredCost.value = '';
        }

        pending.value = { source, item, message: taken.error };

        return;
    }

    if (taken.error !== null) {
        error.value = taken.error;

        return;
    }

    pending.value = null;
    mode.value = 'ours';
    query.value = taken.item.name;
    chosen.value = taken.item;
    emit('select', taken.item);
}

function sendCost() {
    choose(pending.value.source, pending.value.item, enteredCost.value);
}

function openOneC() {
    mode.value = 'oneC';
    listOpen.value = false;
    pending.value = null;
    oneCQuery.value = query.value.trim();
    oneCItems.value = [];
    searched.value = false;
    error.value = null;
}

async function findInOneC() {
    searching.value = true;
    pending.value = null;

    const found = await searchOneC(oneCQuery.value);

    oneCItems.value = found.items;
    byWords.value = found.byWords;
    error.value = found.error;
    searched.value = found.error === null;
    searching.value = false;
}

function backToOurs() {
    mode.value = 'ours';
    pending.value = null;
    error.value = null;
}

function change() {
    chosen.value = null;
    emit('select', null);
}

onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <div class="text-[13px]">
        <div
            v-if="chosen"
            class="flex items-center gap-3 rounded-lg border border-neutral-200 bg-neutral-50 px-3 py-2"
        >
            <span class="font-medium text-neutral-900">{{ chosen.name }}</span>
            <span class="text-neutral-500">{{ chosen.sku }}</span>
            <span class="text-neutral-700">{{ costLabel(chosen.sewingCost) }} за ед.</span>
            <button type="button" class="ml-auto text-sky-700 hover:underline" @click="change">Изменить</button>
        </div>

        <div v-else-if="mode === 'ours'" class="relative">
            <input
                v-model="query"
                type="text"
                placeholder="Начните вводить название изделия"
                class="w-full rounded-lg border border-neutral-300 px-3 py-2 outline-none focus:border-sky-500"
                @input="onType"
                @focus="listOpen = query.trim().length >= MIN_LENGTH"
                @blur="listOpen = false"
            >

            <ul
                v-if="listOpen"
                class="absolute z-20 mt-1 max-h-72 w-full overflow-y-auto rounded-lg border border-neutral-200 bg-white shadow-lg"
            >
                <li
                    v-for="item in ours"
                    :key="item.nomenclatureId"
                    class="flex cursor-pointer gap-3 px-3 py-2 hover:bg-sky-50"
                    @mousedown.prevent="choose('ours', item)"
                >
                    <span class="flex-1">{{ item.name }}</span>
                    <span class="text-neutral-500">{{ item.sku }}</span>
                    <span :class="item.sewingCost === null ? 'text-amber-800' : ''">{{ costLabel(item.sewingCost) }}</span>
                </li>
                <li
                    class="cursor-pointer border-t border-neutral-100 px-3 py-2 font-medium text-sky-700 hover:bg-sky-50"
                    @mousedown.prevent="openOneC"
                >
                    Нет нужного варианта
                </li>
            </ul>
        </div>

        <div v-else class="rounded-lg border border-neutral-200 p-3">
            <label class="block text-neutral-600">Введите название изделия</label>
            <div class="mt-1 flex gap-2">
                <input
                    v-model="oneCQuery"
                    type="text"
                    class="flex-1 rounded-lg border border-neutral-300 px-3 py-2 outline-none focus:border-sky-500"
                    @keydown.enter.prevent="findInOneC"
                >
                <button
                    type="button"
                    class="rounded-lg bg-sky-700 px-3 py-2 font-medium text-white disabled:opacity-50"
                    :disabled="searching"
                    @click="findInOneC"
                >
                    {{ searching ? 'Ищем…' : 'Найти в 1С' }}
                </button>
                <button type="button" class="px-2 text-neutral-500 hover:underline" @click="backToOurs">Назад</button>
            </div>

            <p v-if="searched && oneCItems.length === 0" class="mt-2 text-neutral-500">
                В 1С ничего не нашлось. Попробуйте короче — например, только модель.
            </p>
            <p v-else-if="searched && byWords" class="mt-2 text-amber-800">
                Точного совпадения нет — изделия, похожие по словам:
            </p>

            <ul v-if="oneCItems.length > 0" class="mt-2 max-h-72 overflow-y-auto rounded-lg border border-neutral-200">
                <li
                    v-for="item in oneCItems"
                    :key="item.ref"
                    class="flex cursor-pointer gap-3 border-b border-neutral-100 px-3 py-2 last:border-b-0 hover:bg-sky-50"
                    :class="pending?.item === item ? 'bg-amber-50' : ''"
                    @click="choose('oneC', item)"
                >
                    <span class="flex-1">{{ item.name }}</span>
                    <span class="text-neutral-500">{{ item.sku ?? 'без артикула' }}</span>
                    <span :class="item.sewingCost === null ? 'text-amber-800' : ''">{{ costLabel(item.sewingCost) }}</span>
                </li>
            </ul>
        </div>

        <div v-if="pending && ! chosen" class="mt-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2">
            <div class="font-medium text-neutral-900">{{ pending.item.name }}</div>
            <div class="mt-1 flex flex-wrap items-center gap-2">
                <span class="text-amber-900">{{ pending.message }}</span>
                <input
                    v-model="enteredCost"
                    type="number"
                    min="0.01"
                    step="0.01"
                    placeholder="₽ за ед."
                    class="w-28 rounded-lg border border-neutral-300 px-2 py-1"
                    @keydown.enter.prevent="sendCost"
                >
                <button
                    type="button"
                    class="rounded-lg bg-sky-700 px-3 py-1 font-medium text-white disabled:opacity-50"
                    :disabled="taking || enteredCost === ''"
                    @click="sendCost"
                >
                    Взять
                </button>
            </div>
        </div>

        <p v-if="error" class="mt-2 text-red-700">{{ error }}</p>
    </div>
</template>
