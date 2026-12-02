<script setup>
import { Link } from '@inertiajs/vue3';
import AppLayout from '../layouts/AppLayout.vue';

defineOptions({ layout: AppLayout });

defineProps({
    variants: {
        type: Array,
        required: true
    }
});
</script>

<template>
    <div class="mx-auto max-w-[1100px] px-6 py-6">
        <h1 class="text-[17px] font-semibold text-neutral-900">История согласований</h1>
        <p class="mt-1 text-neutral-500">
            Варианты плана, с которыми согласились менеджеры и которые утвердил начальник производства.
        </p>

        <div v-if="variants.length === 0" class="mt-6 rounded-xl border border-neutral-200 bg-white px-4 py-6 text-neutral-400">
            Согласованных изменений пока не было
        </div>

        <div class="mt-4 flex flex-col gap-3">
            <article
                v-for="variant in variants"
                :key="variant.id"
                class="rounded-xl border border-neutral-200 bg-white p-4"
            >
                <div class="flex items-center gap-3">
                    <span class="font-semibold text-neutral-900">{{ variant.title }}</span>
                    <span
                        v-if="variant.isCurrent"
                        class="rounded-md bg-emerald-100 px-2 py-0.5 text-[12px] text-emerald-900"
                    >действующий план</span>

                    <Link
                        :href="variant.url"
                        class="ml-auto rounded-lg border border-violet-200 px-3 py-1.5 font-medium text-violet-700 hover:bg-violet-50"
                    >Открыть диаграмму</Link>
                </div>

                <div class="mt-2 grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 text-neutral-700">
                    <span class="text-neutral-400">Предложил</span>
                    <span>{{ variant.authorName ?? '—' }}, {{ variant.createdAt }}</span>

                    <span class="text-neutral-400">Согласились</span>
                    <span class="flex flex-wrap gap-1.5">
                        <span
                            v-for="person in variant.coordinators"
                            :key="person.name"
                            class="rounded-md bg-neutral-100 px-2 py-0.5 text-[12px]"
                        >{{ person.name }}<template v-if="person.agreedAt">, {{ person.agreedAt }}</template><template v-if="person.markedByName"> (отметил {{ person.markedByName }})</template></span>
                    </span>

                    <span class="text-neutral-400">Утвердил</span>
                    <span>{{ variant.approverName ?? '—' }}, {{ variant.approvedAt }}</span>
                </div>
            </article>
        </div>
    </div>
</template>
