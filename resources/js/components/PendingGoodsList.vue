<script setup lang="ts">
import { t } from '@/lib/i18n';
import type { PendingGoods } from '@/types/purchase';

/** What a job still waits for (App\Modules\Service\Actions\TicketPendingGoods). */
defineProps<{ goods: PendingGoods[] }>();
</script>

<template>
    <ul class="list-disc space-y-0.5 pl-5 text-sm">
        <li v-for="(row, index) in goods" :key="index">
            {{ row.item }} — {{ t(`pending_goods.steps.${row.step}`) }}
            <span class="text-xs opacity-80">{{ [row.no, row.company].filter(Boolean).join(' · ') }}</span>
        </li>
    </ul>
</template>
