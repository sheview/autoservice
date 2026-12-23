<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useListFilters } from '@/composables/useListFilters';
import AppLayout from '@/layouts/AppLayout.vue';
import { dateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import type { BreadcrumbItem, Paginated, SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp, Copy } from 'lucide-vue-next';
import { computed, ref } from 'vue';

/**
 * People who asked for an account through the company's sign-up page: approved with a role and
 * branch, or turned down with a reason. The page is switched on and off here too.
 */
interface AccountRequest {
    ulid: string;
    name: string;
    email: string;
    phone: string;
    position: string | null;
    status: 'pending' | 'approved' | 'rejected';
    reject_reason: string | null;
    reviewed_by_name: string | null;
    created_at: string | null;
    reviewed_at: string | null;
    /** How the e-mail stands now (AccountStanding), while waiting. */
    account: 'active' | 'blocked' | 'other_company' | 'none' | null;
    company_email: string;
}

interface Filters {
    search: string;
    status: string | null;
    sort: string;
    direction: 'asc' | 'desc';
    [key: string]: unknown;
}

const props = defineProps<{
    requests: Paginated<AccountRequest>;
    filters: Filters;
    roles: { name: string; label: string }[];
    branches: { id: number; name: string }[];
    signup: { possible: boolean; enabled: boolean; url: string };
    can: { configure: boolean };
}>();

const page = usePage<SharedData>();
const errors = computed(() => page.props.errors as Record<string, string>);
const breadcrumbs: BreadcrumbItem[] = [{ title: t('account_requests.title'), href: route('identity.account-requests.index') }];
const filters = useListFilters('identity.account-requests.index', props.filters);

const columns = ['name', 'email', 'phone', 'created_at', 'status'];
const sortable = ['name', 'email', 'created_at', 'status'];
const sortBy = (column: string) => {
    filters.direction = filters.sort === column && filters.direction === 'asc' ? 'desc' : 'asc';
    filters.sort = column;
};

const toggle = () => router.put(route('identity.account-requests.settings'), { enabled: !props.signup.enabled }, { preserveScroll: true });
const copied = ref(false);
const copy = async () => {
    await navigator.clipboard.writeText(props.signup.url);
    copied.value = true;
};

const approving = ref<AccountRequest | null>(null);
const approveForm = useForm({ role: '', branch_id: null as number | null, company_email: null as string | null });
const openApprove = (request: AccountRequest) => {
    approveForm.reset();
    approveForm.clearErrors();
    approveForm.company_email = request.account === 'other_company' ? request.company_email : null;
    approving.value = request;
};
const approve = () =>
    approving.value &&
    approveForm.post(route('identity.account-requests.approve', approving.value.ulid), {
        preserveScroll: true,
        onSuccess: () => (approving.value = null),
    });

const rejecting = ref<AccountRequest | null>(null);
const rejectForm = useForm({ reason: '' });
const openReject = (request: AccountRequest) => {
    rejectForm.reset();
    rejectForm.clearErrors();
    rejecting.value = request;
};
const reject = () =>
    rejecting.value &&
    rejectForm.post(route('identity.account-requests.reject', rejecting.value.ulid), {
        preserveScroll: true,
        onSuccess: () => (rejecting.value = null),
    });

const statusClass = {
    pending: 'text-amber-700 dark:text-amber-400',
    approved: 'text-green-700 dark:text-green-400',
    rejected: 'text-muted-foreground',
};
const selectClass = 'h-9 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('account_requests.title')" />

        <div class="space-y-6 p-4">
            <Heading :title="t('account_requests.title')" :description="t('account_requests.description')" />

            <p v-if="page.props.flash.success" class="rounded-md bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-200">
                {{ page.props.flash.success }}
            </p>

            <section class="space-y-2 rounded-md border bg-violet-50/60 p-4 dark:bg-violet-950/30">
                <div class="flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h3 class="text-sm font-semibold">{{ t('account_requests.link_title') }}</h3>
                        <p class="text-xs text-muted-foreground">
                            {{ t(`account_requests.${!signup.possible ? 'not_possible' : signup.enabled ? 'link_on' : 'link_off'}`) }}
                        </p>
                    </div>
                    <Button v-if="can.configure && signup.possible" size="sm" :variant="signup.enabled ? 'outline' : 'default'" @click="toggle">
                        {{ t(signup.enabled ? 'account_requests.switch_off' : 'account_requests.switch_on') }}
                    </Button>
                </div>
                <div v-if="signup.enabled" class="flex flex-wrap items-center gap-2">
                    <code class="min-w-0 flex-1 truncate rounded bg-background px-3 py-2 text-xs">{{ signup.url }}</code>
                    <Button size="sm" variant="outline" @click="copy"
                        ><Copy class="size-4" />{{ t(copied ? 'account_requests.copied' : 'account_requests.copy') }}</Button
                    >
                </div>
            </section>

            <div class="flex flex-wrap gap-3">
                <Input v-model="filters.search" type="search" class="max-w-xs" :placeholder="t('account_requests.search_placeholder')" />
                <select v-model="filters.status" :class="selectClass" :aria-label="t('common.status')">
                    <option :value="null">{{ t('common.all') }}</option>
                    <option v-for="status in ['pending', 'approved', 'rejected']" :key="status" :value="status">
                        {{ t(`account_requests.statuses.${status}`) }}
                    </option>
                </select>
            </div>

            <div class="overflow-x-auto rounded-md border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left">
                        <tr>
                            <th v-for="column in columns" :key="column" class="px-4 py-2 font-medium">
                                <button v-if="sortable.includes(column)" type="button" class="flex items-center gap-1" @click="sortBy(column)">
                                    {{ column === 'status' ? t('common.status') : t(`account_requests.${column}`) }}
                                    <template v-if="filters.sort === column">
                                        <ArrowUp v-if="filters.direction === 'asc'" class="h-3 w-3" />
                                        <ArrowDown v-else class="h-3 w-3" />
                                    </template>
                                </button>
                                <span v-else>{{ t(`account_requests.${column}`) }}</span>
                            </th>
                            <th class="px-4 py-2 text-right font-medium">{{ t('common.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="request in requests.data" :key="request.ulid" class="border-t">
                            <td class="px-4 py-2">
                                <div class="font-medium">{{ request.name }}</div>
                                <div v-if="request.position" class="text-xs text-muted-foreground">{{ request.position }}</div>
                            </td>
                            <td class="px-4 py-2">
                                {{ request.email }}
                                <div v-if="request.account === 'other_company'" class="text-xs text-violet-700 dark:text-violet-300">
                                    {{ t('account_requests.other_company') }}
                                </div>
                                <div v-else-if="request.account === 'active' || request.account === 'blocked'" class="text-xs text-red-600">
                                    {{ t('account_requests.has_account') }}
                                </div>
                            </td>
                            <td class="px-4 py-2">{{ request.phone }}</td>
                            <td class="px-4 py-2">{{ dateTime(request.created_at) }}</td>
                            <td class="px-4 py-2">
                                <span :class="statusClass[request.status]">{{ t(`account_requests.statuses.${request.status}`) }}</span>
                                <div v-if="request.reviewed_by_name" class="text-xs text-muted-foreground">
                                    {{ t('common.by', { name: request.reviewed_by_name }) }} · {{ dateTime(request.reviewed_at) }}
                                </div>
                                <div v-if="request.reject_reason" class="text-xs text-muted-foreground">{{ request.reject_reason }}</div>
                            </td>
                            <td class="px-4 py-2">
                                <div v-if="request.status === 'pending'" class="flex justify-end gap-2">
                                    <Button
                                        v-if="request.account === 'none' || request.account === 'other_company'"
                                        size="sm"
                                        @click="openApprove(request)"
                                        >{{ t('account_requests.approve') }}</Button
                                    >
                                    <Button size="sm" variant="outline" @click="openReject(request)">{{ t('account_requests.reject') }}</Button>
                                </div>
                            </td>
                        </tr>
                        <tr v-if="requests.data.length === 0">
                            <td colspan="6" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_results') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pagination :paginator="requests" />
        </div>

        <Dialog :open="approving !== null" @update:open="(open: boolean) => !open && (approving = null)">
            <DialogContent v-if="approving" class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{{ t('account_requests.approve_title', { name: approving.name }) }}</DialogTitle>
                    <DialogDescription>{{
                        t(approving.account === 'other_company' ? 'account_requests.approve_linked_hint' : 'account_requests.approve_hint', {
                            email: approving.email,
                        })
                    }}</DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="approve">
                    <InputError :message="errors.request" />
                    <div class="grid gap-2">
                        <Label for="role">{{ t('users.role') }}</Label>
                        <select id="role" v-model="approveForm.role" :class="selectClass" required>
                            <option value="" disabled>{{ t('account_requests.choose_role') }}</option>
                            <option v-for="role in roles" :key="role.name" :value="role.name">{{ role.label }}</option>
                        </select>
                        <InputError :message="errors.role" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="branch_id">{{ t('users.branch') }}</Label>
                        <select id="branch_id" v-model="approveForm.branch_id" :class="selectClass">
                            <option :value="null">{{ t('users.no_branch') }}</option>
                            <option v-for="branch in branches" :key="branch.id" :value="branch.id">{{ branch.name }}</option>
                        </select>
                        <InputError :message="errors.branch_id" />
                    </div>
                    <div v-if="approving.account === 'other_company'" class="grid gap-2">
                        <Label for="company_email">{{ t('account_requests.company_email') }}</Label>
                        <Input id="company_email" v-model="approveForm.company_email as string" type="email" required />
                        <p class="text-xs text-muted-foreground">{{ t('account_requests.company_email_hint') }}</p>
                        <InputError :message="errors.company_email" />
                    </div>
                    <div class="flex justify-end gap-2">
                        <Button type="button" variant="outline" @click="approving = null">{{ t('common.cancel') }}</Button>
                        <Button :disabled="approveForm.processing">{{ t('account_requests.approve') }}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog :open="rejecting !== null" @update:open="(open: boolean) => !open && (rejecting = null)">
            <DialogContent v-if="rejecting" class="sm:max-w-lg">
                <DialogHeader>
                    <DialogTitle>{{ t('account_requests.reject_title', { name: rejecting.name }) }}</DialogTitle>
                    <DialogDescription>{{ rejecting.email }}</DialogDescription>
                </DialogHeader>
                <form class="space-y-4" @submit.prevent="reject">
                    <InputError :message="errors.request" />
                    <div class="grid gap-2">
                        <Label for="reason">{{ t('account_requests.reason') }}</Label>
                        <Input id="reason" v-model="rejectForm.reason" required maxlength="500" />
                        <InputError :message="errors.reason" />
                    </div>
                    <div class="flex justify-end gap-2">
                        <Button type="button" variant="outline" @click="rejecting = null">{{ t('common.cancel') }}</Button>
                        <Button :disabled="rejectForm.processing">{{ t('account_requests.reject') }}</Button>
                    </div>
                </form>
            </DialogContent>
        </Dialog>
    </AppLayout>
</template>
