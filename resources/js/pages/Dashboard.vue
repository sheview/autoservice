<script setup lang="ts">
import ColumnChart from '@/components/ColumnChart.vue';
import DayHeatmap from '@/components/DayHeatmap.vue';
import DonutChart, { type DonutSegment } from '@/components/DonutChart.vue';
import PlatformOverview from '@/components/PlatformOverview.vue';
import StackedBarList, { type StackedBarRow, type StackedBarSeries } from '@/components/StackedBarList.vue';
import StatTile, { type StatTone } from '@/components/StatTile.vue';
import TicketPriorityBadge from '@/components/TicketPriorityBadge.vue';
import TicketStatusBadge from '@/components/TicketStatusBadge.vue';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/AppLayout.vue';
import { t } from '@/lib/i18n';
import type { BreadcrumbItem, SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { AlarmClock, CalendarCheck, FileWarning, Hourglass, Inbox, PackageX, Star, UserX } from 'lucide-vue-next';
import type { Component } from 'vue';
import { computed, ref } from 'vue';

type SlaClock = 'none' | 'pending' | 'met' | 'breached' | 'paused';
type StatusCounts = Record<string, number>;

// The home page: what needs attention now, and where the work stands. Each part is null when the user may not see it.
const props = defineProps<{
    tickets: {
        open: number;
        mine: number;
        unassigned: number;
        breached: number;
        due_soon: number;
        due_soon_hours: number;
        recent: {
            ulid: string;
            ticket_no: string;
            title: string;
            status: string;
            priority: string;
            customer: string | null;
            assignee: string | null;
            sla: { response: SlaClock; resolve: SlaClock };
            resolve_due_at: string | null;
            created_at: string;
        }[];
    } | null;
    insights: {
        status: StatusCounts;
        priority: StatusCounts;
        customers: {
            rows: { id: number | null; name: string | null; total: number; status: StatusCounts }[];
            others: { count: number; total: number; status: StatusCounts } | null;
        } | null;
        workload: { id: number; name: string | null; total: number; breached: number }[] | null;
        daily: { from: string; counts: number[] };
        sla: Record<'this' | 'last', Record<'response' | 'resolve', { on_time: number; total: number }>>;
        opened: { this: number; last: number };
        oldest_unassigned: string | null;
    } | null;
    filters: { scope: 'all' | 'mine'; customer_id: number | null };
    customers: { id: number; code: string; name: string }[] | null;
    pm: { overdue: number; this_month: number; mine: number } | null;
    contracts: { expiring: number } | null;
    parts: { low: number; out: number } | null;
    surveys: { average: number | null; answered: number; sent: number } | null;
    trends: {
        year: number;
        years: number[];
        tickets: { monthly: { opened: number[]; closed: number[] }; yearly: { years: number[]; opened: number[]; closed: number[] } } | null;
        // Acquired: assets (by quantity) and parts received; a series is null when the user does not see it.
        assets: {
            monthly: { assets: number[] | null; parts: number[] | null };
            yearly: { years: number[]; assets: number[] | null; parts: number[] | null };
        } | null;
    } | null;
    // The platform's own workspace: its customer companies (null inside a company).
    platform: InstanceType<typeof PlatformOverview>['$props']['platform'] | null;
    // scope: may narrow the figures to their own work (staff).
    can: { createTicket: boolean; reports: boolean; scope: boolean };
}>();

const page = usePage<SharedData>();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('nav.dashboard'), href: route('dashboard') }];

// Colours of the open statuses and the priorities (hues of their badges, told apart by lightness too).
const STATUS_COLORS: Record<string, string> = {
    pending_review: '#ea580c',
    new: '#2563eb',
    assigned: '#a5b4fc',
    in_progress: '#f59e0b',
    on_hold: '#94a3b8',
};
const PRIORITY_COLORS: Record<string, string> = { critical: '#b91c1c', high: '#f97316', medium: '#7c3aed', low: '#94a3b8' };

// The filters the ticket links carry along.
const linkFilters = computed(() => ({
    ...(props.filters.customer_id ? { customer_id: props.filters.customer_id } : {}),
    ...(props.filters.scope === 'mine' ? { assignee: 'me' } : {}),
}));
const ticketsHref = (query: Record<string, string | number> = {}) => route('service.tickets.index', { ...linkFilters.value, ...query });

