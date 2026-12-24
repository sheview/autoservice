<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import ProblemAiButton, { type AiAnalysis } from '@/components/ProblemAiButton.vue';
import ProblemTicketSearch, { type TicketRow } from '@/components/ProblemTicketSearch.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFormFill } from '@/composables/useFormFill';
import AppLayout from '@/layouts/AppLayout.vue';
import { t } from '@/lib/i18n';
import { postJson } from '@/lib/postJson';
import { scrollToFirstError } from '@/lib/scrollToFirstError';
import type { BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    problem: { ulid: string; problem_no: string; title: string; description: string; priority: string; owner_id: number | null } | null;
    // The ticket it is opened from, with the earlier ones of the same device, and what they add up to.
    presetTickets: TicketRow[];
    summary: Record<string, unknown> | null;
    priorities: string[];
    owners: { id: number; name: string }[];
    titles: string[];
    ticketOptions: TicketRow[];
    can: { ai: boolean };
}>();

const title = props.problem ? t('problems.edit') : t('problems.create');
const breadcrumbs: BreadcrumbItem[] = [
    { title: t('problems.title'), href: route('problem.problems.index') },
    { title: props.problem?.problem_no ?? title, href: '#' },
];

const tickets = ref<TicketRow[]>([...props.presetTickets]);
const ulids = computed(() => tickets.value.map((ticket) => ticket.ulid));
const options = computed(() => props.ticketOptions.filter((option) => !ulids.value.includes(option.ulid)));

const form = useForm({
    title: props.problem?.title ?? '',
    description: props.problem?.description ?? '',
    priority: props.problem?.priority ?? 'medium',
    owner_id: props.problem?.owner_id ?? null,
    root_cause: '',
    workaround: '',
    analysis_method: null as string | null,
    five_whys: [] as string[],
});
const fill = useFormFill(form);
if (props.summary) fill(props.summary);

// The tickets changed: count again. Only the last answer counts when several are on the way.
let asked = 0;
const summarise = async () => {
    const turn = ++asked;
    if (!ulids.value.length) return;
    try {
        const summary = await postJson<Record<string, unknown>>(route('problem.problems.summary'), { tickets: ulids.value });
        if (turn === asked) fill(summary);
    } catch {
        // Only a help: the form can be written by hand.
    }
};
const add = (ticket: TicketRow) => {
    tickets.value.push(ticket);
    summarise();
};
const remove = (ticket: TicketRow) => {
    tickets.value = tickets.value.filter((row) => row.ulid !== ticket.ulid);
    summarise();
};
const useAnalysis = (analysis: AiAnalysis) => {
    fill({ ...analysis });
};

const submit = () => {
    const options = { onError: scrollToFirstError };
    if (props.problem) {
        form.transform(({ title, description, priority, owner_id }) => ({ title, description, priority, owner_id })).put(
            route('problem.problems.update', props.problem.ulid),
            options,
        );
    } else {
        form.transform((data) => ({ ...data, tickets: ulids.value })).post(route('problem.problems.store'), options);
    }
};
const fieldClass = 'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs';
const ticketError = computed(() => Object.entries(form.errors).find(([key]) => key.startsWith('tickets'))?.[1]);
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="title" />

        <div class="p-4">
            <Heading :title="title" :description="problem ? undefined : t('problems.form_hint')" />

            <form class="space-y-6" novalidate @submit.prevent="submit">
                <div class="grid items-start gap-6" :class="problem ? '' : 'lg:grid-cols-2'">
                    <div class="space-y-5">
                        <div v-if="!problem" class="grid gap-2">
                            <p class="text-sm font-medium">{{ t('problems.tickets') }}</p>
                            <ul v-if="tickets.length" class="max-h-56 divide-y overflow-y-auto rounded-md border text-sm">
                                <li v-for="ticket in tickets" :key="ticket.ulid" class="flex items-center justify-between gap-3 px-3 py-1.5">
                                    <span class="min-w-0 truncate"
                                        ><span class="font-mono">{{ ticket.ticket_no }}</span> {{ ticket.title }}</span
                                    >
                                    <Button type="button" size="sm" variant="ghost" @click="remove(ticket)">{{ t('problems.unlink') }}</Button>
                                </li>
                            </ul>
                            <ProblemTicketSearch :options="options" @pick="add" />
                            <InputError :message="ticketError" />
                        </div>

                        <div class="grid gap-2">
                            <Label for="title">{{ t('problems.subject') }} *</Label>
                            <Input id="title" v-model="form.title" list="problem_titles" maxlength="255" :placeholder="t('problems.subject_hint')" />
                            <datalist id="problem_titles">
                                <option v-for="option in titles" :key="option" :value="option" />
                            </datalist>
                            <InputError :message="form.errors.title" />
                        </div>
                        <div class="grid gap-5 sm:grid-cols-2">
                            <div class="grid content-start gap-2">
                                <Label for="priority">{{ t('problems.priority') }} *</Label>
                                <select id="priority" v-model="form.priority" :class="fieldClass">
                                    <option v-for="priority in priorities" :key="priority" :value="priority">
                                        {{ t(`tickets.priorities.${priority}`) }}
                                    </option>
                                </select>
                                <InputError :message="form.errors.priority" />
                            </div>
                            <div class="grid content-start gap-2">
                                <Label for="owner_id">{{ t('problems.owner') }}</Label>
                                <select id="owner_id" v-model="form.owner_id" :class="fieldClass">
                                    <option :value="null">{{ t('problems.no_owner') }}</option>
                                    <option v-for="owner in owners" :key="owner.id" :value="owner.id">{{ owner.name }}</option>
                                </select>
                                <InputError :message="form.errors.owner_id" />
                            </div>
                        </div>
                        <div class="grid gap-2">
                            <Label for="description">{{ t('problems.details') }} *</Label>
                            <textarea
                                id="description"
                                v-model="form.description"
                                rows="7"
                                :placeholder="t('problems.details_hint')"
                                :class="fieldClass"
                            />
                            <InputError :message="form.errors.description" />
                        </div>
                    </div>

                    <section v-if="!problem" class="space-y-5 rounded-md border p-4">
                        <div>
                            <h3 class="font-semibold">{{ t('problems.analysis') }}</h3>
                            <p class="text-sm text-muted-foreground">{{ t('problems.analysis_hint') }}</p>
                        </div>
                        <ProblemAiButton v-if="can.ai" :tickets="ulids" @done="useAnalysis" />
                        <div v-if="form.five_whys.length" class="grid gap-3">
                            <div v-for="(_, index) in form.five_whys" :key="index" class="grid gap-1.5">
                                <Label :for="`why_${index}`">{{ t('problems.why', { n: index + 1 }) }}</Label>
                                <textarea :id="`why_${index}`" v-model="form.five_whys[index]" rows="2" :class="fieldClass" />
                            </div>
                        </div>
                        <div class="grid gap-2">
                            <Label for="root_cause">{{ t('problems.likely_cause') }}</Label>
                            <textarea
                                id="root_cause"
                                v-model="form.root_cause"
                                rows="4"
                                :placeholder="t('problems.likely_cause_hint')"
                                :class="fieldClass"
                            />
                            <InputError :message="form.errors.root_cause" />
                        </div>
                        <div class="grid gap-2">
                            <Label for="workaround">{{ t('problems.workaround') }}</Label>
                            <textarea id="workaround" v-model="form.workaround" rows="4" :class="fieldClass" />
                            <p class="text-xs text-muted-foreground">{{ t('problems.workaround_hint') }}</p>
                            <InputError :message="form.errors.workaround" />
                        </div>
                    </section>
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
