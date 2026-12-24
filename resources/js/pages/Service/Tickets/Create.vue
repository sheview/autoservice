<script setup lang="ts">
import AiDraftBox from '@/components/AiDraftBox.vue';
import AssigneeSelect from '@/components/AssigneeSelect.vue';
import AttachmentPicker from '@/components/AttachmentPicker.vue';
import CustomerPicker from '@/components/CustomerPicker.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import ListThumb from '@/components/ListThumb.vue';
import QuickPicks from '@/components/QuickPicks.vue';
import TicketPriorityBadge from '@/components/TicketPriorityBadge.vue';
import TicketTitlePicker from '@/components/TicketTitlePicker.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useDevicePicks, type DevicePicks } from '@/composables/useDevicePicks';
import AppLayout from '@/layouts/AppLayout.vue';
import { companyColor } from '@/lib/companyColor';
import { t } from '@/lib/i18n';
import { scrollToFirstError } from '@/lib/scrollToFirstError';
import type { BreadcrumbItem, SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { Check, Plus } from 'lucide-vue-next';
import { computed, nextTick, ref, watch } from 'vue';

interface AssetOption {
    id: number;
    ulid: string;
    asset_code: string;
    name: string;
    category: string | null;
    branch: string | null;
    customer_id: number | null;
    // Who uses it day to day: offered as the person reporting.
    used_by: string | null;
    brand: string | null;
    model: string | null;
    serial_number: string | null;
    // The main photo, small (search results only).
    photo: string | null;
}

interface CoveringContract {
    id: number;
    contract_no: string;
    title: string;
    service_window: string;
    slas: Record<string, { response_minutes: number; resolve_minutes: number }>;
}

interface ContactPerson {
    id: number;
    name: string;
    phone: string | null;
    position: string | null;
}

const props = defineProps<{
    preset: { asset: AssetOption | null; customer_id: number | null };
    // For someone who works in several companies: which one is the ticket for? Empty = not asked.
    ticketCompanies: { ulid: string; name: string; current: boolean; can_open: boolean }[];
    chosenCompany: string | null;
    customerAccount: boolean;
    customers: { id: number; code: string; name: string }[];
    assetOptions: AssetOption[];
    contracts: CoveringContract[];
    // The customer's running projects (labels) when a device is picked, whether or not they cover it.
    customerContracts: string[];
    can: { aiDraft: boolean; createCustomer: boolean; createContract: boolean };
    serviceWindows: string[];
    assignees: { id: number; name: string }[];
    assigneeRoles: { name: string; label: string }[];
    assigneeDepartments: { id: number; name: string; people: number }[];
    contactPeople: ContactPerson[];
    // Names of the chosen customer's sites: offered as where a device not in the system is.
    sites: string[];
    // Why a job is outside any contract (Ticket::OUTSIDE_CONTRACT).
    outsideTypes: string[];
    // Device names/brands/models to tap instead of typing (the company's most used, then common ones).
    devicePicks: DevicePicks;
    // The priority each listed title gets (config/sla.php); any other title gets defaultPriority.
    titlePriorities: Record<string, string>;
    defaultPriority: string;
    sources: string[];
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: t('tickets.title'), href: route('service.tickets.index') },
    { title: t('tickets.create'), href: route('service.tickets.create') },
];

const currentCompany = computed(() => props.ticketCompanies.find((company) => company.current) ?? null);

const form = useForm({
    company: props.chosenCompany,
    customer_id: props.preset.customer_id,
    asset_id: props.preset.asset?.id ?? null,
    contract_id: props.contracts[0]?.id ?? null,
    // A job outside any contract: why, and a reference (quotation, PO, paper contract).
    outside_contract: null as string | null,
    contract_ref: '',
    title: '',
    description: '',
    source: 'phone',
    contact_name: '',
    contact_phone: '',
    assignee_id: null as number | null,
    // Or a whole role or department: everyone in it sees the job in their work, whoever starts it takes it.
    assignee_role: null as string | null,
    assignee_department_id: null as number | null,
    // A device not in the system, described by hand (ignored when an asset is picked).
    device_name: '',
    device_brand: '',
    device_model: '',
    device_serial: '',
    device_serial_unknown: false,
    device_location: '',
    device_ip: '',
    attachments: [] as File[],
});

