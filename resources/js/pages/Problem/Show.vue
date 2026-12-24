<script setup lang="ts">
import ChangeStatusBadge from '@/components/ChangeStatusBadge.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import ProblemAiButton, { type AiAnalysis } from '@/components/ProblemAiButton.vue';
import ProblemStatusBadge from '@/components/ProblemStatusBadge.vue';
import ProblemTicketSearch, { type TicketRow } from '@/components/ProblemTicketSearch.vue';
import StepProgress from '@/components/StepProgress.vue';
import TicketPriorityBadge from '@/components/TicketPriorityBadge.vue';
import TicketStatusBadge from '@/components/TicketStatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import WorkflowTimeline, { type WorkflowEvent } from '@/components/WorkflowTimeline.vue';
import { useFormFill } from '@/composables/useFormFill';
import AppLayout from '@/layouts/AppLayout.vue';
import { dateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { scrollToFirstError } from '@/lib/scrollToFirstError';
import type { BreadcrumbItem, SharedData } from '@/types';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    problem: {
        ulid: string;
        problem_no: string;
        title: string;
        description: string;
        priority: string;
        status: string;
        created_by_name: string | null;
        owner: string | null;
        analysis_method: string | null;
        five_whys: string[];
        fishbone: Record<string, string>;
        root_cause: string | null;
        workaround: string | null;
        resolution: string | null;
        monitor_until: string | null;
        is_known_error: boolean;
        known_error_at: string | null;
        closed_at: string | null;
        created_at: string;
    };
    tickets: TicketRow[];
    hiddenTickets: number;
    ticketOptions: TicketRow[];
    changes: { ulid: string; change_no: string; title: string; status: string; result: string | null }[];
    events: WorkflowEvent[];
    actions: string[];
    bones: string[];
    can: { update: boolean; ai: boolean; createChange: boolean };
}>();

const page = usePage<SharedData>();
const breadcrumbs: BreadcrumbItem[] = [
    { title: t('problems.title'), href: route('problem.problems.index') },
    { title: props.problem.problem_no, href: route('problem.problems.show', props.problem.ulid) },
];

const STEPS = ['open', 'investigating', 'known_error', 'pending_fix', 'monitoring', 'closed'];
const steps = STEPS.map((key) => ({ key, label: t(`problems.statuses.${key}`) }));
const step = computed(() => Math.max(0, STEPS.indexOf(props.problem.status)));

// ---- analysis
const analysis = useForm({
    analysis_method: props.problem.analysis_method,
    five_whys: Array.from({ length: 5 }, (_, index) => props.problem.five_whys[index] ?? ''),
    fishbone: Object.fromEntries(props.bones.map((bone) => [bone, props.problem.fishbone[bone] ?? ''])) as Record<string, string>,
    root_cause: props.problem.root_cause ?? '',
    workaround: props.problem.workaround ?? '',
});
// The AI's answer goes in the form, to be checked and saved; what is written there already stays.
const fillAnalysis = useFormFill(analysis);
const useAnalysis = ({ analysis_method, five_whys, root_cause, workaround }: AiAnalysis) => {
    const empty = {
        ...(analysis.root_cause ? {} : { root_cause }),
        ...(analysis.workaround ? {} : { workaround }),
        ...(analysis.five_whys.some(Boolean) || !five_whys.length
            ? {}
            : { analysis_method, five_whys: Array.from({ length: 5 }, (_, index) => five_whys[index] ?? '') }),
    };
    fillAnalysis(empty);
};
const saveAnalysis = () =>
    analysis.put(route('problem.problems.analysis', props.problem.ulid), { preserveScroll: true, onError: scrollToFirstError });
const analysisError = computed(() => Object.entries(analysis.errors).find(([key]) => /^(five_whys|fishbone)/.test(key))?.[1]);

