<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/AppLayout.vue';
import { t } from '@/lib/i18n';
import { scrollToFirstError } from '@/lib/scrollToFirstError';
import type { BreadcrumbItem } from '@/types';
import { Head, Link, useForm } from '@inertiajs/vue3';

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
    problem: { ulid: string; problem_no: string; title: string; root_cause: string | null } | null;
    types: string[];
    risks: string[];
    people: { id: number; name: string }[];
}>();

const title = props.change ? t('changes.edit') : t('changes.create');
const breadcrumbs: BreadcrumbItem[] = [
    { title: t('changes.title'), href: route('change.changes.index') },
    { title: props.change?.change_no ?? title, href: '#' },
];

const form = useForm({
    title: props.change?.title ?? props.problem?.title ?? '',
    type: props.change?.type ?? 'normal',
    risk: props.change?.risk ?? 'medium',
    reason: props.change?.reason ?? props.problem?.root_cause ?? '',
    impact: props.change?.impact ?? '',
    plan: props.change?.plan ?? '',
    rollback_plan: props.change?.rollback_plan ?? '',
    planned_start_at: props.change?.planned_start_at ?? '',
    planned_end_at: props.change?.planned_end_at ?? '',
    implementer_id: props.change?.implementer_id ?? null,
    problem: props.problem?.ulid ?? null,
});
const submit = () => {
    const options = { onError: scrollToFirstError };
    if (props.change) {
        form.put(route('change.changes.update', props.change.ulid), options);
    } else {
        form.post(route('change.changes.store'), options);
    }
};
const texts = [
    { name: 'reason', hint: '' },
    { name: 'impact', hint: t('changes.impact_hint') },
    { name: 'plan', hint: '' },
    { name: 'rollback_plan', hint: t('changes.rollback_hint') },
] as const;
const fieldClass = 'w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="title" />

        <div class="max-w-3xl p-4">
            <Heading :title="title" />

            <form class="space-y-6" novalidate @submit.prevent="submit">
                <div v-if="problem" class="rounded-md bg-muted px-4 py-3 text-sm">
                    {{ t('changes.problem') }}
                    <Link :href="route('problem.problems.show', problem.ulid)" class="font-mono text-primary hover:underline">{{
                        problem.problem_no
                    }}</Link>
                    {{ problem.title }}
                    <InputError :message="form.errors.problem" />
                </div>

                <div class="grid gap-2">
                    <Label for="title">{{ t('changes.subject') }} *</Label>
                    <Input id="title" v-model="form.title" maxlength="255" />
                    <InputError :message="form.errors.title" />
                </div>
                <div class="grid gap-6 sm:grid-cols-2">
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
                <div v-for="text in texts" :key="text.name" class="grid gap-2">
                    <Label :for="text.name">{{ t(`changes.${text.name}`) }} *</Label>
                    <textarea :id="text.name" v-model="form[text.name]" rows="4" :placeholder="text.hint" :class="fieldClass" />
                    <InputError :message="form.errors[text.name]" />
                </div>
                <div class="grid gap-6 sm:grid-cols-2">
                    <div v-for="name in ['planned_start_at', 'planned_end_at'] as const" :key="name" class="grid content-start gap-2">
                        <Label :for="name">{{ t('changes.planned') }}: {{ t(`changes.${name}`) }} *</Label>
                        <input :id="name" v-model="form[name]" type="datetime-local" max="9999-12-31T23:59" :class="fieldClass" />
                        <InputError :message="form.errors[name]" />
                    </div>
                </div>
                <div class="grid gap-2">
                    <Label for="implementer_id">{{ t('changes.implementer') }} *</Label>
                    <select id="implementer_id" v-model="form.implementer_id" :class="fieldClass">
                        <option :value="null" disabled>{{ t('changes.choose') }}</option>
                        <option v-for="person in people" :key="person.id" :value="person.id">{{ person.name }}</option>
                    </select>
                    <InputError :message="form.errors.implementer_id" />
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
