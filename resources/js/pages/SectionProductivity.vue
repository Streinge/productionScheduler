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
    missing: {
        type: Number,
        required: true
    },
    mode: { type: String, required: true },
    modes: { type: Array, required: true },
    modeChangedBy: { type: String, default: null },
    modeChangedAt: { type: String, default: null },
    finishing: { type: Object, default: () => ({ enabled: false, days: 1 }) }
});

const finishingDraft = reactive({ ...props.finishing });
const activeEntries = computed(() => Object.entries(draft)
    .filter(([key]) => !finishingDraft.enabled || key.endsWith(':sewing')));

const switchingMode = ref(false);

function chooseMode(value) {
    if (value === props.mode || switchingMode.value) {
        return;
    }

    switchingMode.value = true;

    router.post('/sections/productivity/mode', { mode: value }, {
        preserveScroll: true,
        onFinish: () => {
            switchingMode.value = false;
        }
    });
}

/**
 * Введённые значения: ключ — «участок:операция».
 *
 * Держим их отдельно от props: props перечитываются после сохранения, и
 * несохранённый ввод иначе затирался бы на каждом ответе сервера.
 */
const draft = reactive({});

/** Где допустим ноль: пошив доп. участка — «участок закрыт». */
const zeroAllowed = new Set();

props.workshops.forEach((workshop) => {
    workshop.sections.forEach((section) => {
        section.operations.forEach((operation) => {
            draft[`${section.id}:${operation.code}`] = operation.value ?? '';

            if (operation.zeroAllowed) {
                zeroAllowed.add(`${section.id}:${operation.code}`);
            }
        });
    });
});

const saving = ref(false);

/** Сколько величин заполнено: пока не все, план не собрать. */
const filled = computed(
    () => activeEntries.value.filter(([, value]) => String(value).trim() !== '').length
);

const total = computed(() => activeEntries.value.length);

const wrong = computed(() => activeEntries.value
    .filter(([key, value]) => String(value).trim() !== ''
        && ! (Number.isInteger(Number(value)) && (Number(value) > 0 || (Number(value) === 0 && zeroAllowed.has(key)))))
    .map(([key]) => key));

const canSave = computed(() => wrong.value.length === 0 && ! saving.value
    && String(finishingDraft.days).trim() !== ''
    && Number.isFinite(Number(finishingDraft.days)) && Number(finishingDraft.days) >= 0 && Number(finishingDraft.days) <= 365);

function date(value) {
    return value ? shortDateOf(value) : null;
}

/**
 * Сохраняются только заполненные величины: пустое поле означает «не задано»,
 * а не ноль — на это число потом делят.
 */
function save() {
    const values = activeEntries.value
        .filter(([, value]) => String(value).trim() !== '')
        .map(([key, value]) => {
            const [sectionId, operation] = key.split(':');

            return { sectionId: Number(sectionId), operation, value: Number(value) };
        });

    saving.value = true;

    router.post('/sections/productivity', {
        values, finishing: { enabled: finishingDraft.enabled, days: Number(finishingDraft.days) }
    }, {
        preserveScroll: true,
        onFinish: () => {
            saving.value = false;
        }
    });
}

// Ошибки и успехи с сервера — в окно сообщения (решение пользователя 2026-10-05).
const { error: serverError, success: serverSuccess } = useServerMessages({}, 'Производительность не сохранена');
</script>

