<script setup lang="ts">
import { t } from '@/lib/i18n';
import { computed } from 'vue';

/**
 * Who a job is given to, in one select: a person, everyone in a department, or (tickets) everyone with a role.
 * Only one of the three models is set at a time; none = not assigned. Attributes (id, class, required) go to the select.
 */
defineProps<{
    people: { id: number; name: string }[];
    // people = how many in it may do this work; with none it cannot be chosen (nobody would see the job)
    departments: { id: number; name: string; people: number }[];
    roles?: { name: string; label: string }[];
    /** Text of the empty choice. */
    empty: string;
    /** The empty choice is only a prompt. */
    mustChoose?: boolean;
}>();

const user = defineModel<number | null>('user', { required: true });
const department = defineModel<number | null>('department', { required: true });
const role = defineModel<string | null>('role', { default: null });

const choice = computed({
    // A job someone took stays their department's: the person comes first.
    get: () => (user.value ? `user:${user.value}` : department.value ? `department:${department.value}` : role.value ? `role:${role.value}` : ''),
    set: (value: string) => {
        const [kind, key] = [value.slice(0, value.indexOf(':')), value.slice(value.indexOf(':') + 1)];
        user.value = kind === 'user' ? Number(key) : null;
        department.value = kind === 'department' ? Number(key) : null;
        role.value = kind === 'role' ? key : null;
    },
});
</script>

<template>
    <select v-model="choice">
        <option value="" :disabled="mustChoose">{{ empty }}</option>
        <optgroup :label="t('tickets.assign_people')">
            <option v-for="person in people" :key="person.id" :value="`user:${person.id}`">{{ person.name }}</option>
        </optgroup>
        <optgroup v-if="departments.length" :label="t('tickets.assign_departments')">
            <option v-for="item in departments" :key="item.id" :value="`department:${item.id}`" :disabled="item.people === 0">
                {{
                    item.people
                        ? t('tickets.department_option', { department: item.name, count: item.people })
                        : t('tickets.department_empty', { department: item.name })
                }}
            </option>
        </optgroup>
        <optgroup v-if="roles?.length" :label="t('tickets.assign_roles')">
            <option v-for="item in roles" :key="item.name" :value="`role:${item.name}`">{{ t('tickets.role_option', { role: item.label }) }}</option>
        </optgroup>
    </select>
</template>
