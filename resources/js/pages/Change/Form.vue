<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useFormFill } from '@/composables/useFormFill';
import AppLayout from '@/layouts/AppLayout.vue';
import { t } from '@/lib/i18n';
import { scrollToFirstError } from '@/lib/scrollToFirstError';
import type { BreadcrumbItem, SharedData } from '@/types';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import { ref, watch } from 'vue';

const props = defineProps<{
    change: {
        ulid: string;
        change_no: string;
        title: string;
        type: string;
        risk: string;
        reason: string;
        impact: string;
        plan: string;
        rollback_plan: string;
        planned_start_at: string;
        planned_end_at: string;
        implementer_id: number | null;
    } | null;
    // Made to fix this problem for good.
    problem: { ulid: string } | null;
    types: string[];
    risks: string[];
    people: { id: number; name: string }[];
    // Ready-made changes to start from.
    templates: {
        key: string;
        label: string;
        title: string;
        type: string;
        risk: string;
        hours: number;
        reason: string;
        impact: string;
        plan: string;
        rollback_plan: string;
    }[];
    // Problems waiting for a permanent fix, with the template that suits each.
    problems: { ulid: string; problem_no: string; title: string; priority: string; owner_id: number | null; reason: string; template: string }[];
    startAt: string;
}>();

const heading = props.change ? t('changes.edit') : t('changes.create');
const breadcrumbs: BreadcrumbItem[] = [
    { title: t('changes.title'), href: route('change.changes.index') },
    { title: props.change?.change_no ?? heading, href: '#' },
];

const later = (from: string, hours: number) => {
    const date = new Date(from);
    if (Number.isNaN(date.getTime())) return '';
    date.setHours(date.getHours() + hours);
    const two = (value: number) => String(value).padStart(2, '0');
    return `${date.getFullYear()}-${two(date.getMonth() + 1)}-${two(date.getDate())}T${two(date.getHours())}:${two(date.getMinutes())}`;
};

const me = usePage<SharedData>().props.auth.user?.id;
const form = useForm({
    title: props.change?.title ?? '',
    type: props.change?.type ?? 'normal',
    risk: props.change?.risk ?? 'medium',
    reason: props.change?.reason ?? '',
    impact: props.change?.impact ?? '',
    plan: props.change?.plan ?? '',
    rollback_plan: props.change?.rollback_plan ?? '',
    planned_start_at: props.change?.planned_start_at ?? props.startAt,
    planned_end_at: props.change?.planned_end_at ?? later(props.startAt, 2),
    implementer_id: props.change?.implementer_id ?? props.people.find((person) => person.id === me)?.id ?? null,
    problem: null as string | null,
});
const fill = useFormFill(form);

const templateKey = ref('');
const hours = ref(2);
const applyChoices = () => {
    const template = props.templates.find((row) => row.key === templateKey.value);
    const problem = props.problems.find((row) => row.ulid === form.problem);
    if (template) {
        hours.value = template.hours;
        const { type, risk, impact, plan, rollback_plan, title, reason } = template;
        fill({ type, risk, impact, plan, rollback_plan, title, reason, planned_end_at: later(form.planned_start_at, template.hours) });
    }
    if (problem) {
        fill({
            title: template ? `${template.label}: ${problem.title}`.slice(0, 255) : problem.title,
            reason: problem.reason,
            ...(problem.priority === 'critical' ? { type: 'emergency' } : {}),
            ...(props.people.some((person) => person.id === problem.owner_id) ? { implementer_id: problem.owner_id } : {}),
        });
    }
};
const pickProblem = () => {
    const problem = props.problems.find((row) => row.ulid === form.problem);
    if (problem) templateKey.value = problem.template;
    applyChoices();
};
if (props.problem) {
    form.problem = props.problem.ulid;
    pickProblem();
}
// The end follows the start, until it is set by hand.
watch(
    () => form.planned_start_at,
    (start) => fill({ planned_end_at: later(start, hours.value) }),
);

