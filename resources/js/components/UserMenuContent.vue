<script setup lang="ts">
import UserInfo from '@/components/UserInfo.vue';
import { DropdownMenuGroup, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator } from '@/components/ui/dropdown-menu';
import { t } from '@/lib/i18n';
import type { SharedData, User } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { Building2, Check, List, LogOut, Settings } from 'lucide-vue-next';
import { computed } from 'vue';

interface Props {
    user: User;
}

defineProps<Props>();

// Companies to move to: staff log in as their own account there, platform users view as the company.
const page = usePage<SharedData>();
const viaPlatform = computed(() => !!page.props.impersonation || !!page.props.tenant?.is_platform);
const switchUrl = (ulid: string) => route(viaPlatform.value ? 'platform.impersonation.store' : 'platform.switch-company', ulid);
</script>

<template>
    <DropdownMenuLabel class="p-0 font-normal">
        <div class="flex items-center gap-2 px-1 py-1.5 text-left text-sm">
            <UserInfo :user="user" :show-email="true" />
        </div>
    </DropdownMenuLabel>
    <DropdownMenuSeparator />
    <DropdownMenuGroup>
        <DropdownMenuItem :as-child="true">
            <Link class="block w-full" :href="route('profile.edit')" as="button">
                <Settings class="mr-2 h-4 w-4" />
                {{ t('settings.menu') }}
            </Link>
        </DropdownMenuItem>
    </DropdownMenuGroup>
    <template v-if="page.props.companies?.length">
        <DropdownMenuSeparator />
        <DropdownMenuLabel class="text-xs font-normal text-muted-foreground">{{ t('settings.switch_company') }}</DropdownMenuLabel>
        <DropdownMenuGroup class="max-h-60 overflow-y-auto">
            <DropdownMenuItem v-for="company in page.props.companies" :key="company.ulid" :as-child="true" :disabled="company.current">
                <Link v-if="!company.current" class="block w-full" method="post" :href="switchUrl(company.ulid)" as="button">
                    <Building2 class="mr-2 h-4 w-4 shrink-0" />
                    <span class="truncate text-left" :title="company.name">{{ company.name }}</span>
                </Link>
                <span v-else class="flex w-full items-center font-medium">
                    <Check class="mr-2 h-4 w-4 shrink-0" />
                    <span class="truncate" :title="company.name">{{ company.name }}</span>
                </span>
            </DropdownMenuItem>
        </DropdownMenuGroup>
        <DropdownMenuItem v-if="viaPlatform" :as-child="true">
            <Link class="block w-full" :href="route('platform.impersonation.index')" as="button">
                <List class="mr-2 h-4 w-4 shrink-0" />
                {{ t('settings.all_companies') }}
            </Link>
        </DropdownMenuItem>
    </template>
    <DropdownMenuSeparator />
    <DropdownMenuItem :as-child="true">
        <Link class="block w-full" method="post" :href="route('logout')" as="button">
            <LogOut class="mr-2 h-4 w-4" />
            {{ t('settings.logout') }}
        </Link>
    </DropdownMenuItem>
</template>
