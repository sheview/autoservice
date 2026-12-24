<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import { useForm } from '@inertiajs/vue3';
import { Plus } from 'lucide-vue-next';
import { computed, nextTick, ref } from 'vue';

/**
 * The customer of a form: searched by name or code, and added on the spot when there is none by that
 * name (canCreate). The server refuses one that is already there. The page must have a "customers" prop.
 */
interface Customer {
    id: number;
    code: string;
    name: string;
}

const props = defineProps<{ id: string; customers: Customer[]; canCreate: boolean; required?: boolean }>();
const model = defineModel<number | null>({ required: true });
const emit = defineEmits<{ created: [contact: { name: string; phone: string }] }>();

const search = ref('');
const open = ref(false);
const selected = computed(() => props.customers.find((c) => c.id === model.value) ?? null);
const plain = (text: string) => text.toLowerCase().replace(/\s+/g, '');
const matches = computed(() => props.customers.filter((c) => plain(`${c.name} ${c.code}`).includes(plain(search.value))));

const start = async () => {
    search.value = '';
    open.value = true;
    await nextTick();
    document.getElementById(props.id)?.focus();
};
const pick = (customer: Customer) => {
    model.value = customer.id;
    open.value = false;
    search.value = '';
};
const pickOnly = () => {
    if (matches.value.length === 1) pick(matches.value[0]);
};
const leave = (event: FocusEvent) => {
    if (!(event.currentTarget as HTMLElement).contains(event.relatedTarget as Node | null)) open.value = false;
};

const adding = ref(false);
const form = useForm({ name: '', contact_name: '', phone: '' });
const add = () => {
    form.reset();
    form.clearErrors();
    form.name = search.value.trim();
    open.value = false;
    adding.value = true;
};
const save = () => {
    const name = form.name.trim();
    form.post(route('contract.quick.customer'), {
        preserveScroll: true,
        preserveState: true,
        onSuccess: (page) => {
            const created = (page.props.customers as Customer[]).filter((c) => c.name === name).sort((a, b) => b.id - a.id)[0];
            if (created) pick(created);
            emit('created', { name: form.contact_name, phone: form.phone });
            adding.value = false;
        },
    });
};
</script>

<template>
    <div class="relative" @focusout="leave">
        <div v-if="selected && !open" class="flex items-center justify-between gap-3 rounded-md border px-3 py-2 text-sm">
            <span>{{ selected.name }} ({{ selected.code }})</span>
            <button type="button" class="shrink-0 text-xs text-primary underline-offset-4 hover:underline" @click="start">
                {{ t('tickets.change_customer') }}
            </button>
        </div>
        <template v-else>
            <Input
                :id="id"
                v-model="search"
                type="search"
                :required="required"
                autocomplete="off"
                :placeholder="t('tickets.customer_search_placeholder')"
                @focus="open = true"
                @input="open = true"
                @keydown.enter.prevent="pickOnly"
                @keydown.esc="open = false"
            />
            <div v-if="open" class="absolute z-20 mt-1 w-full overflow-hidden rounded-md border bg-popover text-sm text-popover-foreground shadow-md">
                <ul v-if="matches.length" class="max-h-72 divide-y overflow-y-auto">
                    <li v-for="customer in matches" :key="customer.id">
                        <button type="button" class="w-full px-3 py-2 text-left hover:bg-muted/50" @mousedown.prevent @click="pick(customer)">
                            {{ customer.name }} ({{ customer.code }})
                        </button>
                    </li>
                </ul>
                <p v-else class="px-3 py-2 text-muted-foreground">{{ t('tickets.customer_not_found') }}</p>
                <button
                    v-if="canCreate && search.trim()"
                    type="button"
                    class="flex w-full items-center gap-2 border-t px-3 py-2 text-left font-medium text-primary hover:bg-muted/50"
                    @mousedown.prevent
                    @click="add"
                >
                    <Plus class="size-4 shrink-0" />
                    {{ t('tickets.add_customer_named', { name: search.trim() }) }}
                </button>
            </div>
        </template>

        <Dialog v-model:open="adding">
            <DialogContent>
                <form class="space-y-4" @submit.prevent="save">
                    <DialogHeader>
                        <DialogTitle>{{ t('tickets.add_customer') }}</DialogTitle>
                        <DialogDescription>{{ t('tickets.add_customer_hint') }}</DialogDescription>
                    </DialogHeader>
                    <div class="grid gap-2">
                        <Label for="new_customer_name" required>{{ t('tickets.customer_name') }}</Label>
                        <Input id="new_customer_name" v-model="form.name" required maxlength="255" />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="new_customer_contact">{{ t('tickets.contact_name') }}</Label>
                        <Input id="new_customer_contact" v-model="form.contact_name" maxlength="255" />
                        <InputError :message="form.errors.contact_name" />
                    </div>
                    <div class="grid gap-2">
                        <Label for="new_customer_phone">{{ t('tickets.contact_phone') }}</Label>
                        <Input id="new_customer_phone" v-model="form.phone" type="tel" maxlength="50" />
                        <InputError :message="form.errors.phone" />
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" @click="adding = false">{{ t('common.cancel') }}</Button>
                        <Button :disabled="form.processing">{{ t('tickets.add_customer') }}</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    </div>
</template>