// --- filters ---------------------------------------------------------------
const applyFilters = (changes: Partial<typeof props.filters>) => {
    const next = { ...props.filters, ...changes };
    const year = props.trends && props.trends.year !== props.trends.years[0] ? { year: props.trends.year } : {};
    router.get(
        route('dashboard'),
        { ...year, ...(next.scope === 'mine' ? { scope: 'mine' } : {}), ...(next.customer_id ? { customer_id: next.customer_id } : {}) },
        { only: ['filters', 'tickets', 'insights'], preserveState: true, preserveScroll: true, replace: true },
    );
};
const pickCustomer = (event: Event) => {
    const value = (event.target as HTMLSelectElement).value;
    applyFilters({ customer_id: value ? Number(value) : null });
};

// --- durations ("35 นาที", "5 ชม.", "2 วัน") --------------------------------
const duration = (minutes: number) => {
    const m = Math.max(1, Math.round(Math.abs(minutes)));
    if (m < 60) {
        return t('dashboard.duration.minutes', { n: m });
    }
    if (m < 48 * 60) {
        return t('dashboard.duration.hours', { n: Math.floor(m / 60) });
    }
    return t('dashboard.duration.days', { n: Math.floor(m / 1440) });
};
const minutesFrom = (iso: string) => (Date.now() - new Date(iso).getTime()) / 60000;

// --- figures ---------------------------------------------------------------
interface Tile {
    key: string;
    label: string;
    value: string;
    href?: string;
    icon: Component;
    tone: StatTone;
    alert?: boolean;
    hint?: string;
}

const tiles = computed<Tile[]>(() => {
    const list: Tile[] = [];
    const tickets = props.tickets;
    const insights = props.insights;
    if (tickets) {
        list.push(
            {
                key: 'open',
                label: t('dashboard.tickets_open'),
                value: String(tickets.open),
                href: ticketsHref(),
                icon: Inbox,
                tone: 'violet',
                hint: insights ? t('dashboard.opened_month', { count: insights.opened.this, last: insights.opened.last }) : undefined,
            },
            {
                key: 'breached',
                label: t('dashboard.tickets_breached'),
                value: String(tickets.breached),
                href: ticketsHref({ sla: 'breached' }),
                icon: AlarmClock,
                tone: 'orange',
                alert: tickets.breached > 0,
                hint: tickets.breached > 0 ? t('dashboard.breached_hint') : undefined,
            },
            {
                key: 'due_soon',
                label: t('dashboard.tickets_due_soon'),
                value: String(tickets.due_soon),
                href: ticketsHref({ sla: 'due_soon' }),
                icon: Hourglass,
                tone: 'amber',
                hint: t('dashboard.due_soon_hint', { hours: tickets.due_soon_hours }),
            },
            {
                key: 'unassigned',
                label: t('dashboard.tickets_unassigned'),
                value: String(tickets.unassigned),
                href: route('service.tickets.index', {
                    assignee: 'none',
                    ...(props.filters.customer_id ? { customer_id: props.filters.customer_id } : {}),
                }),
                icon: UserX,
                tone: 'blue',
                hint: insights?.oldest_unassigned
                    ? t('dashboard.oldest_wait', { time: duration(minutesFrom(insights.oldest_unassigned)) })
                    : undefined,
            },
        );
    }
    if (props.pm) {
        list.push({
            key: 'pm',
            label: t('dashboard.pm_this_month'),
            value: String(props.pm.this_month),
            href: route('maintenance.visits.index', props.pm.overdue > 0 ? { status: 'overdue' } : {}),
            icon: CalendarCheck,
            tone: 'teal',
            hint: props.pm.overdue > 0 ? t('dashboard.pm_overdue_hint', { count: props.pm.overdue }) : undefined,
        });
    }
    return list;
});

