<script setup lang="ts" generic="T">
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { TriangleAlert } from 'lucide-vue-next';
import { computed, ref } from 'vue';

/** What the system found that should be acted on, above a list; the first few, the rest on request. */
const props = defineProps<{ title: string; items: T[] }>();

const FIRST = 5;
const all = ref(false);
const shown = computed(() => (all.value ? props.items : props.items.slice(0, FIRST)));
</script>

<template>
    <section v-if="items.length" class="rounded-md border border-amber-300 text-sm dark:border-amber-800">
        <h3 class="flex items-center gap-2 rounded-t-md bg-amber-50 px-4 py-2 font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200">
            <TriangleAlert class="size-4 shrink-0" />
            {{ title }} ({{ items.length }})
        </h3>
        <ul class="divide-y">
            <li v-for="(item, index) in shown" :key="index" class="flex flex-wrap items-center justify-between gap-3 px-4 py-3">
                <slot :item="item" />
            </li>
        </ul>
        <div v-if="items.length > FIRST" class="border-t px-4 py-2">
            <Button size="sm" variant="ghost" @click="all = !all">
                {{ all ? t('problems.suggest.less') : t('problems.suggest.more', { count: items.length - FIRST }) }}
            </Button>
        </div>
    </section>
</template>
