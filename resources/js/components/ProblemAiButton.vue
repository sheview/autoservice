<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { postJson } from '@/lib/postJson';
import { LoaderCircle, Sparkles } from 'lucide-vue-next';
import { ref } from 'vue';

export interface AiAnalysis {
    title: string | null;
    description: string | null;
    root_cause: string | null;
    workaround: string | null;
    analysis_method: string | null;
    five_whys: string[];
}

/** Asks the AI for the likely cause behind the tickets; the page shows it for a person to check. */
const props = defineProps<{ tickets: string[] }>();
const emit = defineEmits<{ done: [analysis: AiAnalysis] }>();

const busy = ref(false);
const done = ref(false);
const error = ref('');
const ask = async () => {
    busy.value = true;
    done.value = false;
    error.value = '';
    try {
        emit('done', await postJson<AiAnalysis>(route('problem.problems.ai-analysis'), { tickets: props.tickets }));
        done.value = true;
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
};
</script>

<template>
    <div class="space-y-2 rounded-md bg-muted/50 p-3">
        <Button type="button" variant="outline" :disabled="busy || !tickets.length" @click="ask">
            <LoaderCircle v-if="busy" class="size-4 animate-spin" />
            <Sparkles v-else class="size-4" />
            {{ busy ? t('problems.ai.working') : t('problems.ai.ask') }}
        </Button>
        <InputError :message="error" />
        <p v-if="done" role="status" class="text-sm">{{ t('problems.ai.done') }}</p>
        <p class="text-xs text-muted-foreground">{{ t('problems.ai.privacy') }}</p>
    </div>
</template>
