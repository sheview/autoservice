<script setup lang="ts">
import ChangeStatusBadge from '@/components/ChangeStatusBadge.vue';
import Heading from '@/components/Heading.vue';
import Pagination from '@/components/Pagination.vue';
import ProblemStatusBadge from '@/components/ProblemStatusBadge.vue';
import SuggestionList from '@/components/SuggestionList.vue';
import TicketPriorityBadge from '@/components/TicketPriorityBadge.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useListFilters } from '@/composables/useListFilters';
import AppLayout from '@/layouts/AppLayout.vue';
import { dateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import type { BreadcrumbItem, Paginated, SharedData } from '@/types';
import { Head, Link, usePage } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp } from 'lucide-vue-next';

interface Row {
    ulid: string;
    change_no: string;
    title: string;
    type: string;
    risk: string;
    status: string;
    result: string | null;
    implementer: string | null;
    planned_start_at: string;
}

interface Filters {
    search: string;
    status: string;
    type: string | null;
    risk: string | null;
    sort: string;
    direction: 'asc' | 'desc';
    [key: string]: unknown;
}

const props = defineProps<{
    changes: Paginated<Row>;
    // Problems whose cause is known, with no change running to fix them.
    suggestions: { ulid: string; problem_no: string; title: string; priority: string; status: string; root_cause: string | null }[];
    filters: Filters;
    statuses: string[];
    types: string[];
    risks: string[];
    can: { create: boolean };
}>();

const page = usePage<SharedData>();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('changes.title'), href: route('change.changes.index') }];
const filters = useListFilters('change.changes.index', { ...props.filters });
const sortBy = (column: string) => {
    filters.direction = filters.sort === column && filters.direction === 'desc' ? 'asc' : 'desc';
    filters.sort = column;
};
const selectClass = 'h-9 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';
const columns: { label: string; sort?: string }[] = [
    { label: t('changes.number'), sort: 'change_no' },
    { label: t('changes.type') },
    { label: t('changes.risk') },
    { label: t('changes.planned'), sort: 'planned_start_at' },
    { label: t('changes.implementer') },
    { label: t('common.status') },
];
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('changes.title')" />

        <div class="space-y-6 p-4">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <Heading :title="t('changes.title')" :description="t('changes.description')" />
                <Button v-if="can.create" as-child>
                    <Link :href="route('change.changes.create')">{{ t('changes.create') }}</Link>
                </Button>
            </div>

            <p v-if="page.props.flash.success" class="rounded-md bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-200">
                {{ page.props.flash.success }}
            </p>

            <SuggestionList v-slot="{ item }" :title="t('changes.suggest_title')" :items="suggestions">
                <div class="min-w-0 space-y-0.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <Link :href="route('problem.problems.show', item.ulid)" class="font-mono text-primary hover:underline">{{
                            item.problem_no
                        }}</Link>
                        <ProblemStatusBadge :status="item.status" />
                        <TicketPriorityBadge :priority="item.priority" />
                    </div>
                    <p class="font-medium">{{ item.title }}</p>
                    <p v-if="item.root_cause" class="line-clamp-2 text-muted-foreground">{{ t('problems.root_cause') }}: {{ item.root_cause }}</p>
                </div>
                <Button size="sm" as-child>
                    <Link :href="route('change.changes.create', { problem: item.ulid })">{{ t('changes.create') }}</Link>
                </Button>
            </SuggestionList>

            <div class="flex flex-wrap items-center gap-3">
                <Input v-model="filters.search" type="search" class="max-w-xs" :placeholder="t('changes.search')" />
                <select v-model="filters.status" :class="selectClass" :aria-label="t('common.status')">
                    <option value="active">{{ t('changes.active') }}</option>
                    <option value="all">{{ t('changes.all_statuses') }}</option>
                    <option v-for="status in statuses" :key="status" :value="status">{{ t(`changes.statuses.${status}`) }}</option>
                </select>
                <select v-model="filters.type" :class="selectClass" :aria-label="t('changes.type')">
                    <option :value="null">{{ t('changes.all_types') }}</option>
                    <option v-for="type in types" :key="type" :value="type">{{ t(`changes.types.${type}`) }}</option>
                </select>
                <select v-model="filters.risk" :class="selectClass" :aria-label="t('changes.risk')">
                    <option :value="null">{{ t('changes.all_risks') }}</option>
                    <option v-for="risk in risks" :key="risk" :value="risk">{{ t(`changes.risks.${risk}`) }}</option>
                </select>
            </div>

            <div class="overflow-x-auto rounded-md border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left">
                        <tr>
                            <th v-for="column in columns" :key="column.label" class="whitespace-nowrap px-4 py-2 font-medium">
                                <button v-if="column.sort" type="button" class="inline-flex items-center gap-1" @click="sortBy(column.sort)">
                                    {{ column.label }}
                                    <component
                                        :is="filters.direction === 'asc' ? ArrowUp : ArrowDown"
                                        v-if="filters.sort === column.sort"
                                        class="size-3"
                                    />
                                </button>
                                <template v-else>{{ column.label }}</template>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in changes.data" :key="row.ulid" class="border-t align-top">
                            <td class="px-4 py-2">
                                <Link :href="route('change.changes.show', row.ulid)" class="font-mono text-primary hover:underline">{{
                                    row.change_no
                                }}</Link>
                                <div>{{ row.title }}</div>
                            </td>
                            <td class="px-4 py-2" :class="row.type === 'emergency' ? 'font-medium text-red-600' : ''">
                                {{ t(`changes.types.${row.type}`) }}
                            </td>
                            <td class="px-4 py-2" :class="row.risk === 'high' ? 'font-medium text-red-600' : ''">
                                {{ t(`changes.risks.${row.risk}`) }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-2">{{ dateTime(row.planned_start_at) }}</td>
                            <td class="px-4 py-2">{{ row.implementer ?? t('common.none') }}</td>
                            <td class="px-4 py-2">
                                <ChangeStatusBadge :status="row.status" />
                                <div v-if="row.result" class="mt-1 text-xs text-muted-foreground">{{ t(`changes.results.${row.result}`) }}</div>
                            </td>
                        </tr>
                        <tr v-if="changes.data.length === 0">
                            <td :colspan="columns.length" class="px-4 py-8 text-center text-muted-foreground">{{ t('changes.none') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <Pagination :paginator="changes" />
        </div>
    </AppLayout>
</template>
