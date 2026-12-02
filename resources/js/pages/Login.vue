<script setup>
import { useForm } from '@inertiajs/vue3';

defineProps({ idleLogout: { type: Boolean, default: false } });

// Макета у экрана входа нет вовсе: меню и шапка там ни к чему.
const form = useForm({
    login: '',
    password: '',
    remember: false
});

function submit() {
    form.post('/login', {
        onFinish: () => form.reset('password')
    });
}
</script>

<template>
    <div class="flex min-h-screen items-center justify-center bg-[#f6f7f9] px-4 text-[13px] text-neutral-800 antialiased">
        <div class="w-full max-w-[360px]">
            <div class="mb-6 flex items-center justify-center gap-2 text-[15px] font-semibold text-neutral-900">
                <span class="flex h-7 w-7 items-center justify-center rounded-md bg-blue-600 text-[12px] font-bold text-white">П</span>
                План производства
            </div>

            <form
                class="rounded-2xl border border-neutral-200 bg-white p-5 shadow-sm"
                @submit.prevent="submit"
            >
                <p v-if="idleLogout" class="mb-4 rounded-lg bg-amber-50 px-3 py-2 text-amber-900">
                    Вы вышли из системы после 10 минут бездействия. Войдите снова, чтобы обновить заказы.
                </p>
                <label class="block">
                    <span class="text-neutral-600">Логин</span>
                    <input
                        v-model="form.login"
                        type="text"
                        autocomplete="username"
                        autofocus
                        class="mt-1 w-full rounded-lg border border-neutral-200 px-3 py-2 outline-none focus:border-blue-400"
                    >
                </label>

                <label class="mt-3 block">
                    <span class="text-neutral-600">Пароль</span>
                    <input
                        v-model="form.password"
                        type="password"
                        autocomplete="current-password"
                        class="mt-1 w-full rounded-lg border border-neutral-200 px-3 py-2 outline-none focus:border-blue-400"
                    >
                </label>

                <p v-if="form.errors.login" class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-red-700">
                    {{ form.errors.login }}
                </p>

                <label class="mt-3 flex items-center gap-2 text-neutral-600">
                    <input v-model="form.remember" type="checkbox" class="h-4 w-4">
                    Запомнить меня
                </label>

                <button
                    type="submit"
                    class="mt-4 w-full rounded-lg bg-blue-600 py-2 font-medium text-white hover:bg-blue-700 disabled:opacity-60"
                    :disabled="form.processing"
                >Войти</button>
            </form>

            <p class="mt-4 text-center text-[12px] text-neutral-400">
                Доступ выдаёт администратор
            </p>
        </div>
    </div>
</template>
