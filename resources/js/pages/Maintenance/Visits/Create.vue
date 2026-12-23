<script setup lang="ts">
import AssigneeSelect from '@/components/AssigneeSelect.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { t } from '@/lib/i18n';
import type { BreadcrumbItem } from '@/types';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';

interface AssetRow {
    id: number;
    asset_code: string;
    name: string;
    category: string | null;
    serial_number: string | null;
    location: string | null;
}

const props = defineProps<{
    customers: { id: number; code: string; name: string }[];
    customerId: number | null;
    contractId: number | null;
    contracts: Record<string, { id: number; contract_no: string; title: string; asset_ids: number[] }>;
    assets: AssetRow[];
    // The template each asset would get (by asset id) and why (source); null = none checks it.
    templates: Record<string, { code: string; name: string; source: string } | null>;
    // every form that may be picked by hand instead
    templateOptions: { code: string; name: string }[];
    assignees: { id: number; name: string }[];
    assigneeDepartments: { id: number; name: string; people: number }[];
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: t('pm_visits.title'), href: route('maintenance.visits.index') },
    { title: t('pm_visits.create'), href: route('maintenance.visits.create') },
];

const form = useForm({
    customer_id: props.customerId,
    contract_id: props.contractId,
    title: '',
    round: '' as number | string,
    installment: '' as number | string,
    due_on: '',
    scheduled_on: '',
    assignee_id: null as number | null,
    assignee_department_id: null as number | null,
    asset_ids: [] as number[],
    // a form picked by hand, by asset id ('' = the one the system picks)
    templates: {} as Record<number, string>,
    remember_templates: true as boolean,
    draft: false as boolean,
});

// The equipment of the contract comes ticked; the customer's other equipment is shown on request.
const contractAssetIds = computed(() => (form.contract_id ? (props.contracts[form.contract_id]?.asset_ids ?? []) : null));
const showOthers = ref(false);
const pickContractAssets = () => {
    const ids = contractAssetIds.value;
    form.asset_ids = ids ? props.assets.filter((a) => ids.includes(a.id)).map((a) => a.id) : [];
};
pickContractAssets();
watch(() => form.contract_id, pickContractAssets);

// Another customer: its contracts and equipment come from the server; what was picked goes.
watch(
    () => form.customer_id,
    (id) => {
        form.contract_id = null;
        form.asset_ids = [];
        form.templates = {};
        showOthers.value = false;
        router.reload({ only: ['contracts', 'assets', 'templates', 'customerId', 'contractId'], data: { customer_id: id ?? undefined } });
    },
);

const filter = ref('');
const inContract = (asset: AssetRow) => contractAssetIds.value === null || contractAssetIds.value.includes(asset.id);
const otherCount = computed(() => props.assets.filter((a) => !inContract(a)).length);
const shown = computed(() => {
    const q = filter.value.trim().toLowerCase();
    const listed = props.assets.filter((a) => showOthers.value || inContract(a) || form.asset_ids.includes(a.id));
    return q
        ? listed.filter((a) => [a.asset_code, a.name, a.category, a.serial_number, a.location].some((v) => v?.toLowerCase().includes(q)))
        : listed;
});
const templateOf = (asset: AssetRow) => props.templates[asset.id] ?? null;
const pickedTemplate = (asset: AssetRow) => form.templates[asset.id] || '';
const withoutTemplate = computed(() => props.assets.filter((a) => form.asset_ids.includes(a.id) && !templateOf(a) && !pickedTemplate(a)));
const pickedCount = computed(() => form.asset_ids.filter((id) => form.templates[id]).length);
const templateTitle = (asset: AssetRow) => {
    const auto = templateOf(asset);
    return auto ? t('pm_visits.template_source', { source: t(`pm_visits.template_sources.${auto.source}`) }) : '';
};
const allShownPicked = computed(() => shown.value.length > 0 && shown.value.every((a) => form.asset_ids.includes(a.id)));
const toggleAll = () => {
    const ids = shown.value.map((a) => a.id);
    form.asset_ids = allShownPicked.value ? form.asset_ids.filter((id) => !ids.includes(id)) : [...new Set([...form.asset_ids, ...ids])];
};