// Figures of the other modules, under the ticket work.
const moreTiles = computed<Tile[]>(() => {
    const list: Tile[] = [];
    if (props.contracts) {
        list.push({
            key: 'contracts',
            label: t('dashboard.contracts_expiring'),
            value: String(props.contracts.expiring),
            href: route('contract.contracts.index', { phase: 'expiring' }),
            icon: FileWarning,
            tone: 'indigo',
            alert: props.contracts.expiring > 0,
        });
    }
    if (props.parts) {
        list.push({
            key: 'parts',
            label: t('dashboard.parts_low'),
            value: String(props.parts.low + props.parts.out),
            href: route('inventory.parts.index', { sort: 'qty_on_hand' }),
            icon: PackageX,
            tone: 'sky',
            alert: props.parts.out > 0,
            hint: props.parts.out > 0 ? t('dashboard.parts_out_hint', { count: props.parts.out }) : undefined,
        });
    }
    if (props.surveys) {
        list.push({
            key: 'surveys',
            label: t('dashboard.satisfaction'),
            value: props.surveys.average === null ? t('common.none') : `${props.surveys.average.toFixed(2)} / 5`,
            icon: Star,
            tone: 'emerald',
            hint: t('dashboard.survey_hint', { answered: props.surveys.answered, sent: props.surveys.sent }),
        });
    }
    return list;
});

// --- breakdowns ------------------------------------------------------------
const statusSegments = computed<DonutSegment[]>(() =>
    Object.entries(props.insights?.status ?? {}).map(([status, value]) => ({
        key: status,
        label: t(`tickets.statuses.${status}`),
        value,
        color: STATUS_COLORS[status],
        href: ticketsHref({ status }),
    })),
);

const priorities = computed(() => {
    const counts = props.insights?.priority ?? {};
    const largest = Math.max(1, ...Object.values(counts));
    return Object.entries(counts).map(([priority, value]) => ({
        key: priority,
        label: t(`tickets.priorities.${priority}`),
        value,
        width: `${(value / largest) * 100}%`,
        color: PRIORITY_COLORS[priority],
        href: ticketsHref({ priority }),
    }));
});

// On-time rates of this month, and the change from last month in points.
const rate = (clock: { on_time: number; total: number }) => (clock.total ? (clock.on_time / clock.total) * 100 : null);
const sla = computed(() => {
    const figures = props.insights?.sla;
    if (!figures) {
        return null;
    }
    const resolve = rate(figures.this.resolve);
    const last = rate(figures.last.resolve);
    return {
        resolve,
        diff: resolve !== null && last !== null ? resolve - last : null,
        clocks: (['response', 'resolve'] as const).map((key) => ({ key, ...figures.this[key], rate: rate(figures.this[key]) })),
    };
});
const percent = (value: number) => `${value.toFixed(1)}%`;

const statusSeries = computed<StackedBarSeries[]>(() =>
    Object.keys(STATUS_COLORS).map((status) => ({ key: status, label: t(`tickets.statuses.${status}`), color: STATUS_COLORS[status] })),
);
const customerRows = computed<StackedBarRow[]>(() => {
    const customers = props.insights?.customers;
    if (!customers) {
        return [];
    }
    const rows: StackedBarRow[] = customers.rows.map((row) => ({
        key: String(row.id ?? 'none'),
        label: row.id === null ? t('dashboard.no_customer') : (row.name ?? '—'),
        values: row.status,
        href: row.id !== null ? ticketsHref({ customer_id: row.id }) : undefined,
    }));
    if (customers.others) {
        rows.push({ key: 'others', label: t('dashboard.other_customers', { count: customers.others.count }), values: customers.others.status });
    }
    return rows;
});

const workload = computed(() => {
    const people = props.insights?.workload ?? [];
    const largest = Math.max(1, ...people.map((p) => p.total));
    return people.map((p) => ({
        ...p,
        name: p.name ?? '—',
        initials: (p.name ?? '?').trim().slice(0, 2),
        width: `${(p.total / largest) * 100}%`,
        href: route('service.tickets.index', { assignee: p.id, ...(props.filters.customer_id ? { customer_id: props.filters.customer_id } : {}) }),
    }));
});

// Where each watched ticket stands against its resolve time.
const slaCell = (ticket: NonNullable<typeof props.tickets>['recent'][number]) => {
    const due = ticket.resolve_due_at;
    switch (ticket.sla.resolve) {
        case 'breached':
            return { text: t('dashboard.sla_state.late', { time: due ? duration(minutesFrom(due)) : '' }), tone: 'text-rose-700 dark:text-rose-400' };
        case 'paused':
            return { text: t('dashboard.sla_state.paused'), tone: 'text-muted-foreground' };
        case 'met':
            return { text: t('dashboard.sla_state.met'), tone: 'text-teal-700 dark:text-teal-400' };
        case 'pending': {
            const left = due ? -minutesFrom(due) : Infinity;
            const soon = left <= (props.tickets?.due_soon_hours ?? 4) * 60;
            return {
                text: t('dashboard.sla_state.left', { time: duration(left) }),
                tone: soon || ticket.sla.response === 'breached' ? 'text-amber-700 dark:text-amber-400' : 'text-teal-700 dark:text-teal-400',
            };
        }
        default:
            return { text: '—', tone: 'text-muted-foreground' };
    }
};

