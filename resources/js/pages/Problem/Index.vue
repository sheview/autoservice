<script setup lang="ts">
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
    problem_no: string;
    title: string;
    priority: string;
    status: string;
    has_workaround: boolean;
    owner: string | null;
    tickets_count: number;
    created_at: string;
}

// Found by the system: a device with many tickets, or a critical ticket, with no problem yet.
interface Suggestion {
    kind: 'repeat' | 'critical';
    count: number;
    device: string | null;
    serial: string | null;
    ticket: { ulid: string; ticket_no: string; title: string; customer: string | null };
}

interface Filters {
    search: string;
    status: string;
    priority: string | null;
    owner: string | null;
    sort: string;
    direction: 'asc' | 'desc';
    [key: string]: unknown;
}

const props = defineProps<{
    problems: Paginated<Row>;
    suggestions: Suggestion[];
    filters: Filters;
    statuses: string[];
    priorities: string[];
    can: { create: boolean };
}>();

const page = usePage<SharedData>();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('problems.title'), href: route('problem.problems.index') }];
const filters = useListFilters('problem.problems.index', { ...props.filters });
const sortBy = (column: string) => {
    filters.direction = filters.sort === column && filters.direction === 'desc' ? 'asc' : 'desc';
    filters.sort = column;
};
const selectClass = 'h-9 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';
const columns: { label: string; sort?: string }[] = [
    { label: t('problems.number'), sort: 'problem_no' },
    { label: t('problems.priority'), sort: 'priority' },
    { label: t('problems.tickets_count') },
    { label: t('problems.owner') },
    { label: t('common.status') },
    { label: t('problems.opened_at'), sort: 'created_at' },
];
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('problems.title')" />

        <div class="space-y-6 p-4">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <Heading :title="t('problems.title')" :description="t('problems.description')" />
                <Button v-if="can.create" as-child>
                    <Link :href="route('problem.problems.create')">{{ t('problems.create') }}</Link>
                </Button>
            </div>

            <p v-if="page.props.flash.success" class="rounded-md bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-200">
                {{ page.props.flash.success }}
            </p>

            <SuggestionList v-slot="{ item }" :title="t('problems.suggest.title')" :items="suggestions">
                <div class="min-w-0 space-y-0.5">
                    <p>
                        <span class="font-medium">{{ item.device ?? item.ticket.title }}</span>
                        <span v-if="item.serial" class="text-muted-foreground"> · S/N {{ item.serial }}</span>
                        <span v-if="item.ticket.customer" class="text-muted-foreground"> · {{ item.ticket.customer }}</span>
                    </p>
                    <p class="font-medium text-red-600 dark:text-red-400">{{ t(`problems.suggest.${item.kind}`, { count: item.count }) }}</p>
                    <p class="text-muted-foreground">
                        {{ t('problems.suggest.latest') }}
                        <Link :href="route('service.tickets.show', item.ticket.ulid)" class="font-mono text-primary hover:underline">{{
                            item.ticket.ticket_no
                        }}</Link>
                        {{ item.ticket.title }}
                    </p>
                </div>
                <Button size="sm" as-child>
                    <Link :href="route('problem.problems.create', { ticket: item.ticket.ulid })">{{ t('problems.create') }}</Link>
                </Button>
            </SuggestionList>

            <div class="flex flex-wrap items-center gap-3">
                <Input v-model="filters.search" type="search" class="max-w-xs" :placeholder="t('problems.search')" />
                <select v-model="filters.status" :class="selectClass" :aria-label="t('common.status')">
                    <option value="active">{{ t('problems.active') }}</option>
                    <option value="known">{{ t('problems.known') }}</option>
                    <option value="all">{{ t('problems.all_statuses') }}</option>
                    <option v-for="status in statuses" :key="status" :value="status">{{ t(`problems.statuses.${status}`) }}</option>
                </select>
                <select v-model="filters.priority" :class="selectClass" :aria-label="t('problems.priority')">
                    <option :value="null">{{ t('problems.all_priorities') }}</option>
                    <option v-for="priority in priorities" :key="priority" :value="priority">{{ t(`tickets.priorities.${priority}`) }}</option>
                </select>
                <select v-model="filters.owner" :class="selectClass" :aria-label="t('problems.owner')">
                    <option :value="null">{{ t('problems.all_owners') }}</option>
                    <option value="me">{{ t('problems.owner_me') }}</option>
                    <option value="none">{{ t('problems.owner_none') }}</option>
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
                        <tr v-for="row in problems.data" :key="row.ulid" class="border-t align-top">
                            <td class="px-4 py-2">
                                <Link :href="route('problem.problems.show', row.ulid)" class="font-mono text-primary hover:underline">{{
                                    row.problem_no
                                }}</Link>
                                <div>{{ row.title }}</div>
                                <div v-if="row.has_workaround" class="text-xs text-muted-foreground">{{ t('problems.has_workaround') }}</div>
                            </td>
                            <td class="px-4 py-2"><TicketPriorityBadge :priority="row.priority" /></td>
                            <td class="px-4 py-2 tabular-nums">{{ row.tickets_count }}</td>
                            <td class="px-4 py-2">{{ row.owner ?? t('common.none') }}</td>
                            <td class="px-4 py-2"><ProblemStatusBadge :status="row.status" /></td>
                            <td class="whitespace-nowrap px-4 py-2">{{ dateTime(row.created_at) }}</td>
                        </tr>
                        <tr v-if="problems.data.length === 0">
                            <td :colspan="columns.length" class="px-4 py-8 text-center text-muted-foreground">{{ t('problems.none') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <Pagination :paginator="problems" />
        </div>
    </AppLayout>
</template>