// The rest of the form can be filled in once the company open now is the one chosen; choosing another moves there.
const mustChooseCompany = computed(() => currentCompany.value !== null && form.company !== currentCompany.value.ulid);
// Platform users move by viewing as the other company, staff by their own account there.
const switchRoute = usePage<SharedData>().props.impersonation ? 'platform.impersonation.store' : 'platform.switch-company';
const switching = ref(false);
const chooseCompany = (company: { ulid: string; name: string; current: boolean }) => {
    if (form.company === company.ulid) return;
    if (company.current) {
        form.defaults('company', company.ulid);
        form.company = company.ulid;
        form.clearErrors('company');
        return;
    }
    // Customer, device and contract are the other company's own: what was filled in does not come along.
    if (!mustChooseCompany.value && form.isDirty && !confirm(t('tickets.change_company_confirm', { company: company.name }))) return;
    router.post(
        route(switchRoute, company.ulid),
        { then: 'ticket' },
        // The form of the company moved to starts new, with that company chosen (a post keeps the page's state by itself).
        { preserveState: 'errors', onStart: () => (switching.value = true), onFinish: () => (switching.value = false) },
    );
};

const devicePickOptions = useDevicePicks(() => props.devicePicks, form);

const selectedAsset = ref<AssetOption | null>(props.preset.asset);

// The person reporting: someone with an account (the customer's, or our staff), or a name typed by hand.
const contactMode = ref<'system' | 'manual'>(props.contactPeople.length ? 'system' : 'manual');
const contactId = ref<number | null>(null);
const pickContact = () => {
    const person = props.contactPeople.find((p) => p.id === contactId.value);
    form.contact_name = person?.name ?? '';
    form.contact_phone = person?.phone ?? '';
};
// Only when the user flips it: offering the asset's user also sets the mode, and must keep the name.
const clearContact = () => {
    contactId.value = null;
    form.contact_name = '';
    form.contact_phone = '';
};
// Another customer means other people: a picked person who is no longer listed is let go.
watch(
    () => props.contactPeople,
    (people) => {
        if (contactMode.value === 'system' && contactId.value && !people.some((p) => p.id === contactId.value)) {
            contactId.value = null;
            pickContact();
        }
        if (!people.length) contactMode.value = 'manual';
    },
);
// Is the device a registered asset, or one described by hand?
const deviceMode = ref<'registered' | 'unregistered'>('registered');
watch(deviceMode, (mode) => {
    form.clearErrors('asset_id');
    if (mode === 'unregistered' && selectedAsset.value) clearAsset();
});

// The regular user of the asset is most likely the one reporting: offered, never overwriting what was typed.
const offerContact = (asset: AssetOption | null) => {
    if (asset?.used_by && form.contact_name.trim() === '') {
        form.contact_name = asset.used_by;
        contactId.value = props.contactPeople.find((p) => p.name === asset.used_by)?.id ?? null;
        contactMode.value = contactId.value ? 'system' : 'manual';
    }
};
offerContact(props.preset.asset);
const assetSearch = ref('');

// Ask the server for the assets / covering contracts that match what is filled in so far.
const reload = (only: string[]) =>
    router.reload({
        only,
        data: { customer_id: form.customer_id ?? undefined, asset_id: form.asset_id ?? undefined, asset_search: assetSearch.value || undefined },
        replace: true,
    });

let timer: ReturnType<typeof setTimeout> | undefined;
watch(assetSearch, () => {
    clearTimeout(timer);
    timer = setTimeout(() => reload(['assetOptions']), 300);
});

watch(
    () => form.customer_id,
    () => {
        if (selectedAsset.value && selectedAsset.value.customer_id !== form.customer_id) {
            selectedAsset.value = null;
            form.asset_id = null;
        }
        reload(['contracts', 'customerContracts', 'assetOptions', 'contactPeople', 'sites']);
    },
);

const pickAsset = (asset: AssetOption) => {
    selectedAsset.value = asset;
    form.asset_id = asset.id;
    form.clearErrors('asset_id');
    if (asset.customer_id) form.customer_id = asset.customer_id;
    offerContact(asset);
    assetSearch.value = '';
    reload(['contracts', 'customerContracts']);
};

const clearAsset = () => {
    selectedAsset.value = null;
    form.asset_id = null;
    reload(['contracts', 'customerContracts']);
};

