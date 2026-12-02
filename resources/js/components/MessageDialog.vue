<script setup>
import { onBeforeUnmount, onMounted } from 'vue';

/**
 * Окно сообщения — одно на все экраны (решение пользователя 2026-10-05).
 *
 * Ошибка закрывается только кнопкой «Понятно»: её нельзя не заметить.
 * Успех закрывается сам через несколько секунд, щелчком в любом месте или
 * крестиком. Успех со ссылкой («Вариант сохранён») — исключение: ссылку надо
 * успеть скопировать, поэтому `autoClose` у него выключают.
 */
const props = defineProps({
    tone: { type: String, default: 'error' },
    title: { type: String, required: true },
    text: { type: String, default: '' },
    items: { type: Array, default: () => [] },
    autoClose: { type: Boolean, default: null }
});

const emit = defineEmits(['close']);

const AUTO_CLOSE_MS = 4000;

const isError = props.tone === 'error';
const closesItself = props.autoClose ?? ! isError;

let timer = null;

function onKey(event) {
    if (event.key === 'Escape' || event.key === 'Enter') {
        event.preventDefault();
        emit('close');
    }
}

onMounted(() => {
    if (closesItself) {
        timer = setTimeout(() => emit('close'), AUTO_CLOSE_MS);
    }

    window.addEventListener('keydown', onKey);
});

onBeforeUnmount(() => {
    clearTimeout(timer);
    window.removeEventListener('keydown', onKey);
});

function onBackdrop() {
    if (! isError) {
        emit('close');
    }
}
</script>

<template>
    <div
        class="fixed inset-0 z-[60] flex items-center justify-center px-4"
        :class="isError ? 'bg-neutral-900/30' : 'bg-neutral-900/10'"
        @click.self="onBackdrop"
    >
        <div
            class="w-full max-w-[460px] overflow-hidden rounded-xl border border-neutral-200 bg-white shadow-2xl"
            role="alertdialog"
            :aria-label="title"
        >
            <div
                class="flex min-h-14 items-center gap-3 px-5 py-3 text-white"
                :class="isError ? 'bg-red-600' : 'bg-emerald-600'"
            >
                <span
                    class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-white/20 text-[15px] font-bold"
                >{{ isError ? '!' : '✓' }}</span>

                <h2 class="min-w-0 flex-1 text-[15px] font-semibold leading-snug">{{ title }}</h2>

                <button
                    v-if="! isError"
                    type="button"
                    class="-mr-1 shrink-0 rounded-md px-1.5 py-1 text-[18px] leading-none text-white/80 hover:bg-white/20 hover:text-white"
                    aria-label="Закрыть"
                    @click="emit('close')"
                >×</button>
            </div>

            <div class="p-5">
                    <p v-if="text" class="whitespace-pre-line text-neutral-700">{{ text }}</p>

                    <ul
                        v-if="items.length"
                        class="mt-2 max-h-60 list-disc space-y-1 overflow-y-auto pl-5 text-neutral-700"
                    >
                        <li v-for="item in items" :key="item">{{ item }}</li>
                    </ul>

                    <slot />
            </div>

            <div class="flex justify-end border-t border-neutral-100 bg-neutral-50 px-5 py-3">
                <button
                    type="button"
                    class="rounded-lg px-4 py-2 font-medium text-white"
                    :class="isError ? 'bg-red-600 hover:bg-red-700' : 'bg-emerald-600 hover:bg-emerald-700'"
                    @click="emit('close')"
                >Понятно</button>
            </div>
        </div>
    </div>
</template>
