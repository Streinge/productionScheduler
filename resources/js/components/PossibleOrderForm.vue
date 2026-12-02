<script setup>
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import ProductPicker from './ProductPicker.vue';
import { formError } from '../support/possibleOrders';

/**
 * Форма возможного заказа (пункт I задания).
 *
 * Сама ничего не отправляет: `submit` передаёт экран плана, он пересчитывает
 * раскладку на сервере и отвечает текстом ошибки или null. Окно закрывает
 * экран — только когда заказ встал.
 */
const props = defineProps({
    // Рабочие участки: [{id, label}], «Распределения» среди них нет.
    sections: {
        type: Array,
        required: true
    },
    submit: {
        type: Function,
        required: true
    }
});

const emit = defineEmits(['close']);

const form = reactive({
    product: null,
    quantity: '',
    workshopSectionId: '',
    desiredReadyAt: '',
    counterparty: '',
    comment: ''
});

const error = ref(null);
const sending = ref(false);

async function send() {
    error.value = formError(form);

    if (error.value !== null) {
        return;
    }

    sending.value = true;
    error.value = await props.submit({ ...form });
    sending.value = false;
}

function onKeydown(event) {
    if (event.key === 'Escape') {
        emit('close');
    }
}

onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-neutral-900/30 px-4 py-16" @click.self="emit('close')">
        <form class="w-full max-w-[560px] rounded-2xl bg-white p-5 shadow-xl" @submit.prevent="send">
            <div class="flex items-start">
                <div>
                    <h2 class="text-[16px] font-semibold text-neutral-900">Возможный заказ</h2>
                    <p class="mt-0.5 text-[12px] text-neutral-500">
                        Встанет в конец очереди участка. В действующий план не попадает — только в ваш вариант.
                    </p>
                </div>
                <button type="button" class="ml-auto text-neutral-400 hover:text-neutral-700" @click="emit('close')">✕</button>
            </div>

            <div class="mt-4 flex flex-col gap-3 text-[13px]">
                <div>
                    <span class="mb-1 block text-neutral-600">Изделие</span>
                    <ProductPicker @select="(item) => (form.product = item)" />
                </div>

                <div class="flex gap-3">
                    <label class="w-32">
                        <span class="mb-1 block text-neutral-600">Количество, шт</span>
                        <input
                            v-model="form.quantity"
                            type="number"
                            min="1"
                            step="1"
                            class="w-full rounded-lg border border-neutral-300 px-3 py-2 outline-none focus:border-sky-500"
                        >
                    </label>

                    <label class="flex-1">
                        <span class="mb-1 block text-neutral-600">Участок</span>
                        <select
                            v-model="form.workshopSectionId"
                            class="w-full rounded-lg border border-neutral-300 px-3 py-2 outline-none focus:border-sky-500"
                        >
                            <option value="" disabled>Выберите участок</option>
                            <option v-for="section in sections" :key="section.id" :value="section.id">{{ section.label }}</option>
                        </select>
                    </label>
                </div>

                <div class="flex gap-3">
                    <label class="w-44">
                        <span class="mb-1 block text-neutral-600">Желаемая готовность</span>
                        <input
                            v-model="form.desiredReadyAt"
                            type="date"
                            class="w-full rounded-lg border border-neutral-300 px-3 py-2 outline-none focus:border-sky-500"
                        >
                    </label>

                    <label class="flex-1">
                        <span class="mb-1 block text-neutral-600">Контрагент</span>
                        <input
                            v-model="form.counterparty"
                            type="text"
                            maxlength="255"
                            class="w-full rounded-lg border border-neutral-300 px-3 py-2 outline-none focus:border-sky-500"
                        >
                    </label>
                </div>

                <label>
                    <span class="mb-1 block text-neutral-600">Комментарий</span>
                    <textarea
                        v-model="form.comment"
                        rows="2"
                        maxlength="1000"
                        class="w-full resize-none rounded-lg border border-neutral-300 px-3 py-2 outline-none focus:border-sky-500"
                    ></textarea>
                </label>
            </div>

            <p v-if="error" class="mt-3 text-[13px] text-red-700">{{ error }}</p>

            <div class="mt-4 flex items-center justify-end gap-2">
                <button type="button" class="rounded-lg px-3 py-2 text-neutral-600 hover:bg-neutral-100" @click="emit('close')">Отмена</button>
                <button
                    type="submit"
                    class="rounded-lg bg-blue-600 px-4 py-2 font-medium text-white hover:bg-blue-700 disabled:opacity-50"
                    :disabled="sending"
                >{{ sending ? 'Считаем…' : 'Добавить' }}</button>
            </div>
        </form>
    </div>
</template>