// A covering contract from the list, or a job outside any: the only choice when none covers it.
const outside = ref(props.contracts.length === 0);
const contractChoice = computed({
    get: () => (outside.value ? 'outside' : String(form.contract_id ?? '')),
    set: (value: string) => {
        outside.value = value === 'outside';
        if (!outside.value) form.contract_id = Number(value);
        form.clearErrors('contract_id', 'outside_contract', 'contract_ref');
    },
});

// Keep the chosen contract valid when the list changes; the first covering one by default.
watch(
    () => props.contracts,
    (contracts, before) => {
        if (!contracts.some((c) => c.id === form.contract_id)) form.contract_id = contracts[0]?.id ?? null;
        if (!contracts.length) outside.value = true;
        else if (!before?.length) outside.value = false;
    },
);

const contract = computed(() => (outside.value ? null : (props.contracts.find((c) => c.id === form.contract_id) ?? null)));

// The form filled in by AI from what was told: only what it found, for the user to check.
interface TicketDraft {
    fields: Record<
        | 'title'
        | 'description'
        | 'contact_name'
        | 'contact_phone'
        | 'device_name'
        | 'device_brand'
        | 'device_model'
        | 'device_serial'
        | 'device_location'
        | 'device_ip'
        | 'source',
        string | null
    >;
    said_customer: string | null;
    customer: { id: number; name: string } | null;
    customers: { id: number; name: string }[];
    asset: AssetOption | null;
    assets: AssetOption[];
    assignee_id: number | null;
}
const draft = ref<TicketDraft | null>(null);
const takeAsset = async (asset: AssetOption) => {
    deviceMode.value = 'registered';
    await nextTick();
    pickAsset(asset);
};
// Counted so the title picker, which reads its title only when it opens, opens again on the drafted one.
const drafts = ref(0);
const applyDraft = async (found: TicketDraft, images: File[]) => {
    draft.value = found;
    form.clearErrors();
    const { fields } = found;
    if (fields.contact_name || fields.contact_phone) {
        contactMode.value = 'manual';
        contactId.value = null;
    }
    for (const [field, value] of Object.entries(fields) as [keyof TicketDraft['fields'], string | null][]) {
        if (value) form[field] = value;
    }
    if (found.assignee_id) {
        form.assignee_id = found.assignee_id;
        form.assignee_role = null;
        form.assignee_department_id = null;
    }
    drafts.value++;
    // The pictures shown to the AI go with the ticket too (at most 10 files, as AttachmentPicker).
    form.attachments = [...form.attachments, ...images.filter((image) => !form.attachments.includes(image))].slice(0, 10);
    if (found.customer) form.customer_id = found.customer.id;
    if (found.asset) await takeAsset(found.asset);
    // Not known by serial or code: described by hand, unless one is picked already.
    else if (!selectedAsset.value && (fields.device_name || fields.device_brand || fields.device_model || fields.device_serial))
        deviceMode.value = 'unregistered';
};

// The priority comes from the title (the server sets it the same way): shown, not picked.
const priority = computed(() => props.titlePriorities[form.title.trim()] ?? props.defaultPriority);
const sla = computed(() => contract.value?.slas[priority.value] ?? null);
const hours = (minutes: number) => t('contracts.hours', { hours: minutes / 60 });

// "In the system" with nothing picked from the list (a code or serial that matched nothing): say so
// at the asset field instead of sending — the server would only ask for the hand-typed device fields,
// which are hidden in this mode.
const submit = () => {
    if (deviceMode.value === 'registered' && !form.asset_id) {
        form.setError('asset_id', t('tickets.asset_not_picked'));
        scrollToFirstError();
        return;
    }
    form.transform((data) => (outside.value ? data : { ...data, outside_contract: null, contract_ref: '' })).post(route('service.tickets.store'), {
        preserveScroll: true,
        // Moved to another company in another tab: ask again, for the company open now.
        onError: (errors) => {
            if (errors.company) {
                form.company = null;
                window.scrollTo({ top: 0 });
            } else {
                scrollToFirstError();
            }
        },
    });
};

// A new customer's contact is most likely the one reporting: offered, never overwriting what was typed.
const customerCreated = (contact: { name: string; phone: string }) => {
    form.clearErrors('customer_id');
    if (form.contact_name.trim() === '' && form.contact_phone.trim() === '') {
        form.contact_name = contact.name;
        form.contact_phone = contact.phone;
    }
};

