<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { t } from '@/lib/i18n';
import { router } from '@inertiajs/vue3';
import { ref, watch } from 'vue';

export interface TicketRow {
    ulid: string;
    ticket_no: string;
    title: string;
    status: string;
    customer: string | null;
    created_at: string;
}

/** Finds tickets to tie to a problem; the page answers with "ticketOptions". */
defineProps<{ options: TicketRow[] }>();
const emit = defineEmits<{ pick: [ticket: TicketRow] }>();

const search = ref('');
const searched = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;
watch(search, (value) => {
    clearTimeout(timer);
    searched.value = false;
    if (!value.trim()) return;
    timer = setTimeout(
        () =>
            router.reload({
                only: ['ticketOptions'],
                data: { ticket_search: value.trim() },
                preserveUrl: true,
                onSuccess: () => (searched.value = true),
            }),
        300,
    );
});

const pick = (ticket: TicketRow) => {
    emit('pick', ticket);
    search.value = '';
};
</script>

<template>
    <div class="space-y-2">
        <Input
            v-model="search"
            type="search"
            :placeholder="t('problems.ticket_search')"
            :aria-label="t('problems.ticket_search')"
            @keydown.enter.prevent
        />
        <template v-if="searched && search.trim()">
            <p v-if="!options.length" class="text-sm text-muted-foreground">{{ t('problems.ticket_no_match') }}</p>
            <ul v-else class="divide-y rounded-md border text-sm">
                <li v-for="ticket in options" :key="ticket.ulid" class="flex items-center justify-between gap-3 px-3 py-2">
                    <div class="min-w-0">
                        <p class="truncate">
                            <span class="font-mono">{{ ticket.ticket_no }}</span> {{ ticket.title }}
                        </p>
                        <p v-if="ticket.customer" class="text-xs text-muted-foreground">{{ ticket.customer }}</p>
                    </div>
                    <Button type="button" size="sm" variant="outline" @click="pick(ticket)">{{ t('problems.link') }}</Button>
                </li>
            </ul>
        </template>
    </div>
</template>
