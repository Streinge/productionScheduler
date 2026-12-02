<script setup>
import { computed, ref, watch } from 'vue';
import { router } from '@inertiajs/vue3';
import { changedCells, dayTotal, draftOf, wrongCells } from '../support/timesheet';
import { parseDay, shortDateOf } from '../support/timeline';
import AppLayout from '../layouts/AppLayout.vue';
import MessageDialog from '../components/MessageDialog.vue';
import { useServerMessages } from '../support/serverMessages';

defineOptions({ layout: AppLayout });

const props = defineProps({
    sections: { type: Array, required: true },
    sectionId: { type: Number, default: null },
    transferSections: { type: Array, default: () => [] },
    isEmbroidery: { type: Boolean, default: false },
    dates: { type: Array, required: true },
    seamstresses: { type: Array, required: true }
});

const draft = ref(draftOf(props.seamstresses));
const saving = ref(false);

watch(() => props.seamstresses, (seamstresses) => {
    draft.value = draftOf(seamstresses);
});

const changed = computed(() => changedCells(props.seamstresses, draft.value));
const wrong = computed(() => wrongCells(draft.value));
const canSave = computed(() => changed.value.length > 0 && wrong.value.length === 0 && ! saving.value);

const WEEKDAYS = ['вс', 'пн', 'вт', 'ср', 'чт', 'пт', 'сб'];

function isWeekend(date) {
    const day = parseDay(date).getUTCDay();

    return day === 0 || day === 6;
}

function weekday(date) {
    return WEEKDAYS[parseDay(date).getUTCDay()];
}

function total(date) {
    return Math.round(dayTotal(draft.value, date)).toLocaleString('ru-RU');
}

function cellClass(seamstressId, date) {
    if (wrong.value.includes(`${seamstressId}:${date}`)) {
        return 'border-red-300 bg-red-50';
    }

    return Number(draft.value[seamstressId][date]) === 0
        ? 'border-transparent bg-transparent text-neutral-300'
        : 'border-transparent bg-transparent';
}

function hasShift(seamstressId, date) {
    return Number(draft.value[seamstressId][date]) > 0;
}

function toggleShift(seamstressId, date, event) {
    draft.value[seamstressId][date] = event.target.checked ? '1' : '0';
}

/** День на другом участке: в этом табеле он не правится. */
function isAway(seamstressId, date) {
    return draft.value[seamstressId]?.[date] === undefined;
}

// Перевод швеи с даты на другой участок цеха (решение пользователя
// 2026-10-03): этот день и все следующие — на новом участке.
const transferring = ref(null);

function openTransfer(seamstress) {
    transferring.value = {
        seamstressId: seamstress.id,
        date: props.dates[0],
        sectionId: props.transferSections.find((section) => section.id !== props.sectionId)?.id
            ?? props.sectionId
    };
}

function transfer() {
    router.post('/timesheet/transfer', transferring.value, {
        preserveScroll: true,
        onSuccess: () => {
            transferring.value = null;
        }
    });
}

function chooseSection(event) {
    router.get('/timesheet', { section: event.target.value });
}

function save() {
    saving.value = true;

    router.post('/timesheet', { cells: changed.value }, {
        preserveScroll: true,
        onFinish: () => {
            saving.value = false;
        }
    });
}

// Ошибки и успехи с сервера — в окно сообщения (решение пользователя 2026-10-05).
const { error: serverError, success: serverSuccess } = useServerMessages({}, 'Табель не сохранён');
</script>

