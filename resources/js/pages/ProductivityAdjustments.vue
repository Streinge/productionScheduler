<script setup>
import { computed, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { shortDateOf } from '../support/timeline';
import AppLayout from '../layouts/AppLayout.vue';
import MessageDialog from '../components/MessageDialog.vue';
import { useServerMessages } from '../support/serverMessages';

defineOptions({ layout: AppLayout });

const props = defineProps({
    workshops: {
        type: Array,
        required: true
    },
    limits: {
        type: Object,
        required: true
    }
});

/**
 * Введённые проценты: ключ — id участка.
 *
 * Отдельно от props: props перечитываются после сохранения, и несохранённый
 * ввод иначе затирался бы на каждом ответе сервера.
 */
const draft = reactive({});

props.workshops.forEach((workshop) => {
    workshop.sections.forEach((section) => {
        draft[section.id] = section.percent;
    });
});

const saving = ref(false);

/** Число с не более чем двумя знаками после запятой в пределах поправки. */
function isValid(value) {
    const text = String(value).trim().replace(',', '.');

    if (! /^-?\d+(\.\d{1,2})?$/.test(text)) {
        return false;
    }

    const number = Number(text);

    return number >= props.limits.min && number <= props.limits.max;
}

const wrong = computed(() => Object.entries(draft)
    .filter(([, value]) => ! isValid(value))
    .map(([id]) => Number(id)));

const canSave = computed(() => wrong.value.length === 0 && ! saving.value);

function percentOf(sectionId) {
    return Number(String(draft[sectionId]).trim().replace(',', '.'));
}

/** Производительность пошива после поправки — то, с чем будет считаться план. */
function adjusted(section) {
    if (section.productivity === null || wrong.value.includes(section.id)) {
        return null;
    }

    return Math.round(section.productivity * (1 + percentOf(section.id) / 100));
}

function number(value) {
    return value.toLocaleString('ru-RU');
}

function save() {
    const values = Object.keys(draft).map((id) => ({
        sectionId: Number(id),
        percent: percentOf(id)
    }));

    saving.value = true;

    router.post('/sections/adjustments', { values }, {
        preserveScroll: true,
        onFinish: () => {
            saving.value = false;
        }
    });
}

// Ошибки и успехи с сервера — в окно сообщения (решение пользователя 2026-10-05).
const { error: serverError, success: serverSuccess } = useServerMessages({}, 'Поправки не сохранены');
</script>

<template>
    <div class="mx-auto max-w-[1200px] px-6 py-6">
        <header class="flex items-center gap-3">
            <h1 class="text-[17px] font-semibold text-neutral-900">Поправки к производительности</h1>

            <button
                type="button"
                class="ml-auto rounded-lg px-3.5 py-2 font-medium text-white"
                :class="canSave ? 'bg-blue-600 hover:bg-blue-700' : 'cursor-default bg-neutral-300'"
                :disabled="! canSave"
                @click="save"
            >Сохранить</button>
        </header>

        <p class="mt-2 max-w-[780px] text-neutral-600">
            Процент прибавляется к расчётной производительности пошива участка: +10 — участок шьёт на
            десятую быстрее, чем по табелю, −15 — медленнее. Фурнитура и упаковка считаются от
            длительности пошива и меняются вместе с ней. Поправка войдёт в план при следующей сборке.
            Новое значение не стирает прежнее, а становится новой строкой истории.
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

        <section v-for="workshop in workshops" :key="workshop.id" class="mt-6">
            <h2 class="font-semibold text-neutral-900">{{ workshop.name }}</h2>

            <div class="mt-2 overflow-hidden rounded-xl border border-neutral-200 bg-white">
                <div
                    v-for="section in workshop.sections"
                    :key="section.id"
                    class="flex flex-wrap items-center gap-4 border-b border-neutral-100 px-4 py-3 last:border-b-0"
                >
                    <div class="w-[300px]">
                        <div class="flex items-baseline gap-2">
                            <span class="font-semibold text-neutral-900">{{ section.name }}</span>
                            <span class="text-neutral-400">{{ section.shortName }}</span>
                        </div>
                        <div v-if="section.enteredAt" class="text-[11px] text-neutral-400">
                            {{ section.enteredBy }}, {{ shortDateOf(section.enteredAt) }}
                        </div>
                        <div v-else class="text-[11px] text-neutral-400">поправки не было</div>
                    </div>

                    <label class="flex items-center gap-2">
                        <input
                            v-model="draft[section.id]"
                            type="number"
                            :min="limits.min"
                            :max="limits.max"
                            step="0.01"
                            class="w-[92px] rounded-lg border px-2.5 py-1.5 text-right outline-none focus:border-blue-400"
                            :class="wrong.includes(section.id) ? 'border-red-300 bg-red-50' : 'border-neutral-200'"
                        >
                        <span class="text-neutral-700">%</span>
                    </label>

                    <span v-if="section.productivity === null" class="text-red-500">
                        производительность пошива не задана
                    </span>
                    <span v-else class="text-neutral-600">
                        {{ number(section.productivity) }}
                        <template v-if="adjusted(section) !== null">
                            → <span class="font-semibold text-neutral-900">{{ number(adjusted(section)) }}</span>
                        </template>
                        {{ section.unit }}
                    </span>
                </div>
            </div>
        </section>

        <p v-if="wrong.length" class="mt-4 text-red-600">
            Поправка — число от {{ limits.min }} до {{ limits.max }}, не больше двух знаков после запятой.
        </p>
    </div>
</template>