// ---- moving on
const inDays = (days: number) => {
    const date = new Date(Date.now() + days * 86400000);
    return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`;
};
const chosen = ref<string | null>(null);
const move = useForm({ action: '', note: '', root_cause: '', workaround: '', resolution: '', monitor_until: '', confirmed: false });
const IMMEDIATE = ['investigate', 'plan_fix'];
const choose = (action: string) => {
    move.clearErrors();
    move.action = action;
    move.note = '';
    move.confirmed = false;
    // What is being typed in the analysis right now, not only what was saved.
    move.root_cause = analysis.root_cause;
    move.workaround = analysis.workaround;
    move.resolution = props.problem.resolution ?? '';
    move.monitor_until = inDays(30);
    if (IMMEDIATE.includes(action)) {
        chosen.value = null;
        send();
    } else {
        chosen.value = action;
    }
};
const send = () =>
    move.post(route('problem.problems.move', props.problem.ulid), {
        preserveScroll: true,
        onSuccess: () => {
            chosen.value = null;
            analysis.root_cause = props.problem.root_cause ?? '';
            analysis.workaround = props.problem.workaround ?? '';
        },
        onError: scrollToFirstError,
    });
const moveError = computed(() => (move.errors as Record<string, string>).action);

// ---- tickets and comments
const link = (ticket: TicketRow) =>
    router.post(route('problem.problems.tickets.store', props.problem.ulid), { ticket: ticket.ulid }, { preserveScroll: true });
const unlink = (ticket: TicketRow) =>
    router.delete(route('problem.problems.tickets.destroy', [props.problem.ulid, ticket.ulid]), { preserveScroll: true });
const comment = useForm({ body: '' });
const addComment = () =>
    comment.post(route('problem.problems.comments.store', props.problem.ulid), { preserveScroll: true, onSuccess: () => comment.reset() });

const fieldClass = 'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="problem.problem_no" />

        <div class="space-y-6 p-4">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-mono text-sm text-muted-foreground">{{ problem.problem_no }}</span>
                        <ProblemStatusBadge :status="problem.status" />
                        <TicketPriorityBadge :priority="problem.priority" />
                    </div>
                    <Heading :title="problem.title" />
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-for="action in actions"
                        :key="action"
                        :variant="['cancel', 'recur'].includes(action) ? 'outline' : 'default'"
                        :class="action === 'cancel' ? 'text-red-600' : ''"
                        :disabled="move.processing"
                        @click="choose(action)"
                    >
                        {{ t(`problems.actions.${action}`) }}
                    </Button>
                    <Button v-if="can.update" variant="outline" as-child>
                        <Link :href="route('problem.problems.edit', problem.ulid)">{{ t('common.edit') }}</Link>
                    </Button>
                </div>
            </div>

            <p v-if="page.props.flash.success" class="rounded-md bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-200">
                {{ page.props.flash.success }}
            </p>
            <InputError :message="moveError" />

            <StepProgress
                v-if="problem.status !== 'cancelled'"
                :steps="steps"
                :current="step"
                :state="problem.status === 'closed' ? 'done' : 'active'"
            />

            <form v-if="chosen" class="max-w-2xl space-y-4 rounded-md border p-4" novalidate @submit.prevent="send">
                <h3 class="font-semibold">{{ t(`problems.actions.${chosen}`) }}</h3>
                <template v-if="chosen === 'known_error'">
                    <div class="grid gap-2">
                        <Label for="move_root_cause">{{ t('problems.root_cause') }} *</Label>
                        <textarea id="move_root_cause" v-model="move.root_cause" rows="3" :class="fieldClass" />
                        <InputError :message="move.errors.root_cause" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="move_workaround">{{ t('problems.workaround') }}</Label>
                        <textarea id="move_workaround" v-model="move.workaround" rows="3" :class="fieldClass" />
                        <p class="text-xs text-muted-foreground">{{ t('problems.workaround_hint') }}</p>
                        <InputError :message="move.errors.workaround" />
                    </div>
                </template>
                <template v-else-if="chosen === 'monitor'">
                    <div class="grid gap-2">
                        <Label for="move_resolution">{{ t('problems.resolution') }} *</Label>
                        <textarea id="move_resolution" v-model="move.resolution" rows="3" :class="fieldClass" />
                        <InputError :message="move.errors.resolution" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="move_monitor_until">{{ t('problems.monitor_until') }} *</Label>
                        <input id="move_monitor_until" v-model="move.monitor_until" type="date" max="9999-12-31" :class="fieldClass" />
                        <InputError :message="move.errors.monitor_until" />
                    </div>
                </template>
                <template v-else>
                    <div v-if="chosen === 'close'" class="grid gap-2">
                        <label class="flex items-start gap-2 text-sm">
                            <input v-model="move.confirmed" type="checkbox" class="mt-0.5 size-4 rounded border-input" />
                            {{ t('problems.confirm_no_recurrence') }}
                        </label>
                        <InputError :message="move.errors.confirmed" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="move_note">{{ t(chosen === 'close' ? 'problems.note_close' : 'problems.note_reason') }} *</Label>
                        <textarea id="move_note" v-model="move.note" rows="3" :class="fieldClass" />
                        <InputError :message="move.errors.note" />
                    </div>
                </template>
                <div class="flex gap-2">
                    <Button :disabled="move.processing">{{ t('common.save') }}</Button>
                    <Button type="button" variant="ghost" @click="chosen = null">{{ t('common.back') }}</Button>
                </div>
            </form>

            <div class="grid gap-6 lg:grid-cols-3">
                <div class="space-y-6 lg:col-span-2">
                    <section class="space-y-2 rounded-md border p-4 text-sm">
                        <h3 class="font-semibold">{{ t('problems.details') }}</h3>
                        <p class="whitespace-pre-line">{{ problem.description }}</p>
                    </section>

                    <section class="space-y-4 rounded-md border p-4 text-sm">
                        <h3 class="font-semibold">{{ t('problems.analysis') }}</h3>
                        <form v-if="can.update" class="space-y-4" novalidate @submit.prevent="saveAnalysis">
                            <ProblemAiButton v-if="can.ai" :tickets="tickets.map((ticket) => ticket.ulid)" @done="useAnalysis" />
                            <div class="grid gap-2">
                                <Label for="analysis_method">{{ t('problems.method') }}</Label>
                                <select id="analysis_method" v-model="analysis.analysis_method" :class="fieldClass">
                                    <option :value="null">{{ t('problems.methods.none') }}</option>
                                    <option value="five_whys">{{ t('problems.methods.five_whys') }}</option>
                                    <option value="fishbone">{{ t('problems.methods.fishbone') }}</option>
                                </select>
                            </div>
                            <div v-if="analysis.analysis_method === 'five_whys'" class="space-y-3">
                                <div v-for="(_, index) in analysis.five_whys" :key="index" class="grid gap-1.5">
                                    <Label :for="`why_${index}`">{{ t('problems.why', { n: index + 1 }) }}</Label>
                                    <textarea
                                        :id="`why_${index}`"
                                        v-model="analysis.five_whys[index]"
                                        rows="1"
                                        :placeholder="t('problems.why_hint')"
                                        :class="fieldClass"
                                    />
                                </div>
                            </div>
                            <div v-else-if="analysis.analysis_method === 'fishbone'" class="grid gap-3 sm:grid-cols-2">
                                <div v-for="bone in bones" :key="bone" class="grid gap-1.5">
                                    <Label :for="`bone_${bone}`">{{ t(`problems.bones.${bone}`) }}</Label>
                                    <textarea :id="`bone_${bone}`" v-model="analysis.fishbone[bone]" rows="2" :class="fieldClass" />
                                </div>
                            </div>
                            <InputError :message="analysisError" />
                            <div class="grid gap-2">
                                <Label for="root_cause">{{ t('problems.root_cause') }}{{ problem.is_known_error ? ' *' : '' }}</Label>
                                <textarea id="root_cause" v-model="analysis.root_cause" rows="3" :class="fieldClass" />
                                <InputError :message="analysis.errors.root_cause" />
                            </div>
                            <div class="grid gap-2">
                                <Label for="workaround">{{ t('problems.workaround') }}</Label>
                                <textarea id="workaround" v-model="analysis.workaround" rows="3" :class="fieldClass" />
                                <p class="text-xs text-muted-foreground">{{ t('problems.workaround_hint') }}</p>
                                <InputError :message="analysis.errors.workaround" />
                            </div>
                            <Button :disabled="analysis.processing">{{ t('common.save') }}</Button>
                        </form>
                        <dl v-else class="space-y-3">
                            <template v-if="problem.analysis_method === 'five_whys'">
                                <div v-for="(why, index) in problem.five_whys" :key="index">
                                    <dt class="text-muted-foreground">{{ t('problems.why', { n: index + 1 }) }}</dt>
                                    <dd class="whitespace-pre-line">{{ why }}</dd>
                                </div>
                            </template>
                            <template v-else-if="problem.analysis_method === 'fishbone'">
                                <div v-for="bone in bones.filter((key) => problem.fishbone[key])" :key="bone">
                                    <dt class="text-muted-foreground">{{ t(`problems.bones.${bone}`) }}</dt>
                                    <dd class="whitespace-pre-line">{{ problem.fishbone[bone] }}</dd>
                                </div>
                            </template>
                            <div v-for="field in ['root_cause', 'workaround'] as const" :key="field">
                                <dt class="text-muted-foreground">{{ t(`problems.${field}`) }}</dt>
                                <dd class="whitespace-pre-line">{{ problem[field] ?? t('common.none') }}</dd>
                            </div>
                        </dl>
                    </section>

                    <section v-if="problem.resolution" class="space-y-2 rounded-md border p-4 text-sm">
                        <h3 class="font-semibold">{{ t('problems.resolution') }}</h3>
                        <p class="whitespace-pre-line">{{ problem.resolution }}</p>
                    </section>

                    <section class="space-y-4 rounded-md border p-4">
                        <h3 class="text-sm font-semibold">{{ t('problems.timeline') }}</h3>
                        <form class="space-y-2" @submit.prevent="addComment">
                            <textarea
                                v-model="comment.body"
                                rows="2"
                                :placeholder="t('problems.comment_hint')"
                                :aria-label="t('problems.comment')"
                                :class="fieldClass"
                            />
                            <InputError :message="comment.errors.body" />
                            <Button size="sm" :disabled="comment.processing || !comment.body.trim()">{{ t('problems.comment') }}</Button>
                        </form>
                        <WorkflowTimeline :events="events" lang="problems" />
                    </section>
                </div>

                <aside class="space-y-6">
                    <dl class="space-y-2 rounded-md border p-4 text-sm">
                        <div class="flex justify-between gap-3">
                            <dt class="text-muted-foreground">{{ t('problems.owner') }}</dt>
                            <dd>{{ problem.owner ?? t('problems.no_owner') }}</dd>
                        </div>
                        <div class="flex justify-between gap-3">
                            <dt class="text-muted-foreground">{{ t('problems.opened_by') }}</dt>
                            <dd>{{ problem.created_by_name }}</dd>
                        </div>
                        <div class="flex justify-between gap-3">
                            <dt class="text-muted-foreground">{{ t('problems.opened_at') }}</dt>
                            <dd>{{ dateTime(problem.created_at) }}</dd>
                        </div>
                        <div v-if="problem.known_error_at" class="flex justify-between gap-3">
                            <dt class="text-muted-foreground">{{ t('problems.known_error_at') }}</dt>
                            <dd>{{ dateTime(problem.known_error_at) }}</dd>
                        </div>
                        <div v-if="problem.monitor_until" class="flex justify-between gap-3">
                            <dt class="text-muted-foreground">{{ t('problems.monitor_until') }}</dt>
                            <dd>{{ problem.monitor_until }}</dd>
                        </div>
                        <div v-if="problem.closed_at" class="flex justify-between gap-3">
                            <dt class="text-muted-foreground">{{ t('problems.closed_at') }}</dt>
                            <dd>{{ dateTime(problem.closed_at) }}</dd>
                        </div>
                    </dl>

                    <section class="space-y-3 rounded-md border p-4 text-sm">
                        <h3 class="font-semibold">{{ t('problems.tickets') }} ({{ tickets.length + hiddenTickets }})</h3>
                        <p v-if="!tickets.length && !hiddenTickets" class="text-muted-foreground">{{ t('problems.tickets_none') }}</p>
                        <ul class="space-y-3">
                            <li v-for="ticket in tickets" :key="ticket.ulid" class="space-y-0.5">
                                <div class="flex flex-wrap items-center gap-2">
                                    <Link :href="route('service.tickets.show', ticket.ulid)" class="font-mono text-primary hover:underline">{{
                                        ticket.ticket_no
                                    }}</Link>
                                    <TicketStatusBadge :status="ticket.status" />
                                    <button
                                        v-if="can.update"
                                        type="button"
                                        class="ml-auto text-xs text-muted-foreground hover:underline"
                                        @click="unlink(ticket)"
                                    >
                                        {{ t('problems.unlink') }}
                                    </button>
                                </div>
                                <p>{{ ticket.title }}</p>
                                <p class="text-xs text-muted-foreground">
                                    {{ [ticket.customer, dateTime(ticket.created_at)].filter(Boolean).join(' · ') }}
                                </p>
                            </li>
                        </ul>
                        <p v-if="hiddenTickets" class="text-muted-foreground">{{ t('problems.tickets_hidden', { count: hiddenTickets }) }}</p>
                        <ProblemTicketSearch v-if="can.update" :options="ticketOptions" @pick="link" />
                    </section>

                    <section v-if="changes.length || can.createChange" class="space-y-3 rounded-md border p-4 text-sm">
                        <h3 class="font-semibold">{{ t('problems.changes') }}</h3>
                        <p v-if="!changes.length" class="text-muted-foreground">{{ t('problems.changes_none') }}</p>
                        <div v-for="change in changes" :key="change.ulid" class="space-y-0.5">
                            <div class="flex flex-wrap items-center gap-2">
                                <Link :href="route('change.changes.show', change.ulid)" class="font-mono text-primary hover:underline">{{
                                    change.change_no
                                }}</Link>
                                <ChangeStatusBadge :status="change.status" />
                                <span v-if="change.result" class="text-xs">{{ t(`changes.results.${change.result}`) }}</span>
                            </div>
                            <p>{{ change.title }}</p>
                        </div>
                        <Button v-if="can.createChange" size="sm" variant="outline" as-child>
                            <Link :href="route('change.changes.create', { problem: problem.ulid })">{{ t('problems.create_change') }}</Link>
                        </Button>
                    </section>
                </aside>
            </div>
        </div>
    </AppLayout>
</template>
