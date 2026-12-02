<script setup>
import { computed, reactive, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { matchesFilter } from '../support/timesheet';
import AppLayout from '../layouts/AppLayout.vue';
import MessageDialog from '../components/MessageDialog.vue';
import { useServerMessages } from '../support/serverMessages';

defineOptions({ layout: AppLayout });

const props = defineProps({
    seamstresses: { type: Array, required: true },
    sections: { type: Array, required: true },
    schedules: { type: Array, required: true },
    embroiderySectionId: { type: Number, required: true }
});

function isEmbroiderer(row) {
    return Number(row.sectionId) === props.embroiderySectionId;
}

const filter = ref('');
const onlyDistributed = ref(props.seamstresses.some((seamstress) => seamstress.sectionId !== null));
const loading = ref(false);
const savingId = ref(null);

const draft = reactive({});

function salaryText(value) {
    return value === null ? '' : String(Number(value));
}

function resetDraft(seamstress) {
    draft[seamstress.id] = {
        name: seamstress.name,
        sectionId: seamstress.sectionId ?? '',
        monthlySalary: salaryText(seamstress.monthlySalary),
        schedule: seamstress.schedule ?? '',
        anchor: seamstress.anchor ?? ''
    };
}

props.seamstresses.forEach(resetDraft);

const visible = computed(() => props.seamstresses.filter(
    (seamstress) => matchesFilter(seamstress, filter.value, onlyDistributed.value)
));

const distributed = computed(() => props.seamstresses.filter((seamstress) => seamstress.sectionId !== null).length);

function isDirty(seamstress) {
    const row = draft[seamstress.id];

    return (seamstress.isManual && row.name.trim() !== seamstress.name)
        || String(row.sectionId) !== String(seamstress.sectionId ?? '')
        || row.monthlySalary !== salaryText(seamstress.monthlySalary)
        || row.schedule !== (seamstress.schedule ?? '')
        || row.anchor !== (seamstress.anchor ?? '');
}

function loadFromOneC() {
    loading.value = true;

    router.post('/seamstresses/load', {}, {
        preserveScroll: true,
        onFinish: () => {
            loading.value = false;
        },
        onSuccess: (page) => {
            page.props.seamstresses.forEach((seamstress) => {
                if (! draft[seamstress.id]) {
                    resetDraft(seamstress);
                }
            });
        }
    });
}

function save(seamstress) {
    const row = draft[seamstress.id];
    savingId.value = seamstress.id;

    router.post(`/seamstresses/${seamstress.id}`, {
        ...(seamstress.isManual ? { name: row.name } : {}),
        sectionId: row.sectionId === '' ? null : Number(row.sectionId),
        monthlySalary: isEmbroiderer(row) || row.monthlySalary === '' ? null : row.monthlySalary.replace(',', '.'),
        schedule: row.schedule === '' ? null : row.schedule,
        anchor: row.schedule === 'twoByTwo' && row.anchor !== '' ? row.anchor : null
    }, {
        preserveScroll: true,
        onFinish: () => {
            savingId.value = null;
        },
        onSuccess: (page) => {
            resetDraft(page.props.seamstresses.find((item) => item.id === seamstress.id));
        }
    });
}

// Швея, которой нет в 1С, — вручную (решение пользователя 2026-10-03).
const newSeamstress = reactive({ name: '', position: '' });
const adding = ref(false);

function addSeamstress() {
    adding.value = true;

    router.post('/seamstresses', { name: newSeamstress.name, position: newSeamstress.position || null }, {
        preserveScroll: true,
        onFinish: () => {
            adding.value = false;
        },
        onSuccess: (page) => {
            newSeamstress.name = '';
            page.props.seamstresses.forEach((seamstress) => {
                if (! draft[seamstress.id]) {
                    resetDraft(seamstress);
                }
            });
            filter.value = '';
            onlyDistributed.value = false;
        }
    });
}

// Удаление — в два нажатия: «Удалить» → «Да, удалить».
const deletingId = ref(null);

function removeSeamstress(seamstress) {
    router.delete(`/seamstresses/${seamstress.id}`, {
        preserveScroll: true,
        onFinish: () => {
            deletingId.value = null;
        }
    });
}

// Ошибки и успехи с сервера — в окно сообщения (решение пользователя 2026-10-05).
const { error: serverError, success: serverSuccess } = useServerMessages({}, 'Не сохранено');
</script>

<template>
    <div class="mx-auto max-w-[1200px] px-6 py-6">
        <header class="flex items-center gap-3">
            <h1 class="text-[17px] font-semibold text-neutral-900">Швеи</h1>

            <span class="text-neutral-500">распределено {{ distributed }} из {{ seamstresses.length }}</span>

            <button
                type="button"
                class="ml-auto rounded-lg px-3.5 py-2 font-medium text-white"
                :class="loading ? 'cursor-default bg-neutral-300' : 'bg-blue-600 hover:bg-blue-700'"
                :disabled="loading"
                @click="loadFromOneC"
            >{{ loading ? 'Загружаем…' : 'Загрузить из 1С' }}</button>
        </header>

        <form class="mt-3 flex flex-wrap items-center gap-2" @submit.prevent="addSeamstress">
            <span class="text-neutral-700">Нет в 1С:</span>
            <input
                v-model="newSeamstress.name"
                type="text"
                placeholder="ФИО"
                required
                class="w-[280px] rounded-lg border border-neutral-200 px-3 py-1.5 outline-none focus:border-blue-400"
            >
            <input
                v-model="newSeamstress.position"
                type="text"
                placeholder="Должность"
                class="w-[180px] rounded-lg border border-neutral-200 px-3 py-1.5 outline-none focus:border-blue-400"
            >
            <button
                type="submit"
                class="rounded-lg border border-blue-200 px-3 py-1.5 font-medium text-blue-700 hover:bg-blue-50"
                :disabled="adding || newSeamstress.name.trim() === ''"
            >{{ adding ? 'Добавляем…' : 'Добавить швею' }}</button>
        </form>

        <p class="mt-2 max-w-[780px] text-neutral-600">
            Список сотрудников берётся из 1С; кого там нет — добавьте вручную выше. Назначьте швее участок, среднюю зарплату в месяц и график —
            приложение заполнит табель на несколько месяцев вперёд. Сумма за смену — зарплата, делённая на
            21 смену при пятидневке и на 15 при графике 2/2. Для 2/2 укажите первый рабочий день цикла.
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
        >Список пуст — нажмите «Загрузить из 1С» или добавьте швею вручную.</div>

        <template v-else>
            <div class="mt-4 flex items-center gap-4">
                <input
                    v-model="filter"
                    type="search"
                    placeholder="Фамилия или должность"
                    class="w-[280px] rounded-lg border border-neutral-200 px-3 py-1.5 outline-none focus:border-blue-400"
                >
                <label class="flex items-center gap-2 text-neutral-700">
                    <input v-model="onlyDistributed" type="checkbox">
                    только распределённые
                </label>
                <span class="text-neutral-400">показано {{ visible.length }}</span>
            </div>

            <div class="mt-3 overflow-hidden rounded-xl border border-neutral-200 bg-white">
                <div
                    class="grid grid-cols-[1.4fr_1fr_1.6fr_120px_150px_140px_190px] gap-2 border-b border-neutral-200 bg-neutral-50 px-4 py-2 font-medium text-neutral-500"
                >
                    <span>Сотрудник</span>
                    <span>Должность</span>
                    <span>Участок</span>
                    <span>Зарплата, ₽/мес</span>
                    <span>График</span>
                    <span>Первый день 2/2</span>
                    <span></span>
                </div>

                <div
                    v-for="seamstress in visible"
                    :key="seamstress.id"
                    class="grid grid-cols-[1.4fr_1fr_1.6fr_120px_150px_140px_190px] items-center gap-2 border-b border-neutral-100 px-4 py-2 last:border-b-0"
                >
                    <input
                        v-if="seamstress.isManual"
                        v-model="draft[seamstress.id].name"
                        type="text"
                        title="Заведена вручную — ФИО можно исправить"
                        class="w-full min-w-0 rounded-lg border border-neutral-200 px-2 py-1.5 font-medium text-neutral-900"
                    >
                    <span v-else class="font-medium text-neutral-900">{{ seamstress.name }}</span>
                    <span class="text-neutral-500">{{ seamstress.position ?? '—' }}</span>

                    <select
                        v-model="draft[seamstress.id].sectionId"
                        class="rounded-lg border border-neutral-200 px-2 py-1.5"
                    >
                        <option value="">не распределена</option>
                        <option v-for="section in sections" :key="section.id" :value="section.id">{{ section.name }}</option>
                    </select>

                    <span
                        v-if="isEmbroiderer(draft[seamstress.id])"
                        class="px-2 text-neutral-400"
                        title="У вышивальщицы в табеле только отметка смены"
                    >не нужна</span>
                    <input
                        v-else
                        v-model="draft[seamstress.id].monthlySalary"
                        type="text"
                        inputmode="decimal"
                        class="rounded-lg border border-neutral-200 px-2 py-1.5 text-right"
                    >

                    <select
                        v-model="draft[seamstress.id].schedule"
                        class="rounded-lg border border-neutral-200 px-2 py-1.5"
                    >
                        <option value="">—</option>
                        <option v-for="schedule in schedules" :key="schedule.value" :value="schedule.value">{{ schedule.label }}</option>
                    </select>

                    <input
                        v-model="draft[seamstress.id].anchor"
                        type="date"
                        :disabled="draft[seamstress.id].schedule !== 'twoByTwo'"
                        class="rounded-lg border border-neutral-200 px-2 py-1.5 disabled:bg-neutral-50 disabled:text-neutral-300"
                    >

                    <div class="flex items-center gap-1">
                    <button
                        type="button"
                        class="rounded-lg px-3 py-1.5 font-medium"
                        :class="isDirty(seamstress) && savingId === null
                            ? 'bg-blue-600 text-white hover:bg-blue-700'
                            : 'cursor-default bg-neutral-100 text-neutral-300'"
                        :disabled="! isDirty(seamstress) || savingId !== null"
                        @click="save(seamstress)"
                    >{{ savingId === seamstress.id ? '…' : 'Сохранить' }}</button>

                    <template v-if="seamstress.isManual">
                        <button
                            v-if="deletingId !== seamstress.id"
                            type="button"
                            class="rounded-lg px-2 py-1.5 text-red-600 hover:bg-red-50"
                            @click="deletingId = seamstress.id"
                        >Удалить</button>
                        <button
                            v-else
                            type="button"
                            class="rounded-lg border border-red-200 px-2 py-1.5 font-medium text-red-600 hover:bg-red-50"
                            title="Швея и её табель удалятся"
                            @click="removeSeamstress(seamstress)"
                        >Да, удалить</button>
                    </template>
                    </div>
                </div>
            </div>
        </template>
    </div>
</template>
