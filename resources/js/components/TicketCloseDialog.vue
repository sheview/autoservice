<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import PendingGoodsList from '@/components/PendingGoodsList.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogDescription, DialogFooter, DialogHeader, DialogScrollContent, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import { PhotoError, prepareImage } from '@/lib/image';
import { scrollToFirstError } from '@/lib/scrollToFirstError';
import type { PendingGoods } from '@/types/purchase';
import { Link, useForm } from '@inertiajs/vue3';
import { Paperclip, X } from 'lucide-vue-next';
import { ref, watch } from 'vue';

/** What TicketClosingBox sends. */
export interface ClosingBox {
    ulid: string;
    ticket_no: string;
    cause: string;
    approver: string;
    asks_warranty: boolean;
    warranty_statuses: string[];
    solutions: string[];
    pending_goods: PendingGoods[];
}

/** Closing a job at a desk: what was done, who accepted it, done. Give it the ticket's ulid as key. */
const props = defineProps<{ box: ClosingBox }>();
const open = defineModel<boolean>('open', { required: true });

const form = useForm({
    cause: props.box.cause,
    approver_name: props.box.approver,
    warranty_status: null as string | null,
    signed_sheet: null as File | null,
});

// Opened again after the report on the ticket page changed: take it over, unless it was edited here.
let seed = { cause: props.box.cause, approver_name: props.box.approver };
watch(open, (now) => {
    if (!now) return;
    const latest = { cause: props.box.cause, approver_name: props.box.approver };
    if (form.cause === seed.cause) form.cause = latest.cause;
    if (form.approver_name === seed.approver_name) form.approver_name = latest.approver_name;
    seed = latest;
});

const lines = () =>
    form.cause
        .split('\n')
        .map((line) => line.trim())
        .filter(Boolean);
const toggle = (label: string) => {
    const now = lines();
    form.cause = (now.includes(label) ? now.filter((line) => line !== label) : [...now, label]).join('\n');
};

const picker = ref<HTMLInputElement | null>(null);
const addSheet = async (event: Event) => {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) return;
    form.clearErrors('signed_sheet');
    try {
        form.signed_sheet = await prepareImage(file, 2200, ['image/jpeg', 'image/png']);
    } catch (e) {
        form.setError('signed_sheet', e instanceof PhotoError ? e.message : t('photos.failed'));
    }
};

const submit = () =>
    form.post(route('service.tickets.finish', props.box.ulid), {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => (open.value = false),
        onError: () => scrollToFirstError(),
    });
</script>

<template>
    <Dialog v-model:open="open">
        <DialogScrollContent class="sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ t('close.title') }}</DialogTitle>
                <DialogDescription class="font-mono">{{ box.ticket_no }}</DialogDescription>
            </DialogHeader>
            <form class="grid min-w-0 gap-5" @submit.prevent="submit">
                <InputError :message="(form.errors as Record<string, string>).ticket || (form.errors as Record<string, string>).action" />

                <fieldset v-if="box.asks_warranty" class="grid gap-2">
                    <legend class="mb-2 text-sm font-medium">{{ t('close.warranty') }} <span class="text-red-600">*</span></legend>
                    <div class="flex flex-wrap gap-5">
                        <label v-for="status in box.warranty_statuses" :key="status" class="flex items-center gap-2 text-sm">
                            <input v-model="form.warranty_status" type="radio" name="close_warranty" :value="status" required class="size-4" />
                            {{ t(`tickets.warranty_statuses.${status}`) }}
                        </label>
                    </div>
                    <InputError :message="form.errors.warranty_status" />
                </fieldset>

                <div class="grid gap-2">
                    <Label for="close_cause" required>{{ t('close.what_done') }}</Label>
                    <textarea
                        id="close_cause"
                        v-model="form.cause"
                        rows="3"
                        required
                        maxlength="5000"
                        :placeholder="t('close.what_done_placeholder')"
                        class="shadow-xs w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                    />
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            v-for="label in box.solutions"
                            :key="label"
                            type="button"
                            class="min-h-9 rounded-full border px-3 text-xs sm:min-h-7"
                            :class="
                                lines().includes(label)
                                    ? 'border-primary bg-primary text-primary-foreground'
                                    : 'border-dashed text-muted-foreground hover:border-primary hover:text-primary'
                            "
                            :aria-pressed="lines().includes(label)"
                            @click="toggle(label)"
                        >
                            {{ label }}
                        </button>
                    </div>
                    <InputError :message="form.errors.cause" />
                </div>

                <div class="grid gap-2">
                    <Label for="close_approver" required>{{ t('close.approver') }}</Label>
                    <Input id="close_approver" v-model="form.approver_name" required maxlength="255" />
                    <InputError :message="form.errors.approver_name" />
                </div>

                <div class="grid gap-1">
                    <div v-if="form.signed_sheet" class="flex items-center gap-2 text-sm">
                        <Paperclip class="size-4 shrink-0 text-muted-foreground" />
                        <span class="min-w-0 truncate">{{ form.signed_sheet.name }}</span>
                        <Button
                            type="button"
                            variant="ghost"
                            size="icon"
                            class="size-7"
                            :aria-label="t('close.remove')"
                            @click="form.signed_sheet = null"
                        >
                            <X class="size-4" />
                        </Button>
                    </div>
                    <button v-else type="button" class="flex items-center gap-2 text-sm text-primary hover:underline" @click="picker?.click()">
                        <Paperclip class="size-4" />{{ t('close.attach_sheet') }}
                    </button>
                    <input ref="picker" type="file" accept="image/*" class="hidden" :aria-label="t('close.attach_sheet')" @change="addSheet" />
                    <InputError :message="form.errors.signed_sheet" />
                </div>

                <!-- Not all here yet: closing anyway has to be meant -->
                <div
                    v-if="box.pending_goods.length"
                    class="space-y-2 rounded-md bg-amber-50 p-3 text-sm text-amber-900 dark:bg-amber-950 dark:text-amber-100"
                >
                    <PendingGoodsList :goods="box.pending_goods" />
                    <label class="flex items-center gap-2 font-medium">
                        <input type="checkbox" required class="size-4 rounded border-input" />{{ t('pending_goods.close_anyway') }}
                    </label>
                </div>

                <DialogFooter class="items-center gap-3 sm:justify-between">
                    <Link :href="route('service.tickets.close', box.ulid)" class="text-sm text-muted-foreground hover:underline">
                        {{ t('close.open') }}
                    </Link>
                    <Button :disabled="form.processing">{{ t('close.submit') }}</Button>
                </DialogFooter>
            </form>
        </DialogScrollContent>
    </Dialog>
</template>
