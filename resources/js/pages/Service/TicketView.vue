<script setup lang="ts">
import TicketPriorityBadge from '@/components/TicketPriorityBadge.vue';
import TicketStatusBadge from '@/components/TicketStatusBadge.vue';
import { dateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { Head } from '@inertiajs/vue3';
import { ClipboardList } from 'lucide-vue-next';

/**
 * A ticket opened from the link in an alert (LINE, Telegram, e-mail) on a phone, without signing in:
 * the job as an outside technician sees it, read only. Null when the link is wrong or has expired.
 */
defineProps<{
    page: {
        company: string | null;
        ticket: {
            ticket_no: string;
            title: string;
            description: string | null;
            status: string;
            priority: string;
            customer: string | null;
            branch: string | null;
            contact_name: string | null;
            contact_phone: string | null;
            device: { name: string | null; brand: string | null; model: string | null; serial: string | null; location: string | null };
            assignee: string | null;
            cause: string | null;
            created_at: string;
            appointment_at: string | null;
            resolve_due_at: string | null;
            closed_at: string | null;
        };
        notes: { id: number; body: string; user_name: string | null; at: string }[];
        photos: string[];
    } | null;
}>();
</script>

<template>
    <Head :title="page ? page.ticket.ticket_no : t('ticket_view.title')" />

    <div class="min-h-svh bg-gradient-to-b from-violet-50 to-white px-4 py-6 pb-16 dark:from-slate-950 dark:to-slate-900">
        <div class="mx-auto w-full max-w-3xl space-y-5">
            <div class="flex items-center gap-3">
                <div class="flex size-12 items-center justify-center rounded-full bg-gradient-to-br from-violet-600 to-indigo-500 text-white shadow">
                    <ClipboardList class="size-6" />
                </div>
                <div>
                    <h1 class="text-xl font-semibold">{{ t('ticket_view.title') }}</h1>
                    <p v-if="page?.company" class="text-sm text-violet-700 dark:text-violet-300">{{ page.company }}</p>
                </div>
            </div>

            <div v-if="!page" class="rounded-2xl border bg-background p-6 text-center text-muted-foreground">{{ t('ticket_view.not_found') }}</div>

            <template v-else>
                <section class="space-y-2 rounded-2xl border bg-background p-5 text-sm">
                    <div class="flex flex-wrap items-center gap-2">
                        <span class="font-mono font-semibold">{{ page.ticket.ticket_no }}</span>
                        <TicketStatusBadge :status="page.ticket.status" />
                        <TicketPriorityBadge :priority="page.ticket.priority" />
                    </div>
                    <p class="text-base font-semibold">{{ page.ticket.title }}</p>
                    <p v-if="page.ticket.description" class="whitespace-pre-line">{{ page.ticket.description }}</p>
                    <dl class="grid gap-3 pt-2 sm:grid-cols-2">
                        <div v-if="page.ticket.customer">
                            <dt class="text-xs text-muted-foreground">{{ t('field_link.customer') }}</dt>
                            <dd>
                                {{ page.ticket.customer }}<template v-if="page.ticket.branch"> · {{ page.ticket.branch }}</template>
                            </dd>
                        </div>
                        <div v-if="page.ticket.contact_name">
                            <dt class="text-xs text-muted-foreground">{{ t('field_link.contact') }}</dt>
                            <dd>
                                {{ page.ticket.contact_name }}
                                <a v-if="page.ticket.contact_phone" :href="`tel:${page.ticket.contact_phone}`" class="ml-1 text-primary">{{
                                    page.ticket.contact_phone
                                }}</a>
                            </dd>
                        </div>
                        <div v-if="page.ticket.device.name" class="sm:col-span-2">
                            <dt class="text-xs text-muted-foreground">{{ t('field_link.device') }}</dt>
                            <dd>
                                {{ [page.ticket.device.name, page.ticket.device.brand, page.ticket.device.model].filter(Boolean).join(' · ') }}
                                <span v-if="page.ticket.device.serial" class="font-mono text-xs"> SN {{ page.ticket.device.serial }}</span>
                                <span v-if="page.ticket.device.location" class="block text-xs text-muted-foreground">{{
                                    page.ticket.device.location
                                }}</span>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">{{ t('ticket_view.assignee') }}</dt>
                            <dd>{{ page.ticket.assignee ?? t('ticket_view.unassigned') }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-muted-foreground">{{ t('ticket_view.opened') }}</dt>
                            <dd>{{ dateTime(page.ticket.created_at) }}</dd>
                        </div>
                        <div v-if="page.ticket.appointment_at">
                            <dt class="text-xs text-muted-foreground">{{ t('ticket_view.appointment') }}</dt>
                            <dd>{{ dateTime(page.ticket.appointment_at) }}</dd>
                        </div>
                        <div v-if="page.ticket.resolve_due_at && !page.ticket.closed_at">
                            <dt class="text-xs text-muted-foreground">{{ t('ticket_view.resolve_due') }}</dt>
                            <dd>{{ dateTime(page.ticket.resolve_due_at) }}</dd>
                        </div>
                        <div v-if="page.ticket.closed_at">
                            <dt class="text-xs text-muted-foreground">{{ t('ticket_view.closed') }}</dt>
                            <dd>{{ dateTime(page.ticket.closed_at) }}</dd>
                        </div>
                        <div v-if="page.ticket.cause" class="sm:col-span-2">
                            <dt class="text-xs text-muted-foreground">{{ t('field_link.work_done') }}</dt>
                            <dd class="whitespace-pre-line">{{ page.ticket.cause }}</dd>
                        </div>
                    </dl>
                </section>

                <section v-if="page.photos.length" class="space-y-3 rounded-2xl border bg-background p-5 text-sm">
                    <h2 class="font-semibold">{{ t('ticket_view.photos') }}</h2>
                    <div class="grid grid-cols-2 gap-2 sm:grid-cols-3">
                        <a v-for="(photo, i) in page.photos" :key="photo" :href="photo" target="_blank" rel="noopener" class="block">
                            <img
                                :src="photo"
                                :alt="`${t('ticket_view.photos')} ${i + 1}`"
                                loading="lazy"
                                class="aspect-square w-full rounded-lg border object-cover"
                            />
                        </a>
                    </div>
                </section>

                <section v-if="page.notes.length" class="space-y-3 rounded-2xl border bg-background p-5 text-sm">
                    <h2 class="font-semibold">{{ t('ticket_view.notes') }}</h2>
                    <ul class="space-y-3">
                        <li v-for="note in page.notes" :key="note.id" class="border-l-2 border-violet-200 pl-3 dark:border-violet-800">
                            <p class="text-xs text-muted-foreground">{{ note.user_name }} · {{ dateTime(note.at) }}</p>
                            <p class="whitespace-pre-line">{{ note.body }}</p>
                        </li>
                    </ul>
                </section>

                <p class="text-center text-xs text-muted-foreground">{{ t('ticket_view.read_only') }}</p>
            </template>
        </div>
    </div>
</template>
