<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { useCan } from '@/composables/useCan';
import { useListFilters } from '@/composables/useListFilters';
import AppLayout from '@/layouts/AppLayout.vue';
import { t } from '@/lib/i18n';
import type { BreadcrumbItem, Paginated, SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, ArrowUpDown, Blocks, LogIn, MoreHorizontal, Pencil, RotateCcw, Search, Share2, Trash2 } from 'lucide-vue-next';
import { computed } from 'vue';

interface TenantRow {
    id: number;
    ulid: string;
    name: string;
    subdomain: string;
    company_code: string | null;
    status: string;
    subscription: NonNullable<SharedData['subscription']>;
    // Expired tab: may be deleted (paid period ended). Deleted tab: the day it was deleted.
    deletable: boolean;
    deleted_at: string | null;
}

type Tab = 'active' | 'expired' | 'deleted';
type Sort = 'name' | 'company_code' | 'subscription_ends_on';

const props = defineProps<{
    tenants: Paginated<TenantRow>;
    filters: { search: string; tab: Tab; sort: Sort; direction: 'asc' | 'desc' };
    // The tabs the user may open, with how many companies each holds.
    tabs: Partial<Record<Tab, number>>;
}>();

const page = usePage<SharedData>();
const can = useCan();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('impersonation.title'), href: route('platform.impersonation.index') }];

const filters = useListFilters('platform.impersonation.index', props.filters);

const enter = (tenant: TenantRow) => router.post(route('platform.impersonation.store', tenant.ulid));
const remove = (tenant: TenantRow) =>
    confirm(t('impersonation.delete_confirm', { name: tenant.name })) &&
    router.delete(route('platform.tenants.destroy', tenant.ulid), { preserveScroll: true });
const restore = (tenant: TenantRow) =>
    confirm(t('impersonation.restore_confirm', { name: tenant.name })) &&
    router.post(route('platform.tenants.restore', tenant.ulid), {}, { preserveScroll: true });
const manages = computed(() => can('platform.tenants') && !page.props.impersonation);

const sortBy = (column: Sort) => {
    filters.direction = filters.sort === column && filters.direction === 'asc' ? 'desc' : 'asc';
    filters.sort = column;
};
const sortIcon = (column: Sort) => (filters.sort !== column ? ArrowUpDown : filters.direction === 'asc' ? ArrowUp : ArrowDown);

// The first letters of the name, on a colour picked from it: tells the rows apart at a glance.
const AVATAR_COLOURS = [
    'bg-violet-100 text-violet-700 dark:bg-violet-950 dark:text-violet-300',
    'bg-sky-100 text-sky-700 dark:bg-sky-950 dark:text-sky-300',
    'bg-emerald-100 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300',
    'bg-amber-100 text-amber-700 dark:bg-amber-950 dark:text-amber-300',
    'bg-rose-100 text-rose-700 dark:bg-rose-950 dark:text-rose-300',
    'bg-indigo-100 text-indigo-700 dark:bg-indigo-950 dark:text-indigo-300',
];
const initials = (name: string) =>
    name
        .replace(/^(บริษัท|สำนักงาน|กรม)\s*/u, '')
        .trim()
        .slice(0, 2);
const avatarColour = (tenant: TenantRow) => AVATAR_COLOURS[tenant.id % AVATAR_COLOURS.length];

