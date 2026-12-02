<script setup>
const emit = defineEmits(['confirm', 'cancel']);
</script>

<template>
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/20" @click.self="emit('cancel')">
        <div class="w-[340px] rounded-xl border border-neutral-200 bg-white p-4 shadow-lg">
            <h2 class="font-semibold text-neutral-900">У вас есть несохранённые изменения</h2>
            <p class="mt-1 text-neutral-600">Вы уверены, что хотите выйти?</p>

            <div class="mt-4 flex justify-end gap-2">
                <button
                    type="button"
                    class="rounded-lg border border-neutral-200 px-3 py-1.5 font-medium text-neutral-700 hover:bg-neutral-50"
                    @click="emit('cancel')"
                >Остаться</button>
                <button
                    type="button"
                    class="rounded-lg border border-red-200 px-3 py-1.5 font-medium text-red-600 hover:bg-red-50"
                    @click="emit('confirm')"
                >Выйти</button>
            </div>
        </div>
    </div>
</template>
