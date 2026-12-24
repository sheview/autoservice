<script setup lang="ts">
import ChangeStatusBadge from '@/components/ChangeStatusBadge.vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import StepProgress from '@/components/StepProgress.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import WorkflowTimeline, { type WorkflowEvent } from '@/components/WorkflowTimeline.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { dateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { scrollToFirstError } from '@/lib/scrollToFirstError';
import type { BreadcrumbItem, SharedData } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps<{
    change: {
        ulid: string;
        change_no: string;
        title: string;
        type: string;
        risk: string;
        status: string;
        reason: string;
        impact: string;
        plan: string;
        rollback_plan: string;
        created_by_name: string | null;
        approved_by_name: string | null;
        implementer: string | null;
        result: string | null;
        result_note: string | null;
        planned_start_at: string;
        planned_end_at: string;
        approved_at: string | null;
        started_at: string | null;
        finished_at: string | null;
        closed_at: string | null;
        created_at: string;
    };
    problem: { ulid: string; problem_no: string; title: string } | null;
    events: WorkflowEvent[];
    actions: string[];
    results: string[];
    waitsForOthers: boolean;
    can: { edit: boolean };
}>();

const page = usePage<SharedData>();
const breadcrumbs: BreadcrumbItem[] = [
    { title: t('changes.title'), href: route('change.changes.index') },
    { title: props.change.change_no, href: route('change.changes.show', props.change.ulid) },
];

const STEPS = ['draft', 'pending', 'approved', 'in_progress', 'review', 'closed'];
const steps = STEPS.map((key) => ({ key, label: t(`changes.statuses.${key}`) }));
const step = computed(() => Math.max(0, STEPS.indexOf(props.change.status)));

const chosen = ref<string | null>(null);
const move = useForm<{ action: string; note: string; result: string | null }>({ action: '', note: '', result: null });
const choose = (action: string) => {
    move.clearErrors();
    move.action = action;
    move.note = '';
    move.result = null;
    if (['submit', 'start'].includes(action)) {
        chosen.value = null;
        send();
    } else {
        chosen.value = action;
    }
};
const send = () =>
    move.post(route('change.changes.move', props.change.ulid), {
        preserveScroll: true,
        onSuccess: () => (chosen.value = null),
        onError: scrollToFirstError,
    });
