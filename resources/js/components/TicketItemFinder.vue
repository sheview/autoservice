<script setup lang="ts">
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import type { CheckoutItemOption } from '@/types/checkout';
import { Link } from '@inertiajs/vue3';
import { PackagePlus, ShoppingCart } from 'lucide-vue-next';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

/**
 * What the job needs, typed once on its ticket: in stock, it is asked for from there; not in
 * stock, it is asked to be bought. Either form opens with the ticket and the item filled in.
 */
const props = defineProps<{ checkoutUrl: string; purchaseUrl: string | null }>();

const search = ref('');
const results = ref<CheckoutItemOption[] | null>(null);
let timer: ReturnType<typeof setTimeout> | undefined;

watch(search, () => {
    clearTimeout(timer);
    results.value = null;
    const q = search.value.trim();
    if (q.length < 2) return;
    timer = setTimeout(async () => {
        let found: CheckoutItemOption[] | null;
        try {
            const response = await fetch(route('asset.requests.items', { q }), {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            if (!response.ok) throw new Error(String(response.status));
            const data = (await response.json()) as { assets: CheckoutItemOption[]; parts: CheckoutItemOption[] };
            found = [...data.parts, ...data.assets];
        } catch {
            // Unknown is not "none in stock": nothing is said.
            found = null;
        }
        if (search.value.trim() === q) results.value = found;
    }, 300);
});
onBeforeUnmount(() => clearTimeout(timer));

const inStock = computed(() => (results.value ?? []).filter((item) => item.available > 0));
const withQuery = (url: string, key: string, value: string) => `${url}${url.includes('?') ? '&' : '?'}${key}=${encodeURIComponent(value)}`;
const takeUrl = (item: CheckoutItemOption) =>
    item.item_type === 'part'
        ? withQuery(props.checkoutUrl, 'part', String(item.part_id))
        : withQuery(props.checkoutUrl, 'asset', item.asset_ulid ?? '');
const buyUrl = computed(() => (props.purchaseUrl ? withQuery(props.purchaseUrl, 'item', search.value.trim()) : null));
</script>

<template>
    <section class="space-y-3 rounded-md border p-4">
        <div>
            <Label for="ticket_item_search" class="text-sm font-semibold">{{ t('ticket_parts.find_title') }}</Label>
            <p class="text-xs text-muted-foreground">{{ t('ticket_parts.find_hint') }}</p>
        </div>
        <Input id="ticket_item_search" v-model="search" autocomplete="off" maxlength="100" :placeholder="t('ticket_parts.find_placeholder')" />
        <ul v-if="inStock.length" class="divide-y rounded-md border text-sm">
            <li
                v-for="item in inStock"
                :key="`${item.item_type}-${item.part_id ?? item.asset_id}`"
                class="flex flex-wrap items-center gap-3 px-3 py-2"
            >
                <img v-if="item.photo" :src="item.photo" alt="" class="size-10 rounded border object-cover" />
                <div class="min-w-0 flex-1">
                    {{ item.name }}
                    <div class="text-xs text-muted-foreground">
                        <span class="font-mono">{{ item.code }}</span>
                        <template v-if="item.detail"> · {{ item.detail }}</template>
                    </div>
                </div>
                <span class="whitespace-nowrap text-xs text-green-700 dark:text-green-400">
                    {{ t('ticket_parts.find_available', { qty: item.available, unit: item.unit ?? '' }) }}
                </span>
                <Button size="sm" as-child>
                    <Link :href="takeUrl(item)"><PackagePlus class="size-4" />{{ t('ticket_parts.collect') }}</Link>
                </Button>
            </li>
        </ul>
        <p v-else-if="results" class="text-sm text-amber-700 dark:text-amber-300">{{ t('ticket_parts.find_none', { item: search.trim() }) }}</p>
        <Button v-if="results && buyUrl" size="sm" :variant="inStock.length ? 'outline' : 'default'" as-child>
            <Link :href="buyUrl"><ShoppingCart class="size-4" />{{ t('ticket_parts.buy', { item: search.trim() }) }}</Link>
        </Button>
    </section>
</template>