const submit = () => {
    const options = { onError: scrollToFirstError };
    if (props.change) {
        form.put(route('change.changes.update', props.change.ulid), options);
    } else {
        form.post(route('change.changes.store'), options);
    }
};
const texts = [
    { name: 'reason', hint: '', rows: 4 },
    { name: 'impact', hint: t('changes.impact_hint'), rows: 4 },
    { name: 'plan', hint: '', rows: 8 },
    { name: 'rollback_plan', hint: t('changes.rollback_hint'), rows: 8 },
] as const;
const fieldClass = 'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="heading" />

        <div class="p-4">
            <Heading :title="heading" :description="change ? undefined : t('changes.form_hint')" />

            <form class="space-y-5" novalidate @submit.prevent="submit">
                <div v-if="!change" class="grid gap-5 rounded-md bg-muted/50 p-4 lg:grid-cols-2">
                    <div class="grid content-start gap-2">
                        <Label for="problem">{{ t('changes.for_problem') }}</Label>
                        <select id="problem" v-model="form.problem" :class="fieldClass" @change="pickProblem">
                            <option :value="null">{{ t(problems.length ? 'changes.no_problem' : 'changes.no_problems') }}</option>
                            <option v-for="row in problems" :key="row.ulid" :value="row.ulid">{{ row.problem_no }} {{ row.title }}</option>
                        </select>
                        <InputError :message="form.errors.problem" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="template">{{ t('changes.template') }}</Label>
                        <select id="template" v-model="templateKey" :class="fieldClass" @change="applyChoices">
                            <option value="">{{ t('changes.template_pick') }}</option>
                            <option v-for="template in templates" :key="template.key" :value="template.key">{{ template.label }}</option>
                        </select>
                    </div>
                </div>

                <div class="grid gap-5 lg:grid-cols-4">
                    <div class="grid content-start gap-2 lg:col-span-2">
                        <Label for="title">{{ t('changes.subject') }} *</Label>
                        <Input id="title" v-model="form.title" maxlength="255" />
                        <InputError :message="form.errors.title" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="type">{{ t('changes.type') }} *</Label>
                        <select id="type" v-model="form.type" :class="fieldClass">
                            <option v-for="type in types" :key="type" :value="type">{{ t(`changes.types.${type}`) }}</option>
                        </select>
                        <p class="text-xs text-muted-foreground">{{ t(`changes.type_hints.${form.type}`) }}</p>
                        <InputError :message="form.errors.type" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="risk">{{ t('changes.risk') }} *</Label>
                        <select id="risk" v-model="form.risk" :class="fieldClass">
                            <option v-for="risk in risks" :key="risk" :value="risk">{{ t(`changes.risks.${risk}`) }}</option>
                        </select>
                        <InputError :message="form.errors.risk" />
                    </div>
                </div>

                <div class="grid gap-5 sm:grid-cols-2 lg:grid-cols-4">
                    <div v-for="name in ['planned_start_at', 'planned_end_at'] as const" :key="name" class="grid content-start gap-2">
                        <Label :for="name">{{ t('changes.planned') }}: {{ t(`changes.${name}`) }} *</Label>
                        <input :id="name" v-model="form[name]" type="datetime-local" max="9999-12-31T23:59" :class="fieldClass" />
                        <InputError :message="form.errors[name]" />
                    </div>
                    <div class="grid content-start gap-2 sm:col-span-2">
                        <Label for="implementer_id">{{ t('changes.implementer') }} *</Label>
                        <select id="implementer_id" v-model="form.implementer_id" :class="fieldClass">
                            <option :value="null" disabled>{{ t('changes.choose') }}</option>
                            <option v-for="person in people" :key="person.id" :value="person.id">{{ person.name }}</option>
                        </select>
                        <InputError :message="form.errors.implementer_id" />
                    </div>
                </div>

                <div class="grid gap-5 lg:grid-cols-2">
                    <div v-for="text in texts" :key="text.name" class="grid content-start gap-2">
                        <Label :for="text.name">{{ t(`changes.${text.name}`) }} *</Label>
                        <textarea :id="text.name" v-model="form[text.name]" :rows="text.rows" :placeholder="text.hint" :class="fieldClass" />
                        <InputError :message="form.errors[text.name]" />
                    </div>
                </div>

                <div class="flex gap-2">
                    <Button :disabled="form.processing">{{ t('common.save') }}</Button>
                    <Button variant="ghost" as-child>
                        <Link :href="change ? route('change.changes.show', change.ulid) : route('change.changes.index')">{{
                            t('common.cancel')
                        }}</Link>
                    </Button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