const noteLabel = computed(
    () => ({ finish: 'changes.note_result', close: 'changes.note_close', approve: 'changes.note' })[chosen.value ?? ''] ?? 'changes.note_reason',
);
const fieldClass = 'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="change.change_no" />

        <div class="space-y-6 p-4">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div>
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-mono text-sm text-muted-foreground">{{ change.change_no }}</span>
                        <ChangeStatusBadge :status="change.status" />
                    </div>
                    <Heading :title="change.title" />
                </div>
                <div class="flex flex-wrap gap-2">
                    <Button
                        v-for="action in actions"
                        :key="action"
                        :variant="['cancel', 'reject'].includes(action) ? 'outline' : 'default'"
                        :class="['cancel', 'reject'].includes(action) ? 'text-red-600' : ''"
                        :disabled="move.processing"
                        @click="choose(action)"
                    >
                        {{ t(`changes.actions.${action}`) }}
                    </Button>
                    <Button v-if="can.edit" variant="outline" as-child>
                        <Link :href="route('change.changes.edit', change.ulid)">{{ t('common.edit') }}</Link>
                    </Button>
                </div>
            </div>

            <p v-if="page.props.flash.success" class="rounded-md bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-200">
                {{ page.props.flash.success }}
            </p>
            <InputError :message="move.errors.action" />
            <p v-if="waitsForOthers" class="rounded-md bg-amber-50 px-4 py-2 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-200">
                {{ t('changes.waits_for_others') }}
            </p>

            <StepProgress
                v-if="change.status !== 'cancelled'"
                :steps="steps"
                :current="step"
                :state="change.status === 'closed' ? 'done' : 'active'"
            />

            <form v-if="chosen" class="max-w-2xl space-y-4 rounded-md border p-4" novalidate @submit.prevent="send">
                <h3 class="font-semibold">{{ t(`changes.actions.${chosen}`) }}</h3>
                <div v-if="chosen === 'finish'" class="grid gap-2">
                    <p class="text-sm font-medium">{{ t('changes.result') }} *</p>
                    <div class="flex flex-wrap gap-4 text-sm">
                        <label v-for="result in results" :key="result" class="flex items-center gap-2">
                            <input v-model="move.result" type="radio" name="result" :value="result" class="size-4" />
                            {{ t(`changes.results.${result}`) }}
                        </label>
                    </div>
                    <InputError :message="move.errors.result" />
                </div>
                <div class="grid gap-2">
                    <Label for="note">{{ t(noteLabel) }}{{ chosen === 'approve' ? '' : ' *' }}</Label>
                    <textarea id="note" v-model="move.note" rows="3" :class="fieldClass" />
                    <InputError :message="move.errors.note" />
                </div>
                <div class="flex gap-2">
                    <Button :disabled="move.processing">{{ t(`changes.actions.${chosen}`) }}</Button>
                    <Button type="button" variant="ghost" @click="chosen = null">{{ t('common.back') }}</Button>
                </div>
            </form>

            <div class="grid gap-6 lg:grid-cols-3">
                <div class="space-y-6 lg:col-span-2">
                    <section v-if="change.result" class="space-y-2 rounded-md border p-4 text-sm">
                        <h3 class="font-semibold">{{ t('changes.result') }}: {{ t(`changes.results.${change.result}`) }}</h3>
                        <p class="whitespace-pre-line">{{ change.result_note }}</p>
                    </section>
                    <dl class="space-y-4 rounded-md border p-4 text-sm">
                        <div v-for="field in ['reason', 'impact', 'plan', 'rollback_plan'] as const" :key="field" class="space-y-1">
                            <dt class="font-semibold">{{ t(`changes.${field}`) }}</dt>
                            <dd class="whitespace-pre-line">{{ change[field] }}</dd>
                        </div>
                    </dl>
                    <section class="space-y-4 rounded-md border p-4">
                        <h3 class="text-sm font-semibold">{{ t('changes.timeline') }}</h3>
                        <WorkflowTimeline :events="events" lang="changes" />
                    </section>
                </div>

                <aside>
                    <dl class="space-y-3 rounded-md border p-4 text-sm">
                        <div v-if="problem">
                            <dt class="text-muted-foreground">{{ t('changes.problem') }}</dt>
                            <dd>
                                <Link :href="route('problem.problems.show', problem.ulid)" class="font-mono text-primary hover:underline">{{
                                    problem.problem_no
                                }}</Link>
                                {{ problem.title }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">{{ t('changes.type') }}</dt>
                            <dd>{{ t(`changes.types.${change.type}`) }}</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">{{ t('changes.risk') }}</dt>
                            <dd :class="change.risk === 'high' ? 'font-medium text-red-600' : ''">{{ t(`changes.risks.${change.risk}`) }}</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">{{ t('changes.planned') }}</dt>
                            <dd>{{ dateTime(change.planned_start_at) }} – {{ dateTime(change.planned_end_at) }}</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">{{ t('changes.implementer') }}</dt>
                            <dd>{{ change.implementer ?? t('common.none') }}</dd>
                        </div>
                        <div>
                            <dt class="text-muted-foreground">{{ t('changes.requested_by') }}</dt>
                            <dd>{{ change.created_by_name }} · {{ dateTime(change.created_at) }}</dd>
                        </div>
                        <div v-if="change.approved_at">
                            <dt class="text-muted-foreground">{{ t('changes.approved_by') }}</dt>
                            <dd>{{ change.approved_by_name }} · {{ dateTime(change.approved_at) }}</dd>
                        </div>
                        <div v-if="change.started_at">
                            <dt class="text-muted-foreground">{{ t('changes.started_at') }}</dt>
                            <dd>{{ dateTime(change.started_at) }}</dd>
                        </div>
                        <div v-if="change.finished_at">
                            <dt class="text-muted-foreground">{{ t('changes.finished_at') }}</dt>
                            <dd>{{ dateTime(change.finished_at) }}</dd>
                        </div>
                    </dl>
                </aside>
            </div>
        </div>
    </AppLayout>
</template>
