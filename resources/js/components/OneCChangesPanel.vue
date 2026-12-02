<script setup>
import { isRefreshed } from '../support/refreshes';

defineProps({
    orders: { type: Array, default: () => [] },
    refreshes: { type: Array, default: () => [] },
    planning: Boolean,
    busyByOther: Boolean,
    plannerName: String,
    saving: Boolean,
    refreshingId: { type: Number, default: null }
});
defineEmits(['start', 'refresh', 'close']);
</script>

<template>
    <div v-if="orders.length" class="fixed inset-0 z-50 flex items-center justify-center bg-neutral-900/30 px-4" role="dialog" aria-modal="true" aria-labelledby="onec-changes-title">
        <section class="max-h-[80vh] min-w-0 w-full max-w-[700px] overflow-y-auto rounded-xl bg-white p-5 shadow-xl [overflow-wrap:anywhere]">
            <h2 id="onec-changes-title" class="font-semibold text-amber-950">План неактуален: заказы изменены в 1С</h2>
            <p v-if="busyByOther" class="mt-1 text-amber-900">
                Есть расхождения с 1С. Войти в режим планирования нельзя: он заблокирован пользователем {{ plannerName }}.
            </p>
            <p v-else class="mt-1 text-amber-900">
                Обновляйте заказы по одному. План можно сохранить с оставшимися расхождениями — они появятся при следующем входе.
            </p>
            <button v-if="! planning && ! busyByOther" type="button" class="mt-2 rounded-lg border border-amber-400 px-3 py-1.5 font-semibold" @click="$emit('start')">
                Войти в режим планирования
            </button>
            <article v-for="order in orders" :key="order.id" class="mt-2 flex flex-col items-start gap-4 rounded-lg border border-amber-200 bg-white px-3 py-2 sm:flex-row">
                <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap gap-x-3">
                        <span class="font-semibold">{{ order.key }}</span>
                        <span>{{ order.counterparty }}</span>
                        <span class="text-neutral-500">{{ order.changedAt }}</span>
                    </div>
                    <div class="text-xs text-neutral-500">Было → стало в 1С</div>
                    <div v-for="(line, index) in order.lines" :key="index" class="break-words text-neutral-700">{{ line }}</div>
                    <div v-if="isRefreshed(refreshes, order.id)" class="font-medium text-blue-700">Обновлён — сохраните план</div>
                </div>
                <button type="button" class="shrink-0 rounded-lg bg-blue-600 px-3 py-2 font-medium text-white disabled:bg-neutral-200 disabled:text-neutral-500"
                    :disabled="! planning || saving || refreshingId !== null || isRefreshed(refreshes, order.id)"
                    @click="$emit('refresh', order)">
                    {{ refreshingId === order.id ? 'Обновляем…' : isRefreshed(refreshes, order.id) ? 'Обновлён' : 'Обновить' }}
                </button>
            </article>
            <div class="mt-4 flex justify-end">
                <button type="button" class="rounded-lg bg-blue-600 px-3.5 py-2 font-medium text-white disabled:bg-neutral-200" :disabled="refreshingId !== null" @click="$emit('close')">Перейти к плану</button>
            </div>
        </section>
    </div>
</template>
