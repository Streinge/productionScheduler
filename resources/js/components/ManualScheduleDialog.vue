<script setup>
import { ref } from 'vue';
import { scheduleError, scheduleInput, serverOffset } from '../support/manualSchedules';

const props = defineProps({ order: { type: Object, required: true }, now: { type: String, required: true }, submit: { type: Function, required: true } });
const emit = defineEmits(['cancel']);
const offset = serverOffset(props.now);
const initialStart = scheduleInput(props.order.manualSchedule?.startAt ?? props.order.sewingStartAt, offset);
const initialEnd = scheduleInput(props.order.manualSchedule?.endAt ?? props.order.sewingEndAt, offset);
const initialReady = scheduleInput(props.order.manualReadyAt, offset);
const start = ref(initialStart);
const end = ref(initialEnd);
const ready = ref(initialReady);
const busy = ref(false);
const error = ref(null);

async function apply(reset = false) {
    const sewingChanged = reset || start.value !== initialStart || end.value !== initialEnd;
    const readyChanged = ready.value !== initialReady;
    error.value = sewingChanged && ! reset ? scheduleError(start.value, end.value) : null;
    if (error.value || busy.value) return;
    if (! sewingChanged && ! readyChanged) {
        emit('cancel');
        return;
    }
    busy.value = true;
    try {
        error.value = await props.submit(props.order,
            sewingChanged ? (reset ? null : start.value) : undefined,
            sewingChanged ? (reset ? null : end.value) : undefined,
            offset, readyChanged ? ready.value : undefined);
    } catch {
        error.value = 'Не удалось получить результат пересчёта. Повторите попытку.';
    } finally {
        busy.value = false;
    }
}
</script>

<template>
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/20 px-4" role="dialog" aria-modal="true" aria-labelledby="manual-schedule-title">
        <form class="max-h-[90vh] w-full max-w-[440px] overflow-y-auto rounded-xl border border-neutral-200 bg-white p-4 shadow-lg" @submit.prevent="apply()">
            <h2 id="manual-schedule-title" class="font-semibold text-neutral-900">Ручные даты заказа</h2>
            <p class="mt-1 break-words text-neutral-600">{{ order.orderNumber }} · {{ order.counterparty }}</p>
            <label class="mt-3 block">Начало работы
                <input v-model="start" type="datetime-local" required :disabled="busy" class="mt-1 block w-full rounded-md border border-neutral-300 px-2 py-1.5">
            </label>
            <label class="mt-3 block">Окончание работы
                <input v-model="end" type="datetime-local" required :disabled="busy" class="mt-1 block w-full rounded-md border border-neutral-300 px-2 py-1.5">
            </label>
            <p class="mt-2 text-xs text-neutral-500">Время приложения: UTC{{ offset === 'Z' ? '+00:00' : offset }}. Промежутки между заказами допустимы, пересечения запрещены.</p>
            <label class="mt-3 block">Готовность
                <input v-model="ready" type="datetime-local" :disabled="busy" class="mt-1 block w-full rounded-md border border-neutral-300 px-2 py-1.5">
            </label>
            <p class="mt-2 text-xs text-neutral-500">Эта дата отображается в карточке заказа. Очистите поле, чтобы вернуть расчётную готовность.</p>
            <p class="mt-2 text-xs text-neutral-500">Ручные границы пошива имеют приоритет над расчётом и сбрасываются при изменении заказа в 1С. Для записи нажмите «Сохранить» в режиме планирования.</p>
            <p v-if="error" role="alert" class="mt-2 text-red-700">{{ error }}</p>
            <button v-if="order.manualSchedule" type="button" :disabled="busy" class="mt-3 font-medium text-blue-700 underline disabled:text-neutral-400" @click="apply(true)">Вернуть расчётные даты пошива</button>
            <div class="mt-4 flex flex-wrap justify-end gap-2">
                <button type="button" :disabled="busy" class="rounded-lg border border-neutral-200 px-3 py-1.5 disabled:text-neutral-400" @click="emit('cancel')">Отмена</button>
                <button type="submit" :disabled="busy" class="rounded-lg bg-blue-600 px-3 py-1.5 font-medium text-white disabled:bg-neutral-300">{{ busy ? 'Проверяем…' : 'Применить' }}</button>
            </div>
        </form>
    </div>
</template>
