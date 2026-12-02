<script setup lang="ts">
import { dateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import { Link } from '@inertiajs/vue3';
import { FileSignature } from 'lucide-vue-next';

/**
 * The customer's approvals of parts to change, signed on site before the repair: what, why, who
 * signed and when, through which technician, and the signature (for those who may see the job).
 * On the ticket page, and on the issue requests for the job (showTicket) as what the parts are for.
 */
export interface PartsApproval {
    id: number;
    ticket_ulid: string;
    ticket_no: string;
    parts: string | null;
    reason: string | null;
    signer: string | null;
    signed_at: string | null;
    technician: string | null;
    url: string | null;
}

defineProps<{ approvals: PartsApproval[]; showTicket?: boolean }>();
</script>

<template>
    <section v-if="approvals.length" class="space-y-2 rounded-md border p-3">
        <h3 class="flex items-center gap-2 text-sm font-semibold"><FileSignature class="size-4" />{{ t('parts_approvals.title') }}</h3>
        <ul class="divide-y text-sm">
            <li v-for="approval in approvals" :key="approval.id" class="flex flex-wrap items-start gap-3 py-2">
                <div class="min-w-0 flex-1 space-y-0.5">
                    <p v-if="showTicket">
                        <Link :href="route('service.tickets.show', approval.ticket_ulid)" class="font-mono text-xs text-primary hover:underline">{{
                            approval.ticket_no
                        }}</Link>
                    </p>
                    <p class="whitespace-pre-line font-medium">{{ approval.parts }}</p>
                    <p v-if="approval.reason" class="text-xs text-muted-foreground">{{ t('parts_approvals.reason', { reason: approval.reason }) }}</p>
                    <p class="text-xs text-muted-foreground">
                        {{
                            t('parts_approvals.signed', { name: approval.signer ?? '-', at: approval.signed_at ? dateTime(approval.signed_at) : '-' })
                        }}
                        <template v-if="approval.technician"> · {{ t('parts_approvals.via', { name: approval.technician }) }}</template>
                    </p>
                </div>
                <a v-if="approval.url" :href="approval.url" target="_blank" rel="noopener" :title="t('parts_approvals.signature')">
                    <img :src="approval.url" :alt="t('parts_approvals.signature')" class="h-14 rounded border bg-white" />
                </a>
            </li>
        </ul>
    </section>
</template>
