<script setup>
import { ref } from 'vue';
import { closingError, localInputValue } from '../support/closings';

const props = defineProps({
    order: {
        type: Object,
        required: true
    }
});

const emit = defineEmits(['confirm', 'cancel']);

const value = ref(localInputValue(new Date()));
const error = ref(null);

function confirm() {
    error.value = closingError(value.value);

    if (error.value === null) {
        emit('confirm', props.order, value.value);
    }
}
</script>

<template>
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/20" @click.self="emit('cancel')">
        <form
            class="w-[340px] rounded-xl border border-neutral-200 bg-white p-4 shadow-lg"
            @submit.prevent="confirm"
        >
            <h2 class="font-semibold text-neutral-900">Заказ исполнен</h2>
            <p class="mt-1 text-neutral-600">
                {{ order.orderNumber }} · {{ order.counterparty }}
            </p>

            <label class="mt-3 block text-neutral-700">
                Закончили шить
                <input
                    v-model="value"
                    type="datetime-local"
                    :max="localInputValue(new Date())"
                    required
                    class="mt-1 block w-full rounded-md border border-neutral-300 px-2 py-1.5"
                >
            </label>

            <p class="mt-2 text-[12px] text-neutral-500">
                Следующий заказ участка начнётся с этого времени. План изменится после «Сохранить план».
            </p>

            <p v-if="error" class="mt-2 text-red-700">{{ error }}</p>

            <div class="mt-4 flex justify-end gap-2">
                <button
                    type="button"
                    class="rounded-lg border border-neutral-200 px-3 py-1.5 font-medium text-neutral-700 hover:bg-neutral-50"
                    @click="emit('cancel')"
                >Отмена</button>
                <button
                    type="submit"
                    class="rounded-lg bg-blue-600 px-3 py-1.5 font-medium text-white hover:bg-blue-700"
                >Закрыть заказ</button>
            </div>
        </form>
    </div>
</template>