// A project for a customer with none running, added without leaving the form.
const customerName = computed(() => props.customers.find((c) => c.id === form.customer_id)?.name ?? '');
const canAddProject = computed(
    () => props.can.createContract && form.customer_id !== null && !props.contracts.length && !props.customerContracts.length,
);
const addingProject = ref(false);
const isoDate = (date: Date) => date.toLocaleDateString('en-CA');
const project = useForm({
    customer_id: null as number | null,
    asset_id: null as number | null,
    contract_no: '',
    title: '',
    starts_on: '',
    ends_on: '',
    service_window: '8x5',
});
const addProject = () => {
    const today = new Date();
    project.reset();
    project.clearErrors();
    project.customer_id = form.customer_id;
    project.asset_id = form.asset_id;
    project.starts_on = isoDate(today);
    project.ends_on = isoDate(new Date(today.getFullYear() + 1, today.getMonth(), today.getDate() - 1));
    addingProject.value = true;
};
const saveProject = () =>
    project.post(route('contract.quick.contract'), {
        preserveScroll: true,
        preserveState: true,
        // The new project is then the only covering one, and gets chosen (watch on contracts).
        onSuccess: () => {
            addingProject.value = false;
            reload(['contracts', 'customerContracts']);
        },
    });

const selectClass = 'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('tickets.create')" />

        <div class="p-4">
            <Heading :title="t('tickets.create')" />

            <!-- Always on top, one press: the rest of the form opens for the company pressed. -->
            <section v-if="ticketCompanies.length" class="mb-6 space-y-2">
                <p id="company_label" class="text-sm font-medium">{{ t('tickets.choose_company') }} <span class="text-red-600">*</span></p>
                <div role="group" aria-labelledby="company_label" class="flex flex-wrap gap-2">
                    <button
                        v-for="company in ticketCompanies"
                        :key="company.ulid"
                        type="button"
                        class="flex min-h-11 items-center gap-2 rounded-md border px-4 text-sm disabled:cursor-not-allowed disabled:opacity-60"
                        :class="
                            form.company === company.ulid
                                ? ['border-transparent font-medium', companyColor(company.ulid, ticketCompanies).badge]
                                : 'border-input hover:bg-muted'
                        "
                        :aria-pressed="form.company === company.ulid"
                        :disabled="switching || !company.can_open"
                        :title="company.can_open ? undefined : t('tickets.company_no_permission')"
                        @click="chooseCompany(company)"
                    >
                        <Check v-if="form.company === company.ulid" class="size-4" />
                        <span v-else class="size-2.5 shrink-0 rounded-full" :class="companyColor(company.ulid, ticketCompanies).dot" />
                        {{ company.name }}
                    </button>
                </div>
                <InputError :message="form.errors.company" />
                <p v-if="mustChooseCompany" class="text-sm text-muted-foreground">{{ t('tickets.choose_company_hint') }}</p>
                <p v-if="mustChooseCompany && preset.asset" class="text-sm text-amber-700 dark:text-amber-400">
                    {{ t('tickets.company_loses_asset', { asset: preset.asset.asset_code }) }}
                </p>
            </section>

            <AiDraftBox
                v-if="can.aiDraft"
                class="mb-8 transition-opacity"
                :class="{ 'opacity-50': mustChooseCompany }"
                :inert="mustChooseCompany"
                :action="route('service.tickets.ai-draft')"
                :title="t('ai.ticket.title')"
                :hint="t('ai.ticket.hint')"
                :placeholder="t('ai.ticket.placeholder')"
                :apply="applyDraft"
            >
                <template v-if="draft">
                    <div v-if="draft.customers.length && !form.customer_id" class="grid gap-2 text-sm">
                        <p>{{ t('ai.ticket.pick_customer') }}</p>
                        <div class="flex flex-wrap gap-2">
                            <Button
                                v-for="customer in draft.customers"
                                :key="customer.id"
                                type="button"
                                size="sm"
                                variant="outline"
                                @click="form.customer_id = customer.id"
                                >{{ customer.name }}</Button
                            >
                        </div>
                    </div>
                    <p v-else-if="draft.said_customer && !form.customer_id" class="text-sm">
                        {{ t('ai.ticket.no_customer', { name: draft.said_customer }) }}
                    </p>
                    <div v-if="draft.assets.length && !selectedAsset" class="grid gap-2 text-sm">
                        <p>{{ t('ai.ticket.pick_asset') }}</p>
                        <div class="flex flex-wrap gap-2">
                            <Button v-for="asset in draft.assets" :key="asset.id" type="button" size="sm" variant="outline" @click="takeAsset(asset)">
                                {{ asset.asset_code }} · {{ asset.name }}
                            </Button>
                        </div>
                    </div>
                </template>
            </AiDraftBox>

            <form
                class="space-y-8 transition-opacity"
                :class="{ 'opacity-50': mustChooseCompany }"
                :inert="mustChooseCompany"
                @submit.prevent="submit"
            >
                <section class="grid gap-6 sm:grid-cols-2">
                    <div v-if="(customers.length || can.createCustomer) && !customerAccount" class="grid content-start gap-2 sm:col-span-2">
                        <Label for="customer_id" required>{{ t('tickets.customer') }}</Label>
                        <CustomerPicker
                            id="customer_id"
                            v-model="form.customer_id"
                            :customers="customers"
                            :can-create="can.createCustomer"
                            required
                            @created="customerCreated"
                        />
                        <InputError :message="form.errors.customer_id" />
                    </div>

                    <fieldset class="grid content-start gap-2 sm:col-span-2">
                        <legend class="mb-2 text-sm font-medium">{{ t('tickets.device_mode') }}</legend>
                        <div class="flex flex-wrap gap-6">
                            <label v-for="mode in ['registered', 'unregistered'] as const" :key="mode" class="flex items-start gap-2 text-sm">
                                <input v-model="deviceMode" type="radio" :value="mode" class="mt-0.5 size-4" />
                                <span>
                                    {{ t(`tickets.device_modes.${mode}`) }}
                                    <span class="block text-xs text-muted-foreground">{{ t(`tickets.device_modes_hint.${mode}`) }}</span>
                                </span>
                            </label>
                        </div>
                    </fieldset>

                    <!-- A device not in the system: what it is, as told -->
                    <div v-if="deviceMode === 'unregistered'" class="grid gap-6 rounded-md border p-4 sm:col-span-2 sm:grid-cols-2">
                        <div class="grid content-start gap-2 sm:col-span-2">
                            <Label for="device_name" required>{{ t('tickets.device_name') }}</Label>
                            <Input id="device_name" v-model="form.device_name" required :placeholder="t('tickets.device_name_placeholder')" />
                            <QuickPicks v-model="form.device_name" :options="devicePickOptions.names" />
                            <InputError :message="form.errors.device_name" />
                        </div>
                        <div class="grid content-start gap-2">
                            <Label for="device_brand" required>{{ t('tickets.device_brand') }}</Label>
                            <Input id="device_brand" v-model="form.device_brand" required :placeholder="t('tickets.device_unknown_placeholder')" />
                            <QuickPicks v-model="form.device_brand" :options="devicePickOptions.brands" />
                            <InputError :message="form.errors.device_brand" />
                        </div>
                        <div class="grid content-start gap-2">
                            <Label for="device_model" required>{{ t('tickets.device_model') }}</Label>
                            <Input id="device_model" v-model="form.device_model" required :placeholder="t('tickets.device_unknown_placeholder')" />
                            <QuickPicks v-model="form.device_model" :options="devicePickOptions.models" />
                            <InputError :message="form.errors.device_model" />
                        </div>
                        <div class="grid content-start gap-2">
                            <Label for="device_serial" required>{{ t('tickets.device_serial') }}</Label>
                            <Input
                                id="device_serial"
                                v-model="form.device_serial"
                                required
                                class="font-mono"
                                :placeholder="t('tickets.device_unknown_placeholder')"
                            />
                            <QuickPicks v-model="form.device_serial" :options="['-']" />
                            <InputError :message="form.errors.device_serial" />
                        </div>
                        <div class="grid content-start gap-2">
                            <Label for="device_ip">{{ t('tickets.device_ip') }}</Label>
                            <Input id="device_ip" v-model="form.device_ip" class="font-mono" placeholder="192.168.1.10" />
                            <InputError :message="form.errors.device_ip" />
                        </div>
                        <div class="grid content-start gap-2 sm:col-span-2">
                            <Label for="device_location">{{ t('tickets.device_location') }}</Label>
                            <!-- The customer's sites to pick from (menu Customers → Sites), or typed -->
                            <Input
                                id="device_location"
                                v-model="form.device_location"
                                list="customer_sites"
                                autocomplete="off"
                                :placeholder="sites.length ? t('tickets.device_location_pick') : ''"
                            />
                            <datalist id="customer_sites">
                                <option v-for="site in sites" :key="site" :value="site" />
                            </datalist>
                            <InputError :message="form.errors.device_location" />
                        </div>
                    </div>

                    <div v-else class="grid content-start gap-2 sm:col-span-2">
                        <Label for="asset_search">{{ t('tickets.asset') }}</Label>
                        <div v-if="selectedAsset" class="flex items-center justify-between rounded-md border px-3 py-2 text-sm">
                            <span>
                                <span class="font-mono text-xs">{{ selectedAsset.asset_code }}</span>
                                <span class="ml-2">{{ selectedAsset.name }}</span>
                                <span class="ml-2 text-xs text-muted-foreground">{{
                                    [selectedAsset.category, selectedAsset.branch].filter(Boolean).join(' · ')
                                }}</span>
                            </span>
                            <button type="button" class="text-xs text-primary underline-offset-4 hover:underline" @click="clearAsset">
                                {{ t('tickets.change_asset') }}
                            </button>
                        </div>
                        <template v-else>
                            <Input
                                id="asset_search"
                                v-model="assetSearch"
                                type="search"
                                required
                                :placeholder="t('tickets.asset_search_placeholder')"
                                autocomplete="off"
                            />
                            <!-- Like the item picker of an issue/loan request: photo, code and name, then what it is -->
                            <ul v-if="assetSearch && assetOptions.length" class="max-h-96 divide-y overflow-y-auto rounded-md border text-sm">
                                <li v-for="asset in assetOptions" :key="asset.id" class="flex items-center gap-3 px-3 py-2 hover:bg-muted/50">
                                    <ListThumb :src="asset.photo" :alt="asset.name" />
                                    <button type="button" class="min-w-0 flex-1 text-left" @click="pickAsset(asset)">
                                        <span class="font-mono text-xs">{{ asset.asset_code }}</span>
                                        {{ asset.name }}
                                        <span class="block truncate text-xs text-muted-foreground">{{
                                            [asset.brand, asset.model, asset.serial_number, asset.category, asset.branch].filter(Boolean).join(' · ')
                                        }}</span>
                                    </button>
                                    <Button type="button" size="sm" variant="outline" @click="pickAsset(asset)">{{ t('tickets.pick_asset') }}</Button>
                                </li>
                            </ul>
                            <p v-else-if="assetSearch" class="text-xs text-muted-foreground">{{ t('common.no_results') }}</p>
                        </template>
                        <InputError :message="form.errors.asset_id" />
                    </div>

                    <div v-if="!customerAccount" class="grid content-start gap-2 sm:col-span-2">
                        <!-- Required: a covering contract of the customer, or why the job is outside any -->
                        <Label :for="contracts.length ? 'contract_id' : 'outside_contract'" required>{{ t('tickets.contract') }}</Label>
                        <select v-if="contracts.length" id="contract_id" v-model="contractChoice" required :class="selectClass">
                            <option v-for="c in contracts" :key="c.id" :value="String(c.id)">
                                {{ c.contract_no }} — {{ c.title }} ({{ c.service_window }})
                            </option>
                            <option value="outside">{{ t('tickets.outside_option') }}</option>
                        </select>
                        <p v-else-if="form.customer_id" class="rounded-md bg-muted px-3 py-2 text-xs text-muted-foreground">
                            {{
                                customerContracts.length
                                    ? t('tickets.device_not_in_project', { projects: customerContracts.join(', ') })
                                    : t('tickets.outside_none_hint')
                            }}
                        </p>
                        <p v-else class="rounded-md bg-muted px-3 py-2 text-xs text-muted-foreground">{{ t('tickets.contract_pick_customer') }}</p>
                        <InputError :message="form.errors.contract_id" />
                        <div v-if="canAddProject" class="flex flex-wrap items-center gap-3 text-sm">
                            <span>{{ t('tickets.project_missing') }}</span>
                            <Button type="button" size="sm" variant="outline" @click="addProject">
                                <Plus class="size-4" />
                                {{ t('tickets.add_project') }}
                            </Button>
                        </div>

                        <div v-if="outside && form.customer_id" class="grid gap-4 sm:grid-cols-2">
                            <div class="grid content-start gap-2">
                                <Label for="outside_contract" required>{{ t('tickets.outside_contract') }}</Label>
                                <select id="outside_contract" v-model="form.outside_contract" required :class="selectClass">
                                    <option :value="null" disabled>{{ t('tickets.outside_choose') }}</option>
                                    <option v-for="type in outsideTypes" :key="type" :value="type">{{ t(`tickets.outside_types.${type}`) }}</option>
                                </select>
                                <InputError :message="form.errors.outside_contract" />
                            </div>
                            <div class="grid content-start gap-2">
                                <Label for="contract_ref" :required="form.outside_contract === 'other'">{{ t('tickets.outside_ref') }}</Label>
                                <Input
                                    id="contract_ref"
                                    v-model="form.contract_ref"
                                    :required="form.outside_contract === 'other'"
                                    :placeholder="
                                        t(
                                            form.outside_contract === 'other'
                                                ? 'tickets.outside_ref_other_placeholder'
                                                : 'tickets.outside_ref_placeholder',
                                        )
                                    "
                                />
                                <InputError :message="form.errors.contract_ref" />
                            </div>
                        </div>
                    </div>
                </section>

                <section class="grid gap-6 sm:grid-cols-2">
                    <div class="grid content-start gap-2 sm:col-span-2">
                        <Label for="title" required>{{ t('tickets.title_field') }}</Label>
                        <TicketTitlePicker :key="drafts" v-model="form.title" />
                        <InputError :message="form.errors.title" />
                    </div>

                    <div class="grid content-start gap-2 sm:col-span-2">
                        <Label for="description" :required="!customerAccount">{{ t('tickets.description_field') }}</Label>
                        <textarea
                            id="description"
                            v-model="form.description"
                            :required="!customerAccount"
                            rows="4"
                            class="shadow-xs w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                        />
                        <InputError :message="form.errors.description" />
                    </div>

                    <div class="grid content-start gap-2">
                        <Label>{{ t('tickets.priority') }}</Label>
                        <div class="flex h-9 items-center gap-2">
                            <TicketPriorityBadge :priority="priority" />
                            <span class="text-xs text-muted-foreground">{{ t('tickets.priority_from_title') }}</span>
                        </div>
                        <p v-if="contract" class="text-xs text-muted-foreground">
                            <template v-if="sla">
                                {{ t('tickets.sla_response') }} {{ hours(sla.response_minutes) }} · {{ t('tickets.sla_resolve') }}
                                {{ hours(sla.resolve_minutes) }} ({{ contract.service_window }})
                            </template>
                            <template v-else>{{ t('tickets.sla_states.none') }}</template>
                        </p>
                    </div>

                    <div v-if="!customerAccount" class="grid content-start gap-2">
                        <Label for="source" required>{{ t('tickets.source') }}</Label>
                        <select id="source" v-model="form.source" :class="selectClass">
                            <option v-for="source in sources" :key="source" :value="source">{{ t(`tickets.sources.${source}`) }}</option>
                        </select>
                        <InputError :message="form.errors.source" />
                    </div>

                    <div class="grid content-start gap-2">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <Label for="contact_name" :required="!customerAccount">{{ t('tickets.contact_name') }}</Label>
                            <div v-if="contactPeople.length" class="flex gap-4 text-xs">
                                <label v-for="mode in ['system', 'manual'] as const" :key="mode" class="flex items-center gap-1.5">
                                    <input v-model="contactMode" type="radio" :value="mode" class="size-3.5" @change="clearContact" />
                                    {{ t(`tickets.contact_modes.${mode}`) }}
                                </label>
                            </div>
                        </div>
                        <select
                            v-if="contactMode === 'system'"
                            id="contact_name"
                            v-model="contactId"
                            :required="!customerAccount"
                            :class="selectClass"
                            @change="pickContact"
                        >
                            <option :value="null" :disabled="!customerAccount">{{ t('tickets.contact_pick') }}</option>
                            <option v-for="person in contactPeople" :key="person.id" :value="person.id">
                                {{ person.name }}{{ person.position ? ` (${person.position})` : '' }}
                            </option>
                        </select>
                        <Input v-else id="contact_name" v-model="form.contact_name" :required="!customerAccount" />
                        <InputError :message="form.errors.contact_name" />
                    </div>

                    <div class="grid content-start gap-2">
                        <Label for="contact_phone" :required="!customerAccount">{{ t('tickets.contact_phone') }}</Label>
                        <Input id="contact_phone" v-model="form.contact_phone" type="tel" :required="!customerAccount" />
                        <InputError :message="form.errors.contact_phone" />
                    </div>

                    <div v-if="assignees.length" class="grid content-start gap-2 sm:col-span-2">
                        <Label for="assignee_id" required>{{ t('tickets.assignee') }}</Label>
                        <AssigneeSelect
                            id="assignee_id"
                            v-model:user="form.assignee_id"
                            v-model:department="form.assignee_department_id"
                            v-model:role="form.assignee_role"
                            :people="assignees"
                            :departments="assigneeDepartments"
                            :roles="assigneeRoles"
                            :empty="t('tickets.choose_assignee')"
                            must-choose
                            :class="selectClass"
                            required
                        />
                        <p class="text-xs text-muted-foreground">{{ t('tickets.assign_role_hint') }}</p>
                        <InputError :message="form.errors.assignee_id || form.errors.assignee_department_id || form.errors.assignee_role" />
                    </div>

                    <div class="grid content-start gap-2 sm:col-span-2">
                        <Label>{{ t('attachments.title') }}</Label>
                        <AttachmentPicker v-model="form.attachments" images :errors="form.errors" />
                    </div>
                </section>

                <div class="flex items-center gap-3">
                    <Button :disabled="form.processing" class="h-auto min-h-9 whitespace-normal">{{
                        currentCompany ? t('tickets.create_for', { company: currentCompany.name }) : t('tickets.create')
                    }}</Button>
                    <Button variant="outline" as-child>
                        <Link :href="route('service.tickets.index')">{{ t('common.cancel') }}</Link>
                    </Button>
                </div>
            </form>

            <Dialog v-model:open="addingProject">
                <DialogContent>
                    <form class="space-y-4" @submit.prevent="saveProject">
                        <DialogHeader>
                            <DialogTitle>{{ t('tickets.add_project') }}</DialogTitle>
                            <DialogDescription>{{ t('tickets.add_project_hint', { customer: customerName }) }}</DialogDescription>
                        </DialogHeader>
                        <div class="grid gap-2">
                            <Label for="project_no" required>{{ t('tickets.project_no') }}</Label>
                            <Input id="project_no" v-model="project.contract_no" required maxlength="50" />
                            <InputError :message="project.errors.contract_no || project.errors.customer_id" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="project_title" required>{{ t('tickets.project_title') }}</Label>
                            <Input id="project_title" v-model="project.title" required maxlength="255" />
                            <InputError :message="project.errors.title" />
                        </div>
                        <div class="grid grid-cols-2 gap-4">
                            <div class="grid content-start gap-2">
                                <Label for="project_starts_on" required>{{ t('contracts.starts_on') }}</Label>
                                <Input id="project_starts_on" v-model="project.starts_on" type="date" required />
                                <InputError :message="project.errors.starts_on" />
                            </div>
                            <div class="grid content-start gap-2">
                                <Label for="project_ends_on" required>{{ t('contracts.ends_on') }}</Label>
                                <Input id="project_ends_on" v-model="project.ends_on" type="date" required />
                                <InputError :message="project.errors.ends_on" />
                            </div>
                        </div>
                        <div class="grid gap-2">
                            <Label for="project_window" required>{{ t('contracts.service_window') }}</Label>
                            <select id="project_window" v-model="project.service_window" :class="selectClass">
                                <option v-for="serviceWindow in serviceWindows" :key="serviceWindow" :value="serviceWindow">
                                    {{ serviceWindow }}
                                </option>
                            </select>
                            <InputError :message="project.errors.service_window || (project.errors as Record<string, string>).asset_ids" />
                        </div>
                        <DialogFooter>
                            <Button type="button" variant="outline" @click="addingProject = false">{{ t('common.cancel') }}</Button>
                            <Button :disabled="project.processing">{{ t('tickets.add_project') }}</Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>
        </div>
    </AppLayout>
</template>