// --- charts: one calendar year per month, or the years up to it ----------------
const period = ref<'monthly' | 'yearly'>('monthly');
const MONTHS = Array.from({ length: 12 }, (_, m) => new Date(2000, m, 1).toLocaleString('th-TH', { month: 'short' }));

const pickYear = (event: Event) => {
    const year = Number((event.target as HTMLSelectElement).value);
    const isThisYear = year === props.trends?.years[0];
    router.get(
        route('dashboard'),
        {
            ...(isThisYear ? {} : { year }),
            ...(props.filters.scope === 'mine' ? { scope: 'mine' } : {}),
            ...(props.filters.customer_id ? { customer_id: props.filters.customer_id } : {}),
        },
        { only: ['trends'], preserveState: true, preserveScroll: true, replace: true },
    );
};

const charts = computed(() => {
    const trends = props.trends;
    if (!trends) {
        return null;
    }
    const monthly = period.value === 'monthly';
    const yearly = trends.tickets?.yearly.years ?? trends.assets?.yearly.years ?? [];
    const subtitle = monthly
        ? t('dashboard.charts.monthly_of', { year: trends.year })
        : t('dashboard.charts.yearly_of', { from: yearly[0], to: yearly[yearly.length - 1] });
    const categories = monthly ? MONTHS : yearly.map(String);

    return {
        tickets: trends.tickets && {
            title: `${t('dashboard.charts.tickets')} · ${subtitle}`,
            categories,
            series: [
                { key: 'opened', label: t('dashboard.charts.opened'), values: trends.tickets[period.value].opened },
                { key: 'closed', label: t('dashboard.charts.closed'), values: trends.tickets[period.value].closed },
            ],
        },
        assets: trends.assets && {
            title: `${t('dashboard.charts.assets')} · ${subtitle}`,
            categories,
            series: (['assets', 'parts'] as const)
                .filter((kind) => trends.assets![period.value][kind] !== null)
                .map((kind) => ({
                    key: kind,
                    label: t(`dashboard.charts.acquired_${kind}`),
                    values: trends.assets![period.value][kind] as number[],
                })),
        },
    };
});

const card = 'rounded-xl border bg-card p-5 shadow-sm';
</script>

