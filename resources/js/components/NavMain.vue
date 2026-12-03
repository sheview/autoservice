<script setup lang="ts">
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuBadge,
    SidebarMenuButton,
    SidebarMenuItem,
    useSidebar,
} from '@/components/ui/sidebar';
import { type NavItem, type SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronDown } from 'lucide-vue-next';
import { computed, ref } from 'vue';

const props = defineProps<{
    items: NavItem[];
}>();

const page = usePage<SharedData>();
const { state } = useSidebar();

const isAt = (href: string) => page.url === href || page.url.startsWith(`${href}/`) || page.url.startsWith(`${href}?`);
// How closely an item matches the page open now: the length of its longest address that does (0: none),
// its own address a little ahead of the pages it stands for ("also").
const matchOf = (item: NavItem) =>
    Math.max(0, isAt(item.href) ? item.href.length + 0.5 : 0, ...(item.also ?? []).filter(isAt).map((href) => href.length));
// Only the closest match is current: on /reports/parts-issued that is "parts issued", not "reports"
// (/reports) as well; on /pm-dashboard the PM overview, not also "PM report" whose tab it shares.
const bestMatch = computed(() => Math.max(0, ...props.items.map(matchOf)));
const isActive = (item: NavItem) => bestMatch.value > 0 && matchOf(item) === bestMatch.value;

// Items in their sections, in the order the server sent them (a section with nothing the user may open is not there).
const sections = computed(() =>
    props.items.reduce<{ label: string | null; items: NavItem[] }[]>((list, item) => {
        const label = item.group ?? null;
        const last = list[list.length - 1];
        if (last && last.label === label) {
            last.items.push(item);
        } else {
            list.push({ label, items: [item] });
        }
        return list;
    }, []),
);

// Sections the user folded, remembered in this browser. The section of the page open now always
// shows, and so does every section while the sidebar is shrunk to icons (no labels to unfold with).
const STORAGE_KEY = 'nav.collapsed';
const readCollapsed = (): string[] => {
    try {
        return JSON.parse(localStorage.getItem(STORAGE_KEY) ?? '[]');
    } catch {
        return [];
    }
};
const collapsed = ref<string[]>(readCollapsed());
const toggle = (label: string) => {
    collapsed.value = collapsed.value.includes(label) ? collapsed.value.filter((l) => l !== label) : [...collapsed.value, label];
    try {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(collapsed.value));
    } catch {
        // storage blocked: folding still works until the next page
    }
};
const isOpen = (section: { label: string | null; items: NavItem[] }) =>
    section.label === null || state.value === 'collapsed' || !collapsed.value.includes(section.label) || section.items.some((i) => isActive(i));
</script>

<template>
    <SidebarGroup v-for="(section, index) in sections" :key="section.label ?? `top-${index}`" class="px-2 py-0" :class="{ 'pt-1': section.label }">
        <SidebarGroupLabel v-if="section.label" as-child>
            <button
                type="button"
                class="w-full justify-between text-xs font-semibold text-muted-foreground hover:bg-sidebar-accent hover:text-sidebar-accent-foreground"
                :aria-expanded="isOpen(section)"
                @click="toggle(section.label)"
            >
                {{ section.label }}
                <ChevronDown class="transition-transform" :class="{ '-rotate-90': !isOpen(section) }" />
            </button>
        </SidebarGroupLabel>
        <SidebarMenu v-show="isOpen(section)">
            <SidebarMenuItem v-for="item in section.items" :key="item.href">
                <!-- Bold, a size up from the default, 20px icons; the page open now as a violet pill, as the logo.
                     Shrunk to icons the 32px button keeps 6px around the 20px icon, so the pill covers it whole. -->
                <SidebarMenuButton
                    as-child
                    :is-active="isActive(item)"
                    :tooltip="item.title"
                    class="h-9 text-[15px] font-semibold text-sidebar-foreground/90 data-[active=true]:bg-gradient-to-r data-[active=true]:from-violet-500 data-[active=true]:to-indigo-500 data-[active=true]:font-semibold data-[active=true]:text-white data-[active=true]:shadow-md data-[active=true]:shadow-black/25 group-data-[collapsible=icon]:!p-1.5 [&>svg]:size-5"
                >
                    <Link :href="item.href">
                        <component :is="item.icon" />
                        <span>{{ item.title }}</span>
                    </Link>
                </SidebarMenuButton>
                <!-- Open work of their own (MyOpenWorkCounts); hidden when shrunk to icons. -->
                <SidebarMenuBadge
                    v-if="item.badge"
                    class="top-2 rounded-full bg-rose-500 px-1.5 font-semibold text-white peer-hover/menu-button:text-white peer-data-[active=true]/menu-button:text-white"
                >
                    {{ item.badge > 99 ? '99+' : item.badge }}
                </SidebarMenuBadge>
            </SidebarMenuItem>
        </SidebarMenu>
    </SidebarGroup>
</template>
