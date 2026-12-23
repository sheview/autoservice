<script setup lang="ts">
import ColumnChart from '@/components/ColumnChart.vue';
import DonutChart, { type DonutSegment } from '@/components/DonutChart.vue';
import StatTile from '@/components/StatTile.vue';
import { Button } from '@/components/ui/button';
import { dateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { Link, router } from '@inertiajs/vue3';
import { AlarmClock, Building2, CircleCheck, Hourglass, Inbox, TicketPlus, TriangleAlert, Users } from 'lucide-vue-next';
import { computed } from 'vue';

interface Company {
    ulid: string;
    name: string;
    subdomain: string;
    status: string;
    is_sample: boolean;
    created_at: string | null;
    subscription: { state: string; ends_on: string | null; days_left: number | null };
    usage: { users: number; open: number; breached: number; opened_month: number; last_ticket_at: string | null };
}

/**
 * The platform's home page: the customer companies at a glance, how much they use the system, the
 * ones to renew, and a warning when the backups do not work.
 */
const props = defineProps<{
    platform: {
        counts: Record<'total' | 'active' | 'expiring' | 'grace' | 'locked' | 'not_started' | 'suspended', number>;
        usage: Record<'users' | 'open' | 'breached' | 'opened_month' | 'opened_last_month', number>;
        trend: { months: string[]; opened: number[]; closed: number[] };
        companies: Company[];
        renewals: Company[];
        watch_days: number;
        backup: { state: 'ok' | 'failing' | 'late' | 'never'; last_success_at: string | null } | null;
        can: { manage: boolean };
    };
}>();

const card = 'rounded-xl border bg-card p-5 shadow-sm';

const tiles = computed(() => {
    const { counts, usage, renewals, watch_days } = props.platform;
    return [
        {
            key: 'total',
            label: t('dashboard.platform.total'),
            value: counts.total,
            hint: t('dashboard.platform.companies_hint', { active: counts.active }),
            icon: Building2,
            tone: 'violet' as const,
            href: route('platform.impersonation.index'),
        },
        { key: 'users', label: t('dashboard.platform.users'), value: usage.users.toLocaleString(), icon: Users, tone: 'blue' as const },
        { key: 'open', label: t('dashboard.platform.open_tickets'), value: usage.open.toLocaleString(), icon: Inbox, tone: 'indigo' as const },
        {
            key: 'breached',
            label: t('dashboard.platform.breached'),
            value: usage.breached.toLocaleString(),
            icon: AlarmClock,
            tone: 'rose' as const,
            alert: usage.breached > 0,
        },
        {
            key: 'opened',
            label: t('dashboard.platform.opened_month'),
            value: usage.opened_month.toLocaleString(),
            hint: t('dashboard.platform.last_month', { count: usage.opened_last_month.toLocaleString() }),
            icon: TicketPlus,
            tone: 'teal' as const,
        },
        {
            key: 'renew',
            label: t('dashboard.platform.to_renew'),
            value: renewals.length,
            hint: t('dashboard.platform.to_renew_hint', { days: watch_days }),
            icon: Hourglass,
            tone: 'amber' as const,
            alert: counts.grace + counts.locked > 0,
        },
    ];
});

// Status colours (good, warning, serious, critical), always beside their name in the legend.
const states = computed<DonutSegment[]>(() => {
    const c = props.platform.counts;
    return [
        { key: 'active', label: t('dashboard.platform.state_active'), value: c.active, color: '#0aac23' },
        { key: 'expiring', label: t('dashboard.platform.expiring', { days: 30 }), value: c.expiring, color: '#fbb315' },
        { key: 'grace', label: t('dashboard.platform.grace'), value: c.grace, color: '#f18a59' },
        { key: 'locked', label: t('dashboard.platform.locked'), value: c.locked, color: '#dc3c3d' },
        { key: 'not_started', label: t('dashboard.platform.not_started'), value: c.not_started, color: '#94a3b8' },
    ].filter((state) => state.value > 0);
});

const months = computed(() =>
    props.platform.trend.months.map((month) =>
        new Intl.DateTimeFormat('th-TH-u-ca-gregory', { month: 'short' }).format(new Date(`${month}-01T00:00:00`)),
    ),
);
const series = computed(() => [
    { key: 'opened', label: t('dashboard.charts.opened'), values: props.platform.trend.opened },
    { key: 'closed', label: t('dashboard.charts.closed'), values: props.platform.trend.closed },
]);

const mostOpen = computed(() => Math.max(1, ...props.platform.companies.map((company) => company.usage.open)));

const stateClass: Record<string, string> = {
    active: 'bg-green-100 text-green-800 dark:bg-green-950 dark:text-green-200',
    unlimited: 'bg-muted text-muted-foreground',
    not_started: 'bg-blue-100 text-blue-800 dark:bg-blue-950 dark:text-blue-200',
    expiring: 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-200',
    grace: 'bg-orange-100 text-orange-800 dark:bg-orange-950 dark:text-orange-200',
    locked: 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200',
};

const daysText = (days: number | null) =>
    days === null
        ? '-'
        : days > 0
          ? t('dashboard.platform.days_left_value', { days })
          : days === 0
            ? t('dashboard.platform.today')
            : t('dashboard.platform.days_ago', { days: -days });

const enter = (company: Company) => router.post(route('platform.impersonation.store', company.ulid));
</script>

<template>
    <div class="space-y-4">
        <div
            v-if="platform.backup && platform.backup.state !== 'ok'"
            class="flex flex-wrap items-center gap-3 rounded-xl border border-red-200 bg-red-50 px-5 py-3 text-sm text-red-900 dark:border-red-900 dark:bg-red-950 dark:text-red-100"
            role="alert"
        >
            <TriangleAlert class="size-5 shrink-0" />
            <div class="min-w-0 flex-1">
                <p class="font-semibold">{{ t(`dashboard.platform.backup.${platform.backup.state}`) }}</p>
                <p class="text-xs opacity-80">
                    {{
                        platform.backup.last_success_at
                            ? t('dashboard.platform.backup.last', { date: dateTime(platform.backup.last_success_at) })
                            : t('dashboard.platform.backup.no_last')
                    }}
                </p>
            </div>
            <Button size="sm" variant="outline" as-child>
                <Link :href="route('platform.backups.index')">{{ t('dashboard.platform.backup.open') }}</Link>
            </Button>
        </div>

        <div class="space-y-2">
            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-6">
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
            <p class="text-xs text-muted-foreground">{{ t('dashboard.platform.usage_hint') }}</p>
        </div>

        <div class="grid gap-4 lg:grid-cols-3">
            <ColumnChart
                class="rounded-xl bg-card p-5 shadow-sm lg:col-span-2"
                :title="t('dashboard.platform.trend')"
                :categories="months"
                :series="series"
            />
            <section :class="[card, 'space-y-4']">
                <h2 class="font-semibold">{{ t('dashboard.platform.states_title') }}</h2>
                <DonutChart :segments="states" :unit="t('dashboard.platform.companies_unit')" :label="t('dashboard.platform.states_title')" />
                <p v-if="platform.counts.suspended" class="text-xs text-muted-foreground">
                    {{ t('dashboard.platform.suspended_note', { count: platform.counts.suspended }) }}
                </p>
            </section>
        </div>

        <div class="grid gap-4 xl:grid-cols-3">
            <!-- How much each company uses it -->
            <section :class="[card, 'min-w-0 space-y-3 xl:col-span-2']">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <div>
                        <h2 class="font-semibold">{{ t('dashboard.platform.busiest') }}</h2>
                        <p class="text-sm text-muted-foreground">{{ t('dashboard.platform.busiest_hint') }}</p>
                    </div>
                    <Link :href="route('platform.impersonation.index')" class="text-sm text-primary underline-offset-4 hover:underline">
                        {{ t('dashboard.platform.all_companies') }}
                    </Link>
                </div>
                <div class="relative -mx-2 overflow-x-auto">
                    <table class="w-full min-w-[720px] text-sm">
                        <thead>
                            <tr class="border-b text-left text-xs text-muted-foreground">
                                <th class="px-2 py-2 font-medium">{{ t('dashboard.platform.company') }}</th>
                                <th class="px-2 py-2 font-medium">{{ t('dashboard.platform.open_tickets') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ t('dashboard.platform.breached') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ t('dashboard.platform.this_month') }}</th>
                                <th class="px-2 py-2 text-right font-medium">{{ t('dashboard.platform.accounts') }}</th>
                                <th class="px-2 py-2 font-medium">{{ t('dashboard.platform.last_ticket') }}</th>
                                <th class="px-2 py-2">
                                    <span class="sr-only">{{ t('common.actions') }}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="company in platform.companies" :key="company.ulid" class="border-b last:border-0 hover:bg-muted/40">
                                <td class="max-w-64 px-2 py-2.5">
                                    <div class="truncate font-medium" :title="company.name">{{ company.name }}</div>
                                    <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-xs">
                                        <span class="whitespace-nowrap rounded-full px-2 py-0.5" :class="stateClass[company.subscription.state]">
                                            {{ t(`subscription.states.${company.subscription.state}`) }}
                                        </span>
                                        <span
                                            v-if="company.is_sample"
                                            class="rounded-full bg-sky-100 px-2 py-0.5 text-sky-800 dark:bg-sky-950 dark:text-sky-200"
                                            >{{ t('dashboard.platform.sample') }}</span
                                        >
                                        <span v-if="company.status === 'suspended'" class="rounded-full bg-muted px-2 py-0.5">{{
                                            t('impersonation.status.suspended')
                                        }}</span>
                                    </div>
                                </td>
                                <td class="px-2 py-2.5">
                                    <div class="flex items-center gap-2">
                                        <span class="h-2 w-28 shrink-0" aria-hidden="true">
                                            <span
                                                class="block h-full rounded-r bg-primary"
                                                :style="{ width: `${(company.usage.open / mostOpen) * 100}%` }"
                                            />
                                        </span>
                                        <span class="font-semibold tabular-nums">{{ company.usage.open.toLocaleString() }}</span>
                                    </div>
                                </td>
                                <td
                                    class="px-2 py-2.5 text-right tabular-nums"
                                    :class="company.usage.breached ? 'font-semibold text-rose-700 dark:text-rose-400' : 'text-muted-foreground'"
                                >
                                    {{ company.usage.breached.toLocaleString() }}
                                </td>
                                <td class="px-2 py-2.5 text-right tabular-nums">{{ company.usage.opened_month.toLocaleString() }}</td>
                                <td class="px-2 py-2.5 text-right tabular-nums">{{ company.usage.users.toLocaleString() }}</td>
                                <td class="whitespace-nowrap px-2 py-2.5 text-xs text-muted-foreground">
                                    {{ company.usage.last_ticket_at ? dateTime(company.usage.last_ticket_at) : '—' }}
                                </td>
                                <td class="px-2 py-2.5 text-right">
                                    <Button size="sm" variant="outline" @click="enter(company)">{{ t('dashboard.platform.enter') }}</Button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <!-- To renew -->
            <section :class="[card, 'space-y-3']">
                <div>
                    <h2 class="font-semibold">{{ t('dashboard.platform.renewals') }}</h2>
                    <p class="text-sm text-muted-foreground">{{ t('dashboard.platform.renewals_hint', { days: platform.watch_days }) }}</p>
                </div>
                <ul v-if="platform.renewals.length" class="divide-y text-sm">
                    <li v-for="company in platform.renewals" :key="company.ulid" class="space-y-2 py-3 first:pt-0 last:pb-0">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="truncate font-medium" :title="company.name">{{ company.name }}</p>
                                <p class="text-xs text-muted-foreground">
                                    {{ t('dashboard.platform.ends_on') }} {{ company.subscription.ends_on }} ·
                                    {{ t(`subscription.states.${company.subscription.state}`) }}
                                </p>
                            </div>
                            <span
                                class="shrink-0 font-semibold tabular-nums"
                                :class="{ 'text-red-700 dark:text-red-400': (company.subscription.days_left ?? 1) <= 7 }"
                                >{{ daysText(company.subscription.days_left) }}</span
                            >
                        </div>
                        <div class="flex gap-2">
                            <Button v-if="platform.can.manage" size="sm" as-child>
                                <Link :href="route('platform.tenants.edit', company.ulid)">{{ t('dashboard.platform.renew') }}</Link>
                            </Button>
                            <Button size="sm" variant="outline" @click="enter(company)">{{ t('dashboard.platform.enter') }}</Button>
                        </div>
                    </li>
                </ul>
                <div v-else class="flex flex-col items-center gap-2 py-8 text-center text-sm text-muted-foreground">
                    <CircleCheck class="size-8 text-green-600" />
                    {{ t('dashboard.platform.no_renewals') }}
                </div>
            </section>
        </div>
    </div>
</template>
