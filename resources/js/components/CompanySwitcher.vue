<script setup lang="ts">
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { companyColor } from '@/lib/companyColor';
import { t } from '@/lib/i18n';
import type { SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { Building2, Check, ChevronDown } from 'lucide-vue-next';
import { computed } from 'vue';

/**
 * Which company is being worked in, on every page, for people who work in several; press to change.
 * Platform users viewing as a company have ImpersonationBanner instead.
 */
const page = usePage<SharedData>();
const companies = computed(() => (page.props.impersonation || page.props.tenant?.is_platform ? [] : (page.props.companies ?? [])));
const current = computed(() => (companies.value.length > 1 ? companies.value.find((company) => company.current) : undefined));
</script>

<template>
    <DropdownMenu v-if="current">
        <DropdownMenuTrigger
            class="flex min-w-0 items-center gap-1.5 rounded-full px-3 py-1.5 text-sm font-medium outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2"
            :class="companyColor(current.ulid, companies).badge"
            :title="current.name"
        >
            <Building2 class="size-4 shrink-0" />
            <span class="truncate">{{ current.name }}</span>
            <ChevronDown class="size-4 shrink-0" />
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="max-w-80">
            <DropdownMenuLabel class="text-xs font-normal text-muted-foreground">{{ t('settings.switch_company') }}</DropdownMenuLabel>
            <DropdownMenuItem v-for="company in companies" :key="company.ulid" :as-child="true" :disabled="company.current">
                <component
                    :is="company.current ? 'span' : Link"
                    class="flex w-full items-center gap-2 text-left"
                    v-bind="company.current ? {} : { method: 'post', href: route('platform.switch-company', company.ulid), as: 'button' }"
                >
                    <span class="size-2.5 shrink-0 rounded-full" :class="companyColor(company.ulid, companies).dot" />
                    <span class="truncate">{{ company.name }}</span>
                    <Check v-if="company.current" class="ml-auto size-4 shrink-0" />
                </component>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
