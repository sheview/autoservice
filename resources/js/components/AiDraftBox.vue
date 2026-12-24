<script setup lang="ts" generic="T">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import { PhotoError, prepareImage } from '@/lib/image';
import { postJson } from '@/lib/postJson';
import { ImagePlus, LoaderCircle, Sparkles, X } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

/**
 * Tell the AI in one's own words, or with pictures (picked or pasted), and get the form filled in as a draft (apply). It saves nothing:
 * the person checks the form and saves it. The slot shows what is left to choose.
 */
const props = defineProps<{
    action: string;
    title: string;
    hint: string;
    placeholder: string;
    apply: (draft: T, images: File[]) => void;
    confirm?: () => boolean;
}>();

const text = ref('');
const busy = ref(false);
const done = ref(false);
const error = ref('');

// Pictures, made small here first. Same limit as AiDraftRequest.
const MAX_IMAGES = 4;
const images = ref<File[]>([]);
const previews = ref<string[]>([]);
const picker = ref<HTMLInputElement | null>(null);
watch(images, (list, _, onCleanup) => {
    const made = list.map((file) => URL.createObjectURL(file));
    previews.value = made;
    onCleanup(() => made.forEach((url) => URL.revokeObjectURL(url)));
});

const addImages = async (picked: File[]) => {
    if (busy.value) return;
    const problems = new Set<string>();
    for (const file of picked) {
        try {
            const ready = await prepareImage(file, 1600, ['image/jpeg', 'image/png']);
            if (images.value.length < MAX_IMAGES) images.value = [...images.value, ready];
            else problems.add(t('ai.too_many_images', { max: MAX_IMAGES }));
        } catch (e) {
            problems.add(e instanceof PhotoError ? e.message : t('photos.failed'));
        }
    }
    error.value = [...problems].join(' ');
};
const pick = (event: Event) => {
    const input = event.target as HTMLInputElement;
    const picked = [...(input.files ?? [])];
    input.value = ''; // the same file can be picked again after removing it
    addImages(picked);
};
const removeImage = (index: number) => (images.value = images.value.filter((_, i) => i !== index));

// Ctrl+V anywhere on the page. Copied cells or text of Office bring a picture of themselves too: those paste as text.
const paste = (event: ClipboardEvent) => {
    const pasted = [...(event.clipboardData?.files ?? [])].filter((file) => file.type.startsWith('image/'));
    if (!pasted.length || event.clipboardData?.getData('text/plain')) return;
    event.preventDefault();
    addImages(pasted);
};
onMounted(() => window.addEventListener('paste', paste));
onBeforeUnmount(() => window.removeEventListener('paste', paste));

const ready = computed(() => (text.value.trim() === '' ? images.value.length > 0 : text.value.trim().length >= 5));

const ask = async () => {
    if (busy.value || !ready.value || (props.confirm && !props.confirm())) return;
    busy.value = true;
    done.value = false;
    error.value = '';
    try {
        const sent = images.value;
        const body = new FormData();
        body.append('text', text.value.trim());
        sent.forEach((image) => body.append('images[]', image));
        props.apply(await postJson<T>(props.action, body), sent);
        done.value = true;
    } catch (e) {
        error.value = (e as Error).message;
    } finally {
        busy.value = false;
    }
};
</script>

<template>
    <section class="grid gap-3 rounded-md border bg-muted/30 p-4">
        <div>
            <Label for="ai_text" class="flex items-center gap-2"><Sparkles class="size-4" />{{ title }}</Label>
            <p class="mt-1 text-xs text-muted-foreground">{{ hint }}</p>
        </div>
        <textarea
            id="ai_text"
            v-model="text"
            rows="3"
            maxlength="3000"
            :placeholder="placeholder"
            class="shadow-xs w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
        />
        <ul v-if="images.length" class="flex flex-wrap gap-3">
            <li v-for="(url, index) in previews" :key="url" class="relative">
                <img :src="url" :alt="t('ai.image', { number: index + 1 })" class="size-24 rounded-md border object-cover" />
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    class="absolute -right-2 -top-2 size-7 rounded-full"
                    :disabled="busy"
                    :aria-label="t('ai.remove_image', { number: index + 1 })"
                    @click="removeImage(index)"
                >
                    <X class="size-4" />
                </Button>
            </li>
        </ul>
        <InputError :message="error" />
        <div class="flex flex-wrap items-center gap-3">
            <Button type="button" :disabled="busy || !ready" @click="ask">
                <LoaderCircle v-if="busy" class="size-4 animate-spin" />
                {{ busy ? t('ai.working') : t('ai.draft') }}
            </Button>
            <Button type="button" variant="outline" :disabled="busy || images.length >= MAX_IMAGES" @click="picker?.click()">
                <ImagePlus class="size-4" />
                {{ t('photos.add') }}
            </Button>
            <input ref="picker" type="file" accept="image/*" multiple class="hidden" :aria-label="t('photos.add')" @change="pick" />
            <span v-if="!done" class="text-xs text-muted-foreground">{{ t('ai.paste_hint', { max: MAX_IMAGES }) }}</span>
            <p v-if="done" role="status" class="text-sm">{{ t('ai.check') }}</p>
        </div>
        <slot v-if="done" />
        <p class="text-xs text-muted-foreground">{{ t('ai.privacy') }}</p>
    </section>
</template>