<template>
    <div class="mx-auto max-w-[1200px] px-6 py-6">
        <header class="flex items-center gap-3">
            <h1 class="text-[17px] font-semibold text-neutral-900">Производительность участков</h1>

            <span
                v-if="missing > 0"
                class="rounded-lg bg-amber-50 px-2.5 py-1 font-medium text-amber-900"
            >Не задано величин: {{ missing }} — пока их больше нуля, план не собрать</span>

            <span
                v-else
                class="rounded-lg bg-emerald-50 px-2.5 py-1 font-medium text-emerald-800"
            >Заданы все {{ total }} величины</span>

            <button
                type="button"
                class="ml-auto rounded-lg px-3.5 py-2 font-medium text-white"
                :class="canSave ? 'bg-blue-600 hover:bg-blue-700' : 'cursor-default bg-neutral-300'"
                :disabled="! canSave"
                @click="save"
            >Сохранить</button>
        </header>

        <p class="mt-2 max-w-[780px] text-neutral-600">
            Средняя выработка за смену. Пошив — сколько участок «съедает» за смену: рубли стоимости
            пошива, а на вышивке стежки. Финишные операции задаются процентом от длительности пошива
            или количеством рабочих дней. Они очередь участка не занимают и накладываются на пошив следующего
            заказа. Новое значение не стирает прежнее, а становится новой строкой истории.
        </p>

        <div class="mt-4 rounded-xl border border-neutral-200 bg-white px-4 py-3">
            <div class="flex flex-wrap items-center gap-3">
                <span class="font-semibold text-neutral-900">Как считать пошив</span>

                <div class="flex rounded-lg border border-neutral-200 p-0.5">
                    <button
                        v-for="item in modes"
                        :key="item.value"
                        type="button"
                        class="rounded-md px-3 py-1.5 font-medium"
                        :class="item.value === mode
                            ? 'bg-blue-600 text-white'
                            : 'text-neutral-600 hover:bg-neutral-100'"
                        :disabled="switchingMode"
                        @click="chooseMode(item.value)"
                    >{{ item.label }}</button>
                </div>

                <span v-if="modeChangedBy" class="text-neutral-400">
                    переключил {{ modeChangedBy }}, {{ modeChangedAt }}
                </span>
            </div>

            <p class="mt-2 text-neutral-600">
                «Средняя по участку» — числа ниже. «По швеям» — мощность пошивного участка на каждый день
                берётся из табеля. Участок без швей, «Распределение», вышивка и логотипы и в этом режиме
                считаются по числам ниже, поэтому их нужно заполнить в любом случае.
            </p>
        </div>

        <div class="mt-4 rounded-xl border border-neutral-200 bg-white px-4 py-3">
            <label class="flex items-start gap-2 font-semibold text-neutral-900">
                <input v-model="finishingDraft.enabled" type="checkbox" class="mt-0.5 h-4 w-4">
                Добавлять затраты времени на финишные операции (ВТО, упаковка, фурнитура) в днях
                (долях рабочего 9-часового дня)
            </label>
            <label class="mt-3 flex items-center gap-2" :class="!finishingDraft.enabled ? 'text-neutral-400' : 'text-neutral-700'">
                Время на все финишные операции
                <input v-model="finishingDraft.days" type="number" min="0" max="365" step="0.01"
                    :disabled="!finishingDraft.enabled"
                    class="w-24 rounded-lg border border-neutral-200 px-2.5 py-1.5 text-right outline-none focus:border-blue-400 disabled:bg-neutral-100 disabled:text-neutral-400">
                рабочих дней
            </label>
            <p class="mt-2 text-neutral-600">
                1 день — 9 часов с учётом обеда, 0,5 дня — 4,5 часа. Работа идёт с 08:00 до 17:00
                с понедельника по пятницу во всех цехах. Суббота и воскресенье пропускаются.
                При включении проценты ниже не используются, их значения сохраняются.
            </p>
            <p class="mt-2 text-neutral-600">
                Чтобы применить настройку к действующему плану, нажмите «Сохранить» на этой странице.
                Затем откройте «Заказы на разбор» и нажмите «Внести заказы в план».
                Если есть заказы, ожидающие разбора или обновления из 1С, сначала обработайте их.
            </p>
        </div>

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
                    class="border-b border-neutral-100 px-4 py-3 last:border-b-0"
                >
                    <div class="flex items-baseline gap-2">
                        <span class="font-semibold text-neutral-900">{{ section.name }}</span>
                        <span class="text-neutral-400">{{ section.shortName }}</span>
                        <span class="text-neutral-500">· {{ section.schedule }}</span>
                    </div>

                    <div class="mt-2 flex flex-wrap gap-4">
                        <label
                            v-for="operation in section.operations"
                            :key="operation.code"
                            class="flex w-[340px] items-center gap-2"
                        >
                            <span class="w-[92px] shrink-0 text-neutral-700">{{ operation.label }}</span>

                            <input
                                v-model="draft[`${section.id}:${operation.code}`]"
                                type="number"
                                :min="operation.zeroAllowed ? 0 : 1"
                                step="1"
                                inputmode="numeric"
                                :disabled="finishingDraft.enabled && operation.code !== 'sewing'"
                                class="w-[92px] rounded-lg border px-2.5 py-1.5 text-right outline-none focus:border-blue-400"
                                :class="wrong.includes(`${section.id}:${operation.code}`)
                                    ? 'border-red-300 bg-red-50'
                                    : 'border-neutral-200 disabled:bg-neutral-100 disabled:text-neutral-400 disabled:cursor-not-allowed'"
                            >

                            <span class="flex flex-col leading-tight">
                                <span class="text-[12px] text-neutral-500">{{ operation.unit }}</span>
                                <span v-if="date(operation.updatedAt)" class="text-[11px] text-neutral-400">
                                    задано {{ date(operation.updatedAt) }}
                                </span>
                                <span v-else class="text-[11px] text-red-500">не задано</span>
                            </span>
                        </label>
                    </div>
                </div>
            </div>
        </section>

        <p class="mt-4 text-neutral-500">
            Заполнено {{ filled }} из {{ total }}.
            <span v-if="wrong.length">Значение должно быть целым числом больше нуля — на него делят.</span>
            У пошива доп. участков (Медицина, Парадка, Шапки, Поток Коркино) можно поставить 0 — участок закрыт,
            его заказы при сборке плана уйдут в конец очереди основного участка цеха.
        </p>
    </div>
</template>