<template>
    <Head :title="t('nav.dashboard')" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="space-y-5 p-4 md:p-6">
            <!-- Header and filters -->
            <div class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p class="text-sm text-muted-foreground">
                        {{ t('dashboard.hello', { name: page.props.auth.user.name }) }} · {{ page.props.tenant?.name }}
                    </p>
                    <h1 class="text-2xl font-bold tracking-tight">{{ tickets ? t('dashboard.title') : t('nav.dashboard') }}</h1>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <div
                        v-if="tickets && can.scope"
                        class="inline-flex rounded-lg border bg-card p-0.5"
                        role="group"
                        :aria-label="t('dashboard.scope')"
                    >
                        <button
                            v-for="option in ['all', 'mine'] as const"
                            :key="option"
                            type="button"
                            class="rounded-md px-3 py-1.5 text-sm transition-colors"
                            :class="
                                filters.scope === option ? 'bg-primary font-medium text-primary-foreground' : 'text-muted-foreground hover:bg-muted'
                            "
                            :aria-pressed="filters.scope === option"
                            @click="applyFilters({ scope: option })"
                        >
                            {{ t(`dashboard.scope_${option}`) }}
                            <span v-if="option === 'mine'" class="ml-1 tabular-nums opacity-80">{{ tickets.mine }}</span>
                        </button>
                    </div>
                    <select
                        v-if="customers"
                        :value="filters.customer_id ?? ''"
                        :aria-label="t('dashboard.customer')"
                        class="shadow-xs h-9 max-w-56 rounded-md border border-input bg-card px-3 text-sm"
                        @change="pickCustomer"
                    >
                        <option value="">{{ t('dashboard.all_customers') }}</option>
                        <option v-for="customer in customers" :key="customer.id" :value="customer.id">{{ customer.name }}</option>
                    </select>
                    <Button v-if="can.reports" variant="outline" as-child>
                        <Link :href="route('reporting.reports.index')">{{ t('nav.reports') }}</Link>
                    </Button>
                    <Button v-if="can.createTicket" as-child>
                        <Link :href="route('service.tickets.create')">{{ t('tickets.create') }}</Link>
                    </Button>
                    <Button v-if="platform?.can.manage" as-child>
                        <Link :href="route('platform.tenants.create')">{{ t('tenants.create') }}</Link>
                    </Button>
                </div>
            </div>

            <!-- What needs attention now -->
            <div v-if="tiles.length" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                <StatTile
                    v-for="tile in tiles"
                    :key="tile.key"
                    :href="tile.href"
                    :label="tile.label"
                    :value="tile.value"
                    :icon="tile.icon"
                    :tone="tile.tone"
                    :alert="tile.alert"
                    :hint="tile.hint"
                />
            </div>

            <!-- Where the open work stands -->
            <div v-if="insights" class="grid gap-4 lg:grid-cols-4">
                <section :class="[card, 'space-y-4 lg:col-span-2']">
                    <div class="flex items-baseline justify-between gap-2">
                        <h2 class="font-semibold">{{ t('dashboard.by_status') }}</h2>
                        <Link :href="ticketsHref()" class="text-sm text-primary underline-offset-4 hover:underline">{{
                            t('dashboard.view_all')
                        }}</Link>
                    </div>
                    <DonutChart :segments="statusSegments" :unit="t('dashboard.tickets_unit')" :label="t('dashboard.by_status')" />
                </section>

                <section :class="[card, 'space-y-3']">
                    <h2 class="font-semibold">{{ t('dashboard.sla.title') }}</h2>
                    <template v-if="sla && sla.resolve !== null">
                        <div class="flex items-end gap-2">
                            <span class="text-4xl font-bold tabular-nums leading-none">{{ percent(sla.resolve) }}</span>
                            <span
                                v-if="sla.diff !== null && Math.abs(sla.diff) >= 0.1"
                                class="pb-1 text-sm font-medium"
                                :class="sla.diff > 0 ? 'text-teal-700 dark:text-teal-400' : 'text-rose-700 dark:text-rose-400'"
                            >
                                {{ sla.diff > 0 ? '▲' : '▼' }} {{ t('dashboard.sla.vs_last', { diff: Math.abs(sla.diff).toFixed(1) }) }}
                            </span>
                        </div>
                        <p class="text-xs text-muted-foreground">{{ t('dashboard.sla.hint') }}</p>
                    </template>
                    <p v-else class="text-sm text-muted-foreground">{{ t('dashboard.sla.none') }}</p>
                    <div v-if="sla" class="space-y-3 pt-1">
                        <div v-for="clock in sla.clocks" :key="clock.key" class="space-y-1.5">
                            <div class="flex justify-between gap-2 text-sm">
                                <span>{{ t(`dashboard.sla.${clock.key}`) }}</span>
                                <span class="font-semibold tabular-nums">{{ clock.rate === null ? '–' : percent(clock.rate) }}</span>
                            </div>
                            <div class="h-2 overflow-hidden rounded-full bg-muted">
                                <div
                                    class="h-full rounded-full"
                                    :class="clock.key === 'response' ? 'bg-primary' : 'bg-orange-500'"
                                    :style="{ width: `${clock.rate ?? 0}%` }"
                                />
                            </div>
                            <p class="text-xs text-muted-foreground">{{ t('dashboard.sla.of', { on_time: clock.on_time, total: clock.total }) }}</p>
                        </div>
                    </div>
                </section>

                <section :class="[card, 'space-y-3']">
                    <h2 class="font-semibold">{{ t('dashboard.by_priority') }}</h2>
                    <Link v-for="p in priorities" :key="p.key" :href="p.href" class="group block space-y-1.5">
                        <span class="flex justify-between gap-2 text-sm">
                            <span class="group-hover:underline">{{ p.label }}</span>
                            <span class="font-semibold tabular-nums">{{ p.value }}</span>
                        </span>
                        <span class="block h-2 overflow-hidden rounded-full bg-muted">
                            <span class="block h-full rounded-full" :style="{ width: p.width, background: p.color }" />
                        </span>
                    </Link>
                </section>
            </div>

            <!-- Over time -->
            <section v-if="trends && charts" class="space-y-3">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <h2 class="font-semibold">{{ t('dashboard.charts.title') }}</h2>
                    <div class="flex max-w-full flex-wrap items-center gap-2">
                        <div class="inline-flex rounded-md border bg-card p-0.5" role="group">
                            <button
                                v-for="option in ['monthly', 'yearly'] as const"
                                :key="option"
                                type="button"
                                class="rounded px-3 py-1 text-sm transition-colors"
                                :class="period === option ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:bg-muted'"
                                :aria-pressed="period === option"
                                @click="period = option"
                            >
                                {{ t(`dashboard.charts.${option}`) }}
                            </button>
                        </div>
                        <select
                            :value="trends.year"
                            :aria-label="t('dashboard.charts.year')"
                            class="shadow-xs h-9 rounded-md border border-input bg-card px-3 text-sm"
                            @change="pickYear"
                        >
                            <option v-for="year in trends.years" :key="year" :value="year">{{ year }}</option>
                        </select>
                    </div>
                </div>
                <div class="grid gap-4 lg:grid-cols-3">
                    <ColumnChart
                        v-if="charts.tickets"
                        v-bind="charts.tickets"
                        class="bg-card shadow-sm"
                        :class="charts.assets ? 'lg:col-span-2' : 'lg:col-span-3'"
                    />
                    <div v-if="charts.assets" class="space-y-1" :class="charts.tickets ? '' : 'lg:col-span-3'">
                        <ColumnChart v-bind="charts.assets" stacked class="bg-card shadow-sm" />
                        <p class="text-xs text-muted-foreground">{{ t('dashboard.charts.assets_hint') }}</p>
                    </div>
                </div>
            </section>

            <!-- Who and whom the open work is for -->
            <div v-if="insights && (insights.customers || insights.workload)" class="grid gap-4 lg:grid-cols-5">
                <section v-if="insights.customers" :class="[card, 'space-y-4', insights.workload ? 'lg:col-span-3' : 'lg:col-span-5']">
                    <div>
                        <h2 class="font-semibold">{{ t('dashboard.by_customer') }}</h2>
                        <p class="text-sm text-muted-foreground">{{ t('dashboard.by_customer_hint') }}</p>
                    </div>
                    <StackedBarList v-if="customerRows.length" :series="statusSeries" :rows="customerRows" />
                    <p v-else class="py-6 text-center text-sm text-muted-foreground">{{ t('dashboard.no_open_tickets') }}</p>
                </section>

                <section v-if="insights.workload" :class="[card, 'space-y-3', insights.customers ? 'lg:col-span-2' : 'lg:col-span-5']">
                    <div class="flex items-baseline justify-between gap-2">
                        <h2 class="font-semibold">{{ t('dashboard.workload') }}</h2>
                        <span class="text-xs text-muted-foreground">{{ t('dashboard.workload_hint') }}</span>
                    </div>
                    <Link v-for="person in workload" :key="person.id" :href="person.href" class="group flex items-center gap-3">
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-full bg-primary/10 text-xs font-semibold text-primary"
                            aria-hidden="true"
                        >
                            {{ person.initials }}
                        </span>
                        <span class="min-w-0 flex-1 space-y-1">
                            <span class="flex justify-between gap-2 text-sm">
                                <span class="truncate group-hover:underline">{{ person.name }}</span>
                                <span v-if="person.breached" class="shrink-0 text-xs font-medium text-rose-700 dark:text-rose-400">
                                    {{ t('dashboard.breached_count', { count: person.breached }) }}
                                </span>
                            </span>
                            <span class="block h-1.5 overflow-hidden rounded-full bg-muted">
                                <span
                                    class="block h-full rounded-full"
                                    :class="person.breached ? 'bg-orange-500' : 'bg-primary'"
                                    :style="{ width: person.width }"
                                />
                            </span>
                        </span>
                        <span class="w-6 shrink-0 text-right font-semibold tabular-nums">{{ person.total }}</span>
                    </Link>
                    <p v-if="!workload.length" class="py-6 text-center text-sm text-muted-foreground">{{ t('dashboard.empty') }}</p>
                </section>
            </div>

            <!-- Tickets to keep an eye on, and the daily load -->
            <div v-if="tickets" class="grid gap-4 lg:grid-cols-5">
                <section :class="[card, 'min-w-0 space-y-3', insights ? 'lg:col-span-3' : 'lg:col-span-5']">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <div>
                            <h2 class="font-semibold">{{ t('dashboard.watch') }}</h2>
                            <p class="text-sm text-muted-foreground">{{ t('dashboard.watch_hint') }}</p>
                        </div>
                        <Link :href="ticketsHref()" class="text-sm text-primary underline-offset-4 hover:underline">{{
                            t('dashboard.view_all')
                        }}</Link>
                    </div>
                    <div v-if="tickets.recent.length" class="-mx-2 overflow-x-auto">
                        <table class="w-full min-w-[640px] text-sm">
                            <thead>
                                <tr class="border-b text-left text-xs text-muted-foreground">
                                    <th class="px-2 py-2 font-medium">{{ t('dashboard.columns.no') }}</th>
                                    <th class="px-2 py-2 font-medium">{{ t('dashboard.columns.title') }}</th>
                                    <th class="px-2 py-2 font-medium">{{ t('dashboard.columns.priority') }}</th>
                                    <th class="px-2 py-2 font-medium">{{ t('dashboard.columns.status') }}</th>
                                    <th class="px-2 py-2 font-medium">{{ t('dashboard.columns.sla') }}</th>
                                    <th class="px-2 py-2 font-medium">{{ t('dashboard.columns.assignee') }}</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="ticket in tickets.recent" :key="ticket.ulid" class="border-b last:border-0 hover:bg-muted/40">
                                    <td class="whitespace-nowrap px-2 py-2.5 font-mono text-xs text-muted-foreground">
                                        <Link :href="route('service.tickets.show', ticket.ulid)" class="hover:underline">{{ ticket.ticket_no }}</Link>
                                    </td>
                                    <td class="px-2 py-2.5">
                                        <Link :href="route('service.tickets.show', ticket.ulid)" class="font-medium hover:underline">{{
                                            ticket.title
                                        }}</Link>
                                        <div v-if="ticket.customer" class="text-xs text-muted-foreground">{{ ticket.customer }}</div>
                                    </td>
                                    <td class="px-2 py-2.5"><TicketPriorityBadge :priority="ticket.priority" /></td>
                                    <td class="px-2 py-2.5"><TicketStatusBadge :status="ticket.status" /></td>
                                    <td class="whitespace-nowrap px-2 py-2.5 font-medium" :class="slaCell(ticket).tone">
                                        {{ slaCell(ticket).text }}
                                    </td>
                                    <td class="whitespace-nowrap px-2 py-2.5 text-muted-foreground">{{ ticket.assignee ?? '—' }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p v-else class="py-8 text-center text-sm text-muted-foreground">{{ t('dashboard.no_open_tickets') }}</p>
                </section>

                <section v-if="insights" :class="[card, 'space-y-3 lg:col-span-2']">
                    <div class="flex items-baseline justify-between gap-2">
                        <h2 class="font-semibold">{{ t('dashboard.daily') }}</h2>
                        <span class="text-xs text-muted-foreground">{{ t('dashboard.daily_hint') }}</span>
                    </div>
                    <DayHeatmap :from="insights.daily.from" :counts="insights.daily.counts" />
                </section>
            </div>

            <!-- The other modules -->
            <div v-if="moreTiles.length" class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <StatTile
                    v-for="tile in moreTiles"
                    :key="tile.key"
                    :href="tile.href"
                    :label="tile.label"
                    :value="tile.value"
                    :icon="tile.icon"
                    :tone="tile.tone"
                    :alert="tile.alert"
                    :hint="tile.hint"
                />
            </div>

            <PlatformOverview v-if="platform" :platform="platform" />

            <p
                v-else-if="!tiles.length && !moreTiles.length && !tickets"
                class="rounded-md border px-4 py-8 text-center text-sm text-muted-foreground"
            >
                {{ page.props.tenant?.is_platform ? t('dashboard.platform_hint') : t('dashboard.nothing') }}
            </p>
        </div>
    </AppLayout>
</template>
