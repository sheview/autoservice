import type { LucideIcon } from 'lucide-vue-next';

export interface Auth {
    user: User;
    permissions: string[];
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    href: string;
    icon?: LucideIcon;
    isActive?: boolean;
    // The sidebar section it belongs to (null = above the sections).
    group?: string | null;
    // Other pages it stands for (the tabs of its set): it is marked current on those too.
    also?: string[];
    // Open work of the person's own, shown after the title (0 or none = no number).
    badge?: number;
}

export interface SharedData {
    name: string;
    quote?: { message: string; author: string };
    auth: Auth;
    /** is_sample: the training company (SampleCompanySeeder), a banner shows on every page. */
    tenant: { name: string; is_platform: boolean; is_sample: boolean } | null;
    impersonation: { tenant: { name: string } } | null;
    /** Companies to move to from the user menu (staff: their own accounts; platform users: companies in use); empty for most people. */
    companies: { ulid: string; name: string; current: boolean }[];
    /** Sidebar items built on the server from config/modules.php; icon is a lucide icon name. */
    // tab: "{set}.{tab}" — shown as a tab bar on top of the pages of the set (ModuleTabs), not in the sidebar
    // pinned: a page of a tab set that stays in the sidebar too
    navigation: { title: string; href: string; icon: string; group: string | null; tab: string | null; pinned: boolean }[];
    /** Open work of the person's own after some sidebar items: href => count. Deferred: undefined until it arrives. */
    navCounts?: Record<string, number>;
    flash: { success: string | null; error: string | null; warning?: string | null };
    /** The company's paid period; null for the platform tenant and customer accounts. */
    subscription: {
        state: 'unlimited' | 'not_started' | 'active' | 'expiring' | 'grace' | 'locked';
        starts_on: string | null;
        ends_on: string | null;
        days_left: number | null;
        read_only_until: string | null;
        read_only: boolean;
        locked: boolean;
    } | null;
    locale: string;
    translations: Record<string, unknown>;
    ziggy: {
        location: string;
        url: string;
        port: null | number;
        defaults: Record<string, unknown>;
        routes: Record<string, string>;
    };
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
}

export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    from: number | null;
    to: number | null;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
    // Laravel's page links: "previous", the numbers (null url = "..."), "next".
    links?: { url: string | null; label: string; active: boolean }[];
}

export type BreadcrumbItemType = BreadcrumbItem;
