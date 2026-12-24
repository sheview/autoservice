<script setup lang="ts">
import { dateTime } from '@/lib/format';
import { t } from '@/lib/i18n';

export interface WorkflowEvent {
    id: number;
    type: string;
    from_status: string | null;
    to_status: string | null;
    body: string | null;
    user_name: string | null;
    at: string;
}

/** The timeline of a problem or a change; "lang" = whose words to use. */
defineProps<{ events: WorkflowEvent[]; lang: 'problems' | 'changes' }>();
</script>

<template>
    <ol class="space-y-4">
        <li v-for="event in events" :key="event.id" class="border-l-2 pl-4 text-sm">
            <p>
                <span class="font-medium">{{ t(`${lang}.events.${event.type}`) }}</span>
                <span v-if="event.from_status && event.to_status && event.from_status !== event.to_status">
                    {{ t(`${lang}.statuses.${event.from_status}`) }} → {{ t(`${lang}.statuses.${event.to_status}`) }}
                </span>
            </p>
            <p v-if="event.body" class="whitespace-pre-line">{{ event.body }}</p>
            <p class="text-xs text-muted-foreground">{{ event.user_name ?? t('common.system') }} · {{ dateTime(event.at) }}</p>
        </li>
    </ol>
</template>
