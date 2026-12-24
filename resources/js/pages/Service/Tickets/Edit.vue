<script setup lang="ts">
import AttachmentList, { type Attachment } from '@/components/AttachmentList.vue';
import AttachmentPicker from '@/components/AttachmentPicker.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import QuickPicks from '@/components/QuickPicks.vue';
import TicketPriorityBadge from '@/components/TicketPriorityBadge.vue';
import TicketTitlePicker from '@/components/TicketTitlePicker.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useDevicePicks, type DevicePicks } from '@/composables/useDevicePicks';
import AppLayout from '@/layouts/AppLayout.vue';
import { t } from '@/lib/i18n';
import { scrollToFirstError } from '@/lib/scrollToFirstError';
import type { BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

const props = defineProps<{
    ticket: {
        ulid: string;
        ticket_no: string;
        title: string;
        description: string | null;
        priority: string;
        source: string;
        contact_name: string | null;
        contact_phone: string | null;
    };
    // The device when it is not in the system (typed by hand); null for a registered asset.
    device: {
        device_name: string | null;
        device_brand: string | null;
        device_model: string | null;
        device_serial: string | null;
        device_serial_unknown: boolean;
        device_location: string | null;
        device_ip: string | null;
    } | null;
    attachments: Attachment[];
    outOfContract: boolean;
    // Device names/brands/models to tap instead of typing (the company's most used, then common ones).
    devicePicks: DevicePicks | null;
    titlePriorities: Record<string, string>;
    defaultPriority: string;
    sources: string[];
}>();

const breadcrumbs: BreadcrumbItem[] = [
    { title: t('tickets.title'), href: route('service.tickets.index') },
    { title: props.ticket.ticket_no, href: route('service.tickets.show', props.ticket.ulid) },
    { title: t('tickets.edit'), href: route('service.tickets.edit', props.ticket.ulid) },
];

const form = useForm({
    title: props.ticket.title,
    description: props.ticket.description ?? '',
    source: props.ticket.source,
    contact_name: props.ticket.contact_name ?? '',
    contact_phone: props.ticket.contact_phone ?? '',
    device_name: props.device?.device_name ?? '',
    device_brand: props.device?.device_brand ?? '',
    device_model: props.device?.device_model ?? '',
    // Not known is shown, and sent, as "-".
    device_serial: props.device?.device_serial_unknown ? '-' : (props.device?.device_serial ?? ''),
    device_serial_unknown: props.device?.device_serial_unknown ?? false,
    device_location: props.device?.device_location ?? '',
    device_ip: props.device?.device_ip ?? '',
    attachments: [] as File[],
});

const devicePickOptions = useDevicePicks(() => props.devicePicks, form);

// The priority follows the title (the server sets it the same way): the same title keeps the ticket's.
const priority = computed(() =>
    form.title.trim() === props.ticket.title ? props.ticket.priority : (props.titlePriorities[form.title.trim()] ?? props.defaultPriority),
);

// Files go as multipart, which PHP only reads on POST: send a POST that says PUT.
const submit = () =>
    form
        .transform((data) => ({ ...data, _method: 'put' }))
        .post(route('service.tickets.update', props.ticket.ulid), {
            preserveScroll: true,
            onError: () => scrollToFirstError(),
        });

const selectClass = 'h-9 w-full rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('tickets.edit')" />

        <div class="p-4">
            <Heading :title="`${t('tickets.edit')} ${ticket.ticket_no}`" />

            <form class="grid gap-6 sm:grid-cols-2" @submit.prevent="submit">
                <div class="grid content-start gap-2 sm:col-span-2">
                    <Label for="title" required>{{ t('tickets.title_field') }}</Label>
                    <TicketTitlePicker v-model="form.title" />
                    <InputError :message="form.errors.title" />
                </div>

                <div class="grid content-start gap-2 sm:col-span-2">
                    <Label for="description">{{ t('tickets.description_field') }}</Label>
                    <textarea
                        id="description"
                        v-model="form.description"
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
                </div>

                <div class="grid content-start gap-2">
                    <Label for="source" required>{{ t('tickets.source') }}</Label>
                    <select id="source" v-model="form.source" :class="selectClass">
                        <option v-for="source in sources" :key="source" :value="source">{{ t(`tickets.sources.${source}`) }}</option>
                    </select>
                    <InputError :message="form.errors.source" />
                </div>

                <div class="grid content-start gap-2">
                    <Label for="contact_name">{{ t('tickets.contact_name') }}</Label>
                    <Input id="contact_name" v-model="form.contact_name" />
                    <InputError :message="form.errors.contact_name" />
                </div>

                <div class="grid content-start gap-2">
                    <Label for="contact_phone">{{ t('tickets.contact_phone') }}</Label>
                    <Input id="contact_phone" v-model="form.contact_phone" type="tel" />
                    <InputError :message="form.errors.contact_phone" />
                </div>

                <!-- A device not in the system: what it is, as told (a registered one is edited on its asset) -->
                <fieldset v-if="device" class="grid gap-6 rounded-md border p-4 sm:col-span-2 sm:grid-cols-2">
                    <legend class="px-1 text-sm font-medium">{{ t('tickets.device') }} ({{ t('tickets.device_unregistered_badge') }})</legend>
                    <div class="grid content-start gap-2">
                        <Label for="device_name" required>{{ t('tickets.device_name') }}</Label>
                        <Input id="device_name" v-model="form.device_name" :placeholder="t('tickets.device_name_placeholder')" />
                        <QuickPicks v-model="form.device_name" :options="devicePickOptions.names" />
                        <InputError :message="form.errors.device_name" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="device_brand" required>{{ t('tickets.device_brand') }}</Label>
                        <Input id="device_brand" v-model="form.device_brand" :placeholder="t('tickets.device_unknown_placeholder')" />
                        <QuickPicks v-model="form.device_brand" :options="devicePickOptions.brands" />
                        <InputError :message="form.errors.device_brand" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="device_model" required>{{ t('tickets.device_model') }}</Label>
                        <Input id="device_model" v-model="form.device_model" :placeholder="t('tickets.device_unknown_placeholder')" />
                        <QuickPicks v-model="form.device_model" :options="devicePickOptions.models" />
                        <InputError :message="form.errors.device_model" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="device_serial" required>{{ t('tickets.device_serial') }}</Label>
                        <Input
                            id="device_serial"
                            v-model="form.device_serial"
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
                    <div class="grid content-start gap-2">
                        <Label for="device_location">{{ t('tickets.device_location') }}</Label>
                        <Input id="device_location" v-model="form.device_location" />
                        <InputError :message="form.errors.device_location" />
                    </div>
                </fieldset>

                <div class="space-y-2 sm:col-span-2">
                    <AttachmentList :attachments="attachments" :can-delete="true" />
                    <AttachmentPicker v-model="form.attachments" images :errors="form.errors" />
                </div>

                <div class="flex items-center gap-3 sm:col-span-2">
                    <Button :disabled="form.processing">{{ t('common.save') }}</Button>
                    <Button variant="outline" as-child>
                        <Link :href="route('service.tickets.show', ticket.ulid)">{{ t('common.cancel') }}</Link>
                    </Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
