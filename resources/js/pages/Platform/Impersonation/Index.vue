<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useCan } from '@/composables/useCan';
import { useListFilters } from '@/composables/useListFilters';
import AppLayout from '@/layouts/AppLayout.vue';
import { t } from '@/lib/i18n';
import type { BreadcrumbItem, Paginated, SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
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

const props = defineProps<{
    tenants: Paginated<TenantRow>;
    filters: { search: string; tab: Tab };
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
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('impersonation.title')" />

        <div class="space-y-6 p-4">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <Heading :title="t('impersonation.title')" :description="t('impersonation.description')" />
                <Button v-if="can('platform.tenants') && !page.props.impersonation" as-child>
                    <Link :href="route('platform.tenants.create')">{{ t('tenants.create') }}</Link>
                </Button>
            </div>

            <p v-if="page.props.flash.success" class="rounded-md bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-200">
                {{ page.props.flash.success }}
            </p>

            <p v-if="page.props.errors.tenant" class="rounded-md bg-red-50 px-4 py-2 text-sm text-red-800 dark:bg-red-950 dark:text-red-200">
                {{ page.props.errors.tenant }}
            </p>

            <!-- In use / paid period ended / deleted -->
            <div class="flex flex-wrap gap-1 border-b" role="tablist">
                <button
                    v-for="(count, key) in tabs"
                    :key="key"
                    type="button"
                    role="tab"
                    :aria-selected="filters.tab === key"
                    class="-mb-px border-b-2 px-4 py-2 text-sm transition"
                    :class="
                        filters.tab === key
                            ? 'border-primary font-semibold text-primary'
                            : 'border-transparent text-muted-foreground hover:text-foreground'
                    "
                    @click="filters.tab = key"
                >
                    {{ t(`impersonation.tabs.${key}`) }}
                    <span class="ml-1 rounded-full bg-muted px-1.5 text-xs tabular-nums">{{ count }}</span>
                </button>
            </div>
            <p v-if="filters.tab !== 'active'" class="text-sm text-muted-foreground">{{ t(`impersonation.${filters.tab}_hint`) }}</p>

            <Input v-model="filters.search" type="search" class="max-w-xs" :placeholder="t('impersonation.search_placeholder')" />

            <div class="overflow-x-auto rounded-md border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left">
                        <tr>
                            <th class="px-4 py-2 font-medium">{{ t('impersonation.name') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('impersonation.subdomain') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('impersonation.company_code') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('common.status') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('tenants.subscription') }}</th>
                            <th class="px-4 py-2 text-right font-medium">{{ t('common.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="tenant in tenants.data" :key="tenant.id" class="border-t">
                            <td class="px-4 py-2 font-medium">{{ tenant.name }}</td>
                            <td class="px-4 py-2 font-mono text-xs">{{ tenant.subdomain }}</td>
                            <td class="px-4 py-2 font-mono text-xs">{{ tenant.company_code ?? '-' }}</td>
                            <td class="px-4 py-2">{{ t(`impersonation.status.${tenant.status}`) }}</td>
                            <td class="px-4 py-2">
                                <span
                                    class="rounded px-1.5 py-0.5 text-xs"
                                    :class="{
                                        'bg-amber-100 text-amber-800 dark:bg-amber-950 dark:text-amber-200': tenant.subscription.state === 'expiring',
                                        'bg-red-100 text-red-800 dark:bg-red-950 dark:text-red-200': ['grace', 'locked', 'not_started'].includes(
                                            tenant.subscription.state,
                                        ),
                                        'bg-muted': ['active', 'unlimited'].includes(tenant.subscription.state),
                                    }"
                                >
                                    {{ t(`subscription.states.${tenant.subscription.state}`) }}
                                </span>
                                <span v-if="tenant.subscription.ends_on" class="ml-2 text-xs text-muted-foreground">
                                    {{ t('tenants.ends') }} {{ tenant.subscription.ends_on }}
                                </span>
                                <span v-if="tenant.deleted_at" class="ml-2 text-xs text-red-700 dark:text-red-400">
                                    {{ t('impersonation.deleted_on') }} {{ tenant.deleted_at }}
                                </span>
                            </td>
                            <td class="px-4 py-2 text-right">
                                <div v-if="filters.tab === 'deleted'" class="flex justify-end gap-2">
                                    <Button v-if="manages" size="sm" variant="outline" @click="restore(tenant)">{{
                                        t('impersonation.restore')
                                    }}</Button>
                                </div>
                                <div v-else class="flex justify-end gap-2">
                                    <Button v-if="manages && tenant.deletable" size="sm" variant="destructive" @click="remove(tenant)">
                                        {{ t('impersonation.delete') }}
                                    </Button>
                                    <Button v-if="can('platform.tenants') && !page.props.impersonation" size="sm" variant="ghost" as-child>
                                        <Link :href="route('platform.tenants.edit', tenant.ulid)">{{ t('tenants.manage') }}</Link>
                                    </Button>
                                    <Button v-if="can('platform.tenants') && !page.props.impersonation" size="sm" variant="ghost" as-child>
                                        <Link :href="route('platform.tenants.modules.edit', tenant.ulid)">{{ t('tenant_modules.link') }}</Link>
                                    </Button>
                                    <Button v-if="can('platform.tenants') && !page.props.impersonation" size="sm" variant="ghost" as-child>
                                        <Link :href="route('platform.tenants.shares.edit', tenant.ulid)">{{ t('shares.link_list') }}</Link>
                                    </Button>
                                    <Button size="sm" variant="outline" :disabled="!!page.props.impersonation" @click="enter(tenant)">
                                        {{ t('impersonation.enter') }}
                                    </Button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="tenants.data.length === 0">
                            <td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_results') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pagination :paginator="tenants" />
        </div>
    </AppLayout>
</template>