<template>
    <div class="px-6 py-6">
        <header class="flex items-center gap-3">
            <h1 class="text-[17px] font-semibold text-neutral-900">Табель</h1>

            <select
                :value="sectionId"
                class="rounded-lg border border-neutral-200 bg-white px-2 py-1.5"
                @change="chooseSection"
            >
                <option v-for="section in sections" :key="section.id" :value="section.id">{{ section.name }}</option>
            </select>

            <span v-if="changed.length" class="text-neutral-500">изменено ячеек: {{ changed.length }}</span>
            <span v-if="wrong.length" class="text-red-600">в ячейке должна быть сумма не меньше нуля</span>

            <button
                type="button"
                class="ml-auto rounded-lg px-3.5 py-2 font-medium text-white"
                :class="canSave ? 'bg-blue-600 hover:bg-blue-700' : 'cursor-default bg-neutral-300'"
                :disabled="! canSave"
                @click="save"
            >{{ saving ? 'Сохраняем…' : 'Сохранить' }}</button>
        </header>

        <p v-if="isEmbroidery" class="mt-2 max-w-[780px] text-neutral-600">
            Галочка — у вышивальщицы смена. Не вышла — снимите галочку: в этот день вышивка не идёт.
        </p>
        <p v-else class="mt-2 max-w-[780px] text-neutral-600">
            В ячейке — сколько швея выработает за смену, в рублях. Отпросилась или ушла в отпуск — поставьте 0.
            Внизу — мощность участка за день. «Перевести…» — швея с выбранной даты шьёт на другом участке цеха;
            дни на другом участке здесь серые, с его коротким именем.
        </p>

        <MessageDialog
            v-if="serverError"
            :title="serverError.title"
            :text="serverError.text"
            :items="serverError.items"
            @close="serverError = null"
        />

        <MessageDialog
            v-else-if="serverSuccess"
            tone="success"
            title="Сохранено"
            :text="serverSuccess"
            @close="serverSuccess = null"
        />

        <div
            v-if="seamstresses.length === 0"
            class="mt-6 rounded-xl border border-neutral-200 bg-white px-4 py-6 text-neutral-600"
        >На участке нет швей — распределите их на экране «Швеи».</div>

        <div v-else class="mt-4 overflow-x-auto rounded-xl border border-neutral-200 bg-white">
            <table class="border-collapse">
                <thead>
                    <tr class="text-[12px] text-neutral-500">
                        <th class="sticky left-0 z-10 min-w-[220px] border-b border-r border-neutral-200 bg-neutral-50 px-3 py-2 text-left font-medium">Швея</th>
                        <th
                            v-for="date in dates"
                            :key="date"
                            class="min-w-[64px] border-b border-neutral-200 px-1 py-1 text-center font-medium"
                            :class="isWeekend(date) ? 'bg-neutral-100' : 'bg-neutral-50'"
                        >
                            <div>{{ shortDateOf(date) }}</div>
                            <div class="text-neutral-400">{{ weekday(date) }}</div>
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="seamstress in seamstresses" :key="seamstress.id">
                        <td class="sticky left-0 z-10 border-b border-r border-neutral-200 bg-white px-3 py-1 font-medium text-neutral-900">
                            <div class="flex items-center gap-2">
                                <span>{{ seamstress.name }}</span>
                                <button
                                    v-if="transferSections.length > 1 && transferring?.seamstressId !== seamstress.id"
                                    type="button"
                                    class="ml-auto text-[12px] font-normal text-blue-700 hover:underline"
                                    @click="openTransfer(seamstress)"
                                >Перевести…</button>
                            </div>
                            <form
                                v-if="transferring?.seamstressId === seamstress.id"
                                class="mt-1 flex flex-wrap items-center gap-1 text-[12px] font-normal"
                                @submit.prevent="transfer"
                            >
                                <span class="text-neutral-500">с</span>
                                <input
                                    v-model="transferring.date"
                                    type="date"
                                    :min="dates[0]"
                                    :max="dates[dates.length - 1]"
                                    required
                                    class="rounded border border-neutral-300 px-1 py-0.5"
                                >
                                <select v-model="transferring.sectionId" class="rounded border border-neutral-300 px-1 py-0.5">
                                    <option v-for="item in transferSections" :key="item.id" :value="item.id">{{ item.name }}</option>
                                </select>
                                <button type="submit" class="rounded bg-blue-600 px-2 py-0.5 text-white hover:bg-blue-700">Перевести</button>
                                <button type="button" class="text-neutral-500 hover:underline" @click="transferring = null">Отмена</button>
                            </form>
                        </td>
                        <td
                            v-for="date in dates"
                            :key="date"
                            class="border-b border-neutral-100 p-0.5"
                            :class="isWeekend(date) ? 'bg-neutral-50' : ''"
                        >
                            <span
                                v-if="isAway(seamstress.id, date)"
                                class="flex h-[30px] w-[60px] items-center justify-center text-[11px] text-neutral-400"
                                :title="`В этот день на участке «${seamstress.away[date] ?? ''}»`"
                            >{{ seamstress.away[date] ?? '' }}</span>
                            <label v-else-if="isEmbroidery" class="flex h-[30px] w-[60px] items-center justify-center">
                                <input
                                    type="checkbox"
                                    class="h-4 w-4"
                                    :checked="hasShift(seamstress.id, date)"
                                    @change="toggleShift(seamstress.id, date, $event)"
                                >
                            </label>
                            <input
                                v-else
                                v-model="draft[seamstress.id][date]"
                                type="text"
                                inputmode="decimal"
                                class="w-[60px] rounded border px-1 py-1 text-right text-[12px] outline-none focus:border-blue-400"
                                :class="cellClass(seamstress.id, date)"
                            >
                        </td>
                    </tr>
                    <tr v-if="! isEmbroidery" class="font-semibold text-neutral-700">
                        <td class="sticky left-0 z-10 border-r border-neutral-200 bg-neutral-50 px-3 py-2">Мощность участка, ₽</td>
                        <td v-for="date in dates" :key="date" class="bg-neutral-50 px-1 py-2 text-right text-[12px]">{{ total(date) }}</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
</template>