const save = (draft: boolean) => {
    form.draft = draft;
    form.transform((data) => ({
        ...data,
        scheduled_on: data.scheduled_on || null,
        round: data.round || null,
        installment: data.installment || null,
    })).post(route('maintenance.visits.store'));
};

// As the server writes it (CreatePmWorkOrder): the name, then the round and the installment.
const shownTitle = computed(() =>
    [
        form.title.trim(),
        form.round ? t('pm_visits.title_round', { round: form.round }) : null,
        form.installment ? t('pm_visits.installment', { installment: form.installment }) : null,
    ]
        .filter(Boolean)
        .join(' '),
);

const selectClass = 'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('pm_visits.create')" />

        <form class="max-w-4xl space-y-6 p-4" @submit.prevent="save(false)">
            <Heading :title="t('pm_visits.create')" :description="t('pm_visits.create_description')" />

            <div class="grid gap-4 sm:grid-cols-2">
                <div class="grid content-start gap-2">
                    <Label for="customer_id" required>{{ t('pm_visits.customer') }}</Label>
                    <select id="customer_id" v-model="form.customer_id" :class="selectClass" required>
                        <option :value="null" disabled>{{ t('pm_visits.pick_customer') }}</option>
                        <option v-for="customer in customers" :key="customer.id" :value="customer.id">
                            {{ customer.name }} ({{ customer.code }})
                        </option>
                    </select>
                    <InputError :message="form.errors.customer_id" />
                </div>
                <div class="grid content-start gap-2">
                    <Label for="contract_id">{{ t('pm_visits.contract') }}</Label>
                    <select id="contract_id" v-model="form.contract_id" :class="selectClass" :disabled="!form.customer_id">
                        <option :value="null">{{ t('pm_visits.no_contract') }}</option>
                        <option v-for="contract in contracts" :key="contract.id" :value="contract.id">
                            {{ contract.contract_no }} {{ contract.title }}
                        </option>
                    </select>
                    <InputError :message="form.errors.contract_id" />
                </div>
                <div class="grid gap-4 sm:col-span-2 sm:grid-cols-[1fr_7rem_7rem]">
                    <div class="grid content-start gap-2">
                        <Label for="title" required>{{ t('pm_visits.work_title') }}</Label>
                        <Input id="title" v-model="form.title" :placeholder="t('pm_visits.work_title_placeholder')" maxlength="220" required />
                        <InputError :message="form.errors.title" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="round">{{ t('pm_visits.round_field') }}</Label>
                        <Input id="round" v-model="form.round" type="number" inputmode="numeric" min="1" max="999" />
                        <InputError :message="form.errors.round" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="installment">{{ t('pm_visits.installment_field') }}</Label>
                        <Input id="installment" v-model="form.installment" type="number" inputmode="numeric" min="1" max="999" />
                        <InputError :message="form.errors.installment" />
                    </div>
                    <p v-if="form.title.trim() && (form.round || form.installment)" class="text-xs text-muted-foreground sm:col-span-3">
                        {{ t('pm_visits.work_title_shown', { title: shownTitle }) }}
                    </p>
                </div>
                <div class="grid content-start gap-2">
                    <Label for="due_on" required>{{ t('pm_visits.due_on') }}</Label>
                    <Input id="due_on" v-model="form.due_on" type="date" required />
                    <InputError :message="form.errors.due_on" />
                </div>
                <div class="grid content-start gap-2">
                    <Label for="scheduled_on">{{ t('pm_visits.scheduled_on') }}</Label>
                    <Input id="scheduled_on" v-model="form.scheduled_on" type="date" />
                    <InputError :message="form.errors.scheduled_on" />
                </div>
                <div class="grid content-start gap-2">
                    <Label for="assignee_id">{{ t('pm_visits.assignee') }}</Label>
                    <AssigneeSelect
                        id="assignee_id"
                        v-model:user="form.assignee_id"
                        v-model:department="form.assignee_department_id"
                        :people="assignees"
                        :departments="assigneeDepartments"
                        :empty="t('pm_visits.unassigned')"
                        :class="selectClass"
                    />
                    <InputError :message="form.errors.assignee_id || form.errors.assignee_department_id" />
                </div>
            </div>

            <!-- Equipment of the customer -->
            <section v-if="form.customer_id" class="space-y-2">
                <div class="flex flex-wrap items-end justify-between gap-2">
                    <div>
                        <h3 class="text-sm font-semibold">{{ t('pm_visits.equipment') }} ({{ form.asset_ids.length }})</h3>
                        <p class="text-xs text-muted-foreground">{{ t('pm_visits.equipment_hint') }}</p>
                    </div>
                    <div class="flex flex-wrap items-center gap-3">
                        <label v-if="form.contract_id && otherCount" class="inline-flex items-center gap-2 text-xs">
                            <input v-model="showOthers" type="checkbox" class="size-4 rounded border-input" />
                            {{ t('pm_visits.show_other_assets', { count: otherCount }) }}
                        </label>
                        <Input v-model="filter" type="search" class="max-w-xs" :placeholder="t('pm_visits.filter_equipment')" />
                    </div>
                </div>
                <div v-if="assets.length" class="max-h-96 overflow-y-auto rounded-md border">
                    <label class="flex items-center gap-3 border-b bg-muted/40 px-3 py-2 text-sm font-medium">
                        <input type="checkbox" class="size-4 rounded border-input" :checked="allShownPicked" @change="toggleAll" />
                        {{ t('pm_visits.select_all') }}
                    </label>
                    <label v-for="asset in shown" :key="asset.id" class="flex items-center gap-3 border-b px-3 py-1.5 text-sm last:border-b-0">
                        <input v-model="form.asset_ids" type="checkbox" :value="asset.id" class="size-4 rounded border-input" />
                        <span class="font-mono text-xs">{{ asset.asset_code }}</span>
                        <span>{{ asset.name }}</span>
                        <span class="text-xs text-muted-foreground">{{
                            [asset.category, asset.serial_number, asset.location].filter(Boolean).join(' · ')
                        }}</span>
                        <span v-if="!inContract(asset)" class="rounded bg-amber-100 px-1.5 text-xs text-amber-800">{{
                            t('pm_visits.outside_contract')
                        }}</span>
                        <select
                            v-model="form.templates[asset.id]"
                            class="ml-auto h-8 max-w-56 shrink-0 rounded-md border bg-transparent px-2 text-xs"
                            :class="
                                pickedTemplate(asset)
                                    ? 'border-primary font-medium text-primary'
                                    : templateOf(asset)
                                      ? 'border-input text-muted-foreground'
                                      : 'border-red-300 text-red-600'
                            "
                            :title="templateTitle(asset)"
                            :aria-label="t('pm_visits.template')"
                        >
                            <option :value="undefined">
                                {{ templateOf(asset) ? t('pm_visits.template_auto', { name: templateOf(asset)!.name }) : t('pm_visits.no_template') }}
                            </option>
                            <option v-for="option in templateOptions" :key="option.code" :value="option.code">{{ option.name }}</option>
                        </select>
                    </label>
                </div>
                <p v-else class="text-sm text-muted-foreground">{{ t('pm_visits.no_assets') }}</p>
                <p v-if="withoutTemplate.length" class="text-xs text-red-600">
                    {{ t('pm_visits.assets_without_template', { count: withoutTemplate.length }) }}
                </p>
                <label v-if="pickedCount" class="flex items-center gap-2 text-xs">
                    <input v-model="form.remember_templates" type="checkbox" class="size-4 rounded border-input" />
                    {{ t('pm_visits.remember_templates') }} ({{ pickedCount }})
                </label>
                <InputError :message="form.errors.asset_ids ?? (form.errors as Record<string, string>).templates" />
            </section>

            <div class="flex flex-wrap gap-2">
                <Button :disabled="form.processing">{{ t('pm_visits.save_scheduled') }}</Button>
                <Button type="button" variant="outline" :disabled="form.processing" @click="save(true)">{{ t('pm_visits.save_draft') }}</Button>
                <Button variant="ghost" as-child>
                    <Link :href="route('maintenance.visits.index')">{{ t('common.cancel') }}</Link>
                </Button>
            </div>
        </form>
    </AppLayout>
</template>
