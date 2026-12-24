<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import ProblemTicketSearch, { type TicketRow } from '@/components/ProblemTicketSearch.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { t } from '@/lib/i18n';
import { scrollToFirstError } from '@/lib/scrollToFirstError';
import type { BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    problem: { ulid: string; problem_no: string; title: string; description: string; priority: string; owner_id: number | null } | null;
    // The ticket it is opened from, with the earlier ones of the same device.
    presetTickets: TicketRow[];
    priorities: string[];
    owners: { id: number; name: string }[];
    ticketOptions: TicketRow[];
}>();

const title = props.problem ? t('problems.edit') : t('problems.create');
const breadcrumbs: BreadcrumbItem[] = [
    { title: t('problems.title'), href: route('problem.problems.index') },
    { title: props.problem?.problem_no ?? title, href: '#' },
];

const tickets = ref<TicketRow[]>([...props.presetTickets]);
const options = computed(() => props.ticketOptions.filter((option) => !tickets.value.some((ticket) => ticket.ulid === option.ulid)));

const form = useForm({
    title: props.problem?.title ?? props.presetTickets[0]?.title ?? '',
    description: props.problem?.description ?? '',
    priority: props.problem?.priority ?? 'medium',
    owner_id: props.problem?.owner_id ?? null,
});

const submit = () => {
    const options = { onError: scrollToFirstError };
    if (props.problem) {
        form.put(route('problem.problems.update', props.problem.ulid), options);
    } else {
        form.transform((data) => ({ ...data, tickets: tickets.value.map((ticket) => ticket.ulid) })).post(route('problem.problems.store'), options);
    }
};
const fieldClass = 'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs';
const ticketError = computed(() => Object.entries(form.errors).find(([key]) => key.startsWith('tickets'))?.[1]);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="title" />

        <div class="max-w-3xl p-4">
            <Heading :title="title" />

            <form class="space-y-6" novalidate @submit.prevent="submit">
                <div class="grid gap-2">
                    <Label for="title">{{ t('problems.subject') }} *</Label>
                    <Input id="title" v-model="form.title" maxlength="255" :placeholder="t('problems.subject_hint')" />
                    <InputError :message="form.errors.title" />
                </div>
                <div class="grid gap-2">
                    <Label for="description">{{ t('problems.details') }} *</Label>
                    <textarea id="description" v-model="form.description" rows="5" :placeholder="t('problems.details_hint')" :class="fieldClass" />
                    <InputError :message="form.errors.description" />
                </div>
                <div class="grid gap-6 sm:grid-cols-2">
                    <div class="grid gap-2">
                        <Label for="priority">{{ t('problems.priority') }} *</Label>
                        <select id="priority" v-model="form.priority" :class="fieldClass">
                            <option v-for="priority in priorities" :key="priority" :value="priority">
                                {{ t(`tickets.priorities.${priority}`) }}
                            </option>
                        </select>
                        <InputError :message="form.errors.priority" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="owner_id">{{ t('problems.owner') }}</Label>
                        <select id="owner_id" v-model="form.owner_id" :class="fieldClass">
                            <option :value="null">{{ t('problems.no_owner') }}</option>
                            <option v-for="owner in owners" :key="owner.id" :value="owner.id">{{ owner.name }}</option>
                        </select>
                        <InputError :message="form.errors.owner_id" />
                    </div>
                </div>

                <div v-if="!problem" class="grid gap-2">
                    <p class="text-sm font-medium">{{ t('problems.tickets') }}</p>
                    <ul v-if="tickets.length" class="divide-y rounded-md border text-sm">
                        <li v-for="ticket in tickets" :key="ticket.ulid" class="flex items-center justify-between gap-3 px-3 py-2">
                            <span class="min-w-0 truncate"
                                ><span class="font-mono">{{ ticket.ticket_no }}</span> {{ ticket.title }}</span
                            >
                            <Button type="button" size="sm" variant="ghost" @click="tickets = tickets.filter((row) => row.ulid !== ticket.ulid)">
                                {{ t('problems.unlink') }}
                            </Button>
                        </li>
                    </ul>
                    <ProblemTicketSearch :options="options" @pick="tickets.push($event)" />
                    <InputError :message="ticketError" />
                </div>

                <div class="flex gap-2">
                    <Button :disabled="form.processing">{{ problem ? t('common.save') : t('problems.create') }}</Button>
                    <Button variant="ghost" as-child>
                        <Link :href="problem ? route('problem.problems.show', problem.ulid) : route('problem.problems.index')">{{
                            t('common.cancel')
                        }}</Link>
                    </Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
