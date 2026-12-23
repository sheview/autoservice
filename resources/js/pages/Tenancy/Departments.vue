<script setup lang="ts">
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useListFilters } from '@/composables/useListFilters';
import AppLayout from '@/layouts/AppLayout.vue';
import { t } from '@/lib/i18n';
import type { BreadcrumbItem, Paginated, SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { ArrowDown, ArrowUp } from 'lucide-vue-next';
import { ref } from 'vue';

interface DepartmentRow {
    id: number;
    name: string;
    description: string | null;
    people: number;
}

interface Filters {
    search: string;
    people: string | null;
    sort: string;
    direction: 'asc' | 'desc';
    [key: string]: unknown;
}

const props = defineProps<{ departments: Paginated<DepartmentRow>; filters: Filters }>();

const page = usePage<SharedData>();
const breadcrumbs: BreadcrumbItem[] = [{ title: t('departments.title'), href: route('tenancy.departments.index') }];

const filters = useListFilters('tenancy.departments.index', props.filters);
const sortByName = () => {
    filters.direction = filters.sort === 'name' && filters.direction === 'asc' ? 'desc' : 'asc';
    filters.sort = 'name';
};

// One form for both: a new department, or the row being edited.
const editing = ref<DepartmentRow | null>(null);
const form = useForm({ name: '', description: '' });
const edit = (department: DepartmentRow | null) => {
    editing.value = department;
    form.clearErrors();
    form.name = department?.name ?? '';
    form.description = department?.description ?? '';
};
const save = () => {
    const options = { preserveScroll: true, onSuccess: () => edit(null) };
    if (editing.value) form.put(route('tenancy.departments.update', editing.value.id), options);
    else form.post(route('tenancy.departments.store'), options);
};

const destroy = (department: DepartmentRow) => {
    if (confirm(t('common.confirm_delete', { name: department.name }))) {
        router.delete(route('tenancy.departments.destroy', department.id), {
            preserveScroll: true,
            onSuccess: () => editing.value?.id === department.id && edit(null),
        });
    }
};

const selectClass = 'h-9 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs';
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('departments.title')" />

        <div class="space-y-6 p-4">
            <Heading :title="t('departments.title')" :description="t('departments.description')" />

            <p v-if="page.props.flash.success" class="rounded-md bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950 dark:text-green-200">
                {{ page.props.flash.success }}
            </p>
            <InputError :message="(page.props.errors as Record<string, string>).department" />

            <form class="space-y-3 rounded-md border p-4" @submit.prevent="save">
                <h3 class="text-sm font-semibold">{{ editing ? t('departments.edit') : t('departments.create') }}</h3>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div class="grid content-start gap-2">
                        <Label for="name" required>{{ t('departments.name') }}</Label>
                        <Input id="name" v-model="form.name" maxlength="100" required autocomplete="off" />
                        <InputError :message="form.errors.name" />
                    </div>
                    <div class="grid content-start gap-2">
                        <Label for="description">{{ t('departments.detail') }}</Label>
                        <Input id="description" v-model="form.description" maxlength="255" autocomplete="off" />
                        <InputError :message="form.errors.description" />
                    </div>
                </div>
                <div class="flex gap-2">
                    <Button size="sm" :disabled="form.processing">{{ t('common.save') }}</Button>
                    <Button v-if="editing" type="button" size="sm" variant="outline" @click="edit(null)">{{ t('common.cancel') }}</Button>
                </div>
            </form>

            <div class="flex flex-wrap gap-3">
                <Input v-model="filters.search" type="search" class="max-w-xs" :placeholder="t('departments.search_placeholder')" />
                <select v-model="filters.people" :class="selectClass" :aria-label="t('departments.people')">
                    <option :value="null">{{ t('departments.people_all') }}</option>
                    <option value="yes">{{ t('departments.people_yes') }}</option>
                    <option value="no">{{ t('departments.people_no') }}</option>
                </select>
            </div>

            <div class="overflow-x-auto rounded-md border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left">
                        <tr>
                            <th class="px-4 py-2 font-medium">
                                <button type="button" class="flex items-center gap-1" @click="sortByName">
                                    {{ t('departments.name') }}
                                    <template v-if="filters.sort === 'name'">
                                        <ArrowUp v-if="filters.direction === 'asc'" class="h-3 w-3" />
                                        <ArrowDown v-else class="h-3 w-3" />
                                    </template>
                                </button>
                            </th>
                            <th class="px-4 py-2 font-medium">{{ t('departments.detail') }}</th>
                            <th class="px-4 py-2 font-medium">{{ t('departments.people') }}</th>
                            <th class="px-4 py-2 text-right font-medium">{{ t('common.actions') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="department in departments.data" :key="department.id" class="border-t">
                            <td class="px-4 py-2 font-medium">{{ department.name }}</td>
                            <td class="px-4 py-2 text-muted-foreground">{{ department.description ?? '-' }}</td>
                            <td class="px-4 py-2">
                                {{ department.people ? t('departments.people_count', { count: department.people }) : t('departments.people_no') }}
                            </td>
                            <td class="whitespace-nowrap px-4 py-2 text-right">
                                <button type="button" class="text-primary underline-offset-4 hover:underline" @click="edit(department)">
                                    {{ t('common.edit') }}
                                </button>
                                <button
                                    type="button"
                                    class="ml-3 text-red-700 underline-offset-4 hover:underline dark:text-red-400"
                                    @click="destroy(department)"
                                >
                                    {{ t('common.delete') }}
                                </button>
                            </td>
                        </tr>
                        <tr v-if="departments.data.length === 0">
                            <td colspan="4" class="px-4 py-8 text-center text-muted-foreground">{{ t('common.no_results') }}</td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <Pagination :paginator="departments" />
        </div>
    </AppLayout>
</template>