const subscriptionClass = (state: string) =>
    state === 'expiring'
        ? 'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-200'
        : ['grace', 'locked', 'not_started'].includes(state)
          ? 'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200'
          : 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950 dark:text-emerald-300';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('impersonation.title')" />

        <div class="space-y-5 p-4">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <Heading :title="t('impersonation.title')" :description="t('impersonation.description')" />
                <Button v-if="manages" as-child>
                    <Link :href="route('platform.tenants.create')">{{ t('tenants.create') }}</Link>
                </Button>
            </div>

            <p v-if="page.props.flash.success" class="rounded-md bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-200">
                {{ page.props.flash.success }}
            </p>

            <p v-if="page.props.errors.tenant" class="rounded-md bg-red-50 px-4 py-2 text-sm text-red-800 dark:bg-red-950 dark:text-red-200">
                {{ page.props.errors.tenant }}
            </p>

            <!-- In use / paid period ended / deleted, and the search, on one line -->
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="inline-flex rounded-lg bg-muted p-1" role="tablist">
                    <button
                        v-for="(count, key) in tabs"
                        :key="key"
                        type="button"
                        role="tab"
                        :aria-selected="filters.tab === key"
                        class="inline-flex min-h-9 items-center gap-1.5 rounded-md px-4 text-sm transition"
                        :class="
                            filters.tab === key
                                ? 'bg-background font-semibold text-foreground shadow-sm'
                                : 'text-muted-foreground hover:text-foreground'
                        "
                        @click="filters.tab = key"
                    >
                        {{ t(`impersonation.tabs.${key}`) }}
                        <span
                            class="rounded-full px-1.5 text-xs tabular-nums"
                            :class="filters.tab === key ? 'bg-primary text-primary-foreground' : 'bg-background/70'"
                            >{{ count }}</span
                        >
                    </button>
                </div>
                <div class="relative w-full sm:w-72">
                    <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input v-model="filters.search" type="search" class="pl-9" :placeholder="t('impersonation.search_placeholder')" />
                </div>
            </div>
            <p v-if="filters.tab !== 'active'" class="text-sm text-muted-foreground">{{ t(`impersonation.${filters.tab}_hint`) }}</p>

            <div class="overflow-x-auto rounded-xl border bg-card">
                <table class="w-full text-sm">
                    <thead class="border-b bg-muted/40 text-left text-xs text-muted-foreground">
                        <tr>
                            <th class="px-4 py-3 font-medium">
                                <button type="button" class="inline-flex items-center gap-1 hover:text-foreground" @click="sortBy('name')">
                                    {{ t('impersonation.name') }} <component :is="sortIcon('name')" class="size-3.5" />
                                </button>
                            </th>
                            <th class="px-4 py-3 font-medium">
                                <button type="button" class="inline-flex items-center gap-1 hover:text-foreground" @click="sortBy('company_code')">
                                    {{ t('impersonation.company_code') }} <component :is="sortIcon('company_code')" class="size-3.5" />
                                </button>
                            </th>
                            <th class="px-4 py-3 font-medium">{{ t('common.status') }}</th>
                            <th class="px-4 py-3 font-medium">
                                <button
                                    type="button"
                                    class="inline-flex items-center gap-1 hover:text-foreground"
                                    @click="sortBy('subscription_ends_on')"
                                >
                                    {{ t('tenants.subscription') }} <component :is="sortIcon('subscription_ends_on')" class="size-3.5" />
                                </button>
                            </th>
                            <th class="px-4 py-3">
                                <span class="sr-only">{{ t('common.actions') }}</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y">
                        <tr v-for="tenant in tenants.data" :key="tenant.id" class="transition hover:bg-muted/30">
                            <td class="px-4 py-3">
                                <div class="flex items-center gap-3">
                                    <span
                                        class="flex size-10 shrink-0 items-center justify-center rounded-lg text-sm font-semibold"
                                        :class="avatarColour(tenant)"
                                        aria-hidden="true"
                                        >{{ initials(tenant.name) }}</span
                                    >
                                    <div class="min-w-0">
                                        <div class="truncate font-medium">{{ tenant.name }}</div>
                                        <div class="font-mono text-xs text-muted-foreground">{{ tenant.subdomain }}</div>
                                    </div>
                                </div>
                            </td>
                            <td class="px-4 py-3">
                                <span class="rounded-md bg-muted px-2 py-0.5 font-mono text-xs">{{ tenant.company_code ?? '-' }}</span>
                            </td>
                            <td class="px-4 py-3">
                                <span class="inline-flex items-center gap-1.5 whitespace-nowrap text-sm">
                                    <span class="size-2 rounded-full" :class="tenant.status === 'active' ? 'bg-emerald-500' : 'bg-red-500'" />
                                    {{ t(`impersonation.status.${tenant.status}`) }}
                                </span>
                            </td>
                            <td class="px-4 py-3">
                                <span
                                    class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium"
                                    :class="subscriptionClass(tenant.subscription.state)"
                                >
                                    {{ t(`subscription.states.${tenant.subscription.state}`) }}
                                </span>
                                <div v-if="tenant.subscription.ends_on" class="mt-1 whitespace-nowrap text-xs text-muted-foreground">
                                    {{ t('tenants.ends') }} {{ tenant.subscription.ends_on }}
                                    <template v-if="tenant.subscription.days_left !== null && tenant.subscription.days_left >= 0">
                                        · {{ t('impersonation.days_left', { days: tenant.subscription.days_left }) }}
                                    </template>
                                </div>
                                <div v-if="tenant.deleted_at" class="mt-1 text-xs text-red-700 dark:text-red-400">
                                    {{ t('impersonation.deleted_on') }} {{ tenant.deleted_at }}
                                </div>
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex items-center justify-end gap-1.5">
                                    <template v-if="filters.tab === 'deleted'">
                                        <Button v-if="manages" size="sm" variant="outline" @click="restore(tenant)">
                                            <RotateCcw class="size-4" /> {{ t('impersonation.restore') }}
                                        </Button>
                                    </template>
                                    <template v-else>
                                        <Button
                                            size="sm"
                                            :disabled="!!page.props.impersonation"
                                            :title="t('impersonation.enter')"
                                            @click="enter(tenant)"
                                        >
                                            <LogIn class="size-4" /> {{ t('impersonation.enter_short') }}
                                        </Button>
                                        <DropdownMenu v-if="manages">
                                            <DropdownMenuTrigger as-child>
                                                <Button size="icon" variant="ghost" class="size-9" :aria-label="t('impersonation.more')">
                                                    <MoreHorizontal class="size-4" />
                                                </Button>
                                            </DropdownMenuTrigger>
                                            <DropdownMenuContent align="end" class="w-52">
                                                <DropdownMenuItem as-child>
                                                    <Link :href="route('platform.tenants.edit', tenant.ulid)" class="cursor-pointer">
                                                        <Pencil class="size-4" /> {{ t('tenants.manage') }}
                                                    </Link>
                                                </DropdownMenuItem>
                                                <DropdownMenuItem as-child>
                                                    <Link :href="route('platform.tenants.modules.edit', tenant.ulid)" class="cursor-pointer">
                                                        <Blocks class="size-4" /> {{ t('tenant_modules.link') }}
                                                    </Link>
                                                </DropdownMenuItem>
                                                <DropdownMenuItem as-child>
                                                    <Link :href="route('platform.tenants.shares.edit', tenant.ulid)" class="cursor-pointer">
                                                        <Share2 class="size-4" /> {{ t('shares.link_list') }}
                                                    </Link>
                                                </DropdownMenuItem>
                                                <template v-if="tenant.deletable">
                                                    <DropdownMenuSeparator />
                                                    <DropdownMenuItem class="cursor-pointer text-red-600 focus:text-red-700" @select="remove(tenant)">
                                                        <Trash2 class="size-4" /> {{ t('impersonation.delete') }}
                                                    </DropdownMenuItem>
                                                </template>
                                            </DropdownMenuContent>
                                        </DropdownMenu>
                                    </template>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="tenants.data.length === 0">
                            <td colspan="5" class="px-4 py-10 text-center text-muted-foreground">{{ t('common.no_results') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pagination :paginator="tenants" />
        </div>
    </AppLayout>
</template>
