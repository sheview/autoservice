<script setup lang="ts">
import ProblemStatusBadge from '@/components/ProblemStatusBadge.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { Link, router } from '@inertiajs/vue3';
import { TriangleAlert } from 'lucide-vue-next';

interface Row {
    ulid: string;
    problem_no: string;
    title: string;
    status: string;
    root_cause: string | null;
    workaround: string | null;
    can_link: boolean;
}

export interface TicketProblems {
    linked: Row[];
    // Running problems of earlier tickets of the same device.
    related: Row[];
    repeats: number;
    days: number;
    // The device keeps breaking down and no problem is open for it.
    suggest: boolean;
    can_create: boolean;
}

const props = defineProps<{ problems: TicketProblems; ticket: string }>();

const link = (problem: string) => router.post(route('problem.problems.tickets.store', problem), { ticket: props.ticket }, { preserveScroll: true });
</script>

<template>
    <section class="space-y-3 rounded-md border p-4 text-sm">
        <h3 class="font-semibold">{{ t('problems.on_ticket.title') }}</h3>

        <p
            v-if="problems.suggest"
            class="flex gap-2 rounded-md bg-amber-50 px-3 py-2 text-amber-900 dark:bg-amber-950 dark:text-amber-200"
            role="status"
        >
            <TriangleAlert class="mt-0.5 size-4 shrink-0" />
            {{ t('problems.on_ticket.repeats', { count: problems.repeats, days: problems.days }) }}
        </p>
        <p v-else-if="!problems.linked.length && !problems.related.length" class="text-muted-foreground">{{ t('problems.on_ticket.none') }}</p>

        <template v-for="group in ['linked', 'related'] as const" :key="group">
            <p v-if="group === 'related' && problems.related.length" class="text-muted-foreground">{{ t('problems.on_ticket.related') }}</p>
            <div v-for="problem in problems[group]" :key="problem.ulid" class="space-y-1.5">
                <div class="flex flex-wrap items-center gap-2">
                    <Link :href="route('problem.problems.show', problem.ulid)" class="font-mono text-primary hover:underline">{{
                        problem.problem_no
                    }}</Link>
                    <ProblemStatusBadge :status="problem.status" />
                </div>
                <p>{{ problem.title }}</p>
                <div v-if="problem.workaround" class="rounded-md bg-muted px-3 py-2">
                    <p class="font-medium">{{ t('problems.workaround') }}</p>
                    <p class="whitespace-pre-line">{{ problem.workaround }}</p>
                </div>
                <p v-if="problem.root_cause" class="whitespace-pre-line text-muted-foreground">
                    {{ t('problems.root_cause') }}: {{ problem.root_cause }}
                </p>
                <Button v-if="group === 'related' && problem.can_link" size="sm" variant="outline" @click="link(problem.ulid)">
                    {{ t('problems.on_ticket.link_here') }}
                </Button>
            </div>
        </template>

        <Button v-if="problems.can_create && !problems.linked.length" size="sm" :variant="problems.suggest ? 'default' : 'outline'" as-child>
            <Link :href="route('problem.problems.create', { ticket })">{{ t('problems.on_ticket.open') }}</Link>
        </Button>
    </section>
</template>
