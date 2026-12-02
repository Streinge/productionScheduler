<script setup>
import { onMounted, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { requestOrderLoad } from '../support/orderLoad';

// Экран между входом и первым экраном у НПР и директора: ждём новые заказы
// из 1С (решение пользователя 2026-10-05). Макета нет — уйти отсюда, пока
// идёт загрузка, некуда и незачем.
const slow = ref(false);
const error = ref(null);
const loading = ref(false);

async function load() {
    if (loading.value) return;
    loading.value = true;
    error.value = null;
    slow.value = false;
    const slowTimer = setTimeout(() => {
        slow.value = true;
    }, 8000);

    try {
        const url = await requestOrderLoad();
        router.visit(url, { replace: true });
    } catch (exception) {
        error.value = exception.message;
    } finally {
        clearTimeout(slowTimer);
        loading.value = false;
    }
}
onMounted(load);
</script>

<template>
    <div class="flex min-h-screen items-center justify-center bg-[#f6f7f9] px-4 text-[13px] text-neutral-800 antialiased">
        <div class="flex w-full max-w-[360px] flex-col items-center rounded-2xl border border-neutral-200 bg-white px-6 py-8 shadow-sm">
            <div v-if="loading" class="flex gap-1.5" aria-hidden="true">
                <span class="h-2.5 w-2.5 animate-bounce rounded-full bg-blue-600 [animation-delay:-0.3s]"></span>
                <span class="h-2.5 w-2.5 animate-bounce rounded-full bg-blue-600 [animation-delay:-0.15s]"></span>
                <span class="h-2.5 w-2.5 animate-bounce rounded-full bg-blue-600"></span>
            </div>

            <div class="mt-4 text-[15px] font-semibold text-neutral-900">{{ error ? 'Заказы не загружены' : 'Загружаются новые заказы' }}</div>
            <div v-if="! error" class="mt-1 text-center text-neutral-500">
                {{ slow ? '1С отвечает долго — подождите ещё немного' : 'Читаем 1С, это займёт несколько секунд' }}
            </div>
            <p v-if="error" role="alert" class="mt-2 text-center text-red-700">{{ error }}</p>
            <button v-if="error" type="button" class="mt-4 rounded-lg bg-blue-600 px-4 py-2 font-medium text-white" @click="load">Повторить загрузку</button>
            <a v-if="error" href="/login" class="mt-3 text-blue-700 underline">Перейти ко входу</a>
        </div>
    </div>
</template>
