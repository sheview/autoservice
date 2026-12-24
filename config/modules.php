<?php

/*
|--------------------------------------------------------------------------
| Modules and navigation
|--------------------------------------------------------------------------
|
| "toggleable": business modules that the platform can switch on or off per tenant.
| Each one is a Pennant feature "module.{key}" scoped to the Tenant; "default" is the value
| a tenant gets until the platform changes it. Routes of a module use the middleware
| "module:{key}" (404 when switched off). Core modules (Tenancy, Identity, Platform) are
| always on and are not listed here. The platform tenant never gets business modules.
|
| "navigation": the sidebar, in order. An item is shown when the user has "permission" (if set)
| (one name, or a list = any of them) and the tenant has "module" switched on (if set; a list = all of them); "staff" items are hidden from customer
| accounts; "shared" items only when another company shares one of those abilities with the user; "company" items are only shown inside a customer company (not the platform). "icon" is a lucide icon name that
| resources/js/components/AppSidebar.vue knows. "title" is a key of lang/{locale}/ui.php.
|
*/

return [
    'toggleable' => [
        'asset' => ['default' => true],
        'contract' => ['default' => true],
        'service' => ['default' => true],
        // The cause behind repeating tickets, and planned changes with approval.
        'problem' => ['default' => true],
        'change' => ['default' => true],
        'maintenance' => ['default' => true],
        'labeling' => ['default' => true],
        'inventory' => ['default' => true],
        'survey' => ['default' => true],
        'reporting' => ['default' => true],
        // Requests to enter customers' server rooms, with each room's own rules.
        'room_access' => ['default' => true],
        // The repair fee claim form an outside technician downloads from a ticket's link: only for
        // the companies that pay outside technicians this way (off until switched on).
        'repair_claim' => ['default' => false],
        // The register of outside technicians around the country, who sign up through the
        // company's link (other companies see it through a share: field-technicians.view).
        'field_technicians' => ['default' => false],
        // Drafting tickets and PM templates and analysing problems with AI (Platform\Support\OpenAi): what is typed goes to
        // OpenAI, as each form says. On for every company; a platform admin can switch it off for one.
        'ai' => ['default' => true],
    ],

    // "group" = the sidebar section (a key of lang/{locale}/ui.php "nav_groups"); items of a
    // section stay together, in this order. No group = above the sections.
    'navigation' => [
        ['title' => 'nav.dashboard', 'route' => 'dashboard', 'icon' => 'layout-grid', 'permission' => 'dashboard.view'],

        // The user's work and the one calendar (own work, the team's PM, the server rooms).
        ['group' => 'service', 'title' => 'nav.my_work', 'route' => 'service.my-work', 'icon' => 'user-check', 'permission' => ['tickets.view', 'pm-visits.view', 'room-access.view'], 'module' => 'service', 'staff' => true],
        ['group' => 'service', 'title' => 'nav.tickets', 'route' => 'service.tickets.index', 'icon' => 'wrench', 'permission' => 'tickets.view', 'module' => 'service'],
        ['group' => 'service', 'title' => 'nav.problems', 'route' => 'problem.problems.index', 'icon' => 'bug', 'permission' => 'problems.view', 'module' => 'problem', 'staff' => true],
        ['group' => 'service', 'title' => 'nav.changes', 'route' => 'change.changes.index', 'icon' => 'git-pull-request-arrow', 'permission' => 'changes.view', 'module' => 'change', 'staff' => true],
        // Outside technicians: the company's own register, or one another company shares with it
        // ("or_shared": shown when the module is on OR a share gives it).
        ['group' => 'service', 'title' => 'nav.field_technicians', 'route' => 'service.field-technicians.index', 'icon' => 'user-search', 'permission' => 'field-technicians.view', 'module' => 'field_technicians', 'shared' => ['field-technicians.view'], 'or_shared' => true, 'staff' => true],
        ['group' => 'service', 'title' => 'nav.room_access', 'route' => 'room-access.requests.index', 'icon' => 'door-open', 'permission' => 'room-access.view', 'module' => 'room_access', 'staff' => true, 'company' => true],
        ['group' => 'service', 'title' => 'nav.ip_check', 'route' => 'asset.ip-check', 'icon' => 'network', 'permission' => 'ip-check.view', 'module' => 'asset', 'staff' => true],

        ['group' => 'assets', 'title' => 'nav.assets', 'route' => 'asset.assets.index', 'icon' => 'hard-drive', 'permission' => 'assets.view', 'module' => 'asset'],
        ['group' => 'assets', 'title' => 'nav.labels', 'route' => 'labeling.labels.index', 'icon' => 'qr-code', 'permission' => 'labels.view', 'module' => 'labeling', 'staff' => true],

        ['group' => 'stock', 'title' => 'nav.parts', 'route' => 'inventory.parts.index', 'icon' => 'package', 'permission' => 'parts.view', 'module' => 'inventory', 'staff' => true],
        ['group' => 'stock', 'title' => 'nav.stock_movements', 'route' => 'inventory.movements.index', 'icon' => 'arrow-left-right', 'permission' => 'stock-movements.view', 'module' => 'inventory', 'staff' => true],
        ['group' => 'stock', 'title' => 'nav.purchase_requests', 'route' => 'inventory.purchase-requests.index', 'icon' => 'shopping-cart', 'permission' => 'purchase-requests.view', 'module' => 'inventory', 'staff' => true],
        // Parts and assets other companies share with this one (Platform\CrossTenant).

        // Issuing parts and lending assets: one page, narrowed to parts or assets by its own tabs.
        ['group' => 'checkouts', 'title' => 'nav.checkouts', 'route' => 'asset.requests.index', 'icon' => 'hand-helping', 'permission' => 'asset-checkouts.view', 'module' => 'asset', 'staff' => true],

        // Preventive maintenance: work orders opened for a contract (or cut from a plan, when rounds should be made
        // ahead), checked, approved and reported to customers.
        // "tab" = shown as a tab bar on top of the pages ("{set}.{tab}"): the sidebar keeps only the first
        // item of the set the user may open, the others are tabs (ภาพรวม / ใบงาน PM / ตั้งค่า PM)
        // and, within a tab, sub-tabs. A customer account only has its reports.
        // The PM menu is for those who run the work; technicians work from "งานของฉัน" (the
        // work orders and the field pages still open by their own permissions).
        // "pinned": also in the sidebar (used every day), besides the set's first page.
        ['group' => 'pm', 'tab' => 'pm.overview', 'title' => 'nav.pm_dashboard', 'route' => 'maintenance.dashboard', 'icon' => 'gauge', 'permission' => 'pm-reports.view', 'module' => 'maintenance', 'staff' => true],
        // Customer accounts see their own customer's published reports here.
        ['group' => 'pm', 'tab' => 'pm.overview', 'title' => 'nav.pm_customer_reports', 'route' => 'maintenance.customer-reports.index', 'icon' => 'file-text', 'permission' => 'pm-reports.view', 'module' => 'maintenance'],
        // PM plans have no menu: work orders are made directly, from the button on their list. Plans already made keep cutting their rounds
        // and open from their work orders and the calendar.
        // The PM schedule is a view of the one calendar on "งานของฉัน" (the PM work orders list links to it).
        ['group' => 'pm', 'tab' => 'pm.visits', 'title' => 'nav.pm_visits', 'route' => 'maintenance.visits.index', 'icon' => 'clipboard-list', 'pinned' => true, 'permission' => ['pm-visits.create', 'pm-visits.review', 'pm-visits.approve'], 'module' => 'maintenance', 'staff' => true],
        ['group' => 'pm', 'tab' => 'pm.visits', 'title' => 'nav.pm_equipment', 'route' => 'maintenance.equipment.index', 'icon' => 'hard-drive', 'permission' => ['pm-plans.create', 'pm-plans.update'], 'module' => ['maintenance', 'asset'], 'staff' => true],
        ['group' => 'pm', 'tab' => 'pm.overview', 'title' => 'nav.pm_reports', 'route' => 'maintenance.reports.index', 'icon' => 'bar-chart-3', 'pinned' => true, 'permission' => 'pm-reports.view', 'module' => 'maintenance', 'staff' => true],
        ['group' => 'pm', 'tab' => 'pm.settings', 'title' => 'nav.pm_checklists', 'route' => 'maintenance.checklists.index', 'icon' => 'list-checks', 'permission' => 'pm-checklists.manage', 'module' => 'maintenance', 'staff' => true],
        ['group' => 'pm', 'tab' => 'pm.settings', 'title' => 'nav.pm_instruments', 'route' => 'maintenance.instruments.index', 'icon' => 'gauge', 'permission' => 'pm-settings.manage', 'module' => 'maintenance', 'staff' => true],
        ['group' => 'pm', 'tab' => 'pm.settings', 'title' => 'nav.pm_settings', 'route' => 'maintenance.settings.edit', 'icon' => 'settings', 'permission' => 'pm-settings.manage', 'module' => 'maintenance', 'staff' => true, 'company' => true],

        ['group' => 'customers', 'title' => 'nav.customers', 'route' => 'contract.customers.index', 'icon' => 'briefcase', 'permission' => 'customers.view', 'module' => 'contract'],
        ['group' => 'customers', 'title' => 'nav.contracts', 'route' => 'contract.contracts.index', 'icon' => 'file-text', 'permission' => 'contracts.view', 'module' => 'contract'],

        ['group' => 'reports', 'title' => 'nav.reports', 'route' => 'reporting.reports.index', 'icon' => 'bar-chart-3', 'permission' => 'reports.view', 'module' => 'reporting'],
        ['group' => 'reports', 'title' => 'nav.parts_issued', 'route' => 'reporting.parts-issued.index', 'icon' => 'package', 'permission' => 'reports.view', 'module' => ['reporting', 'inventory'], 'staff' => true],
        ['group' => 'reports', 'title' => 'nav.people_summary', 'route' => 'reporting.people.index', 'icon' => 'user-search', 'permission' => 'summary-people.view', 'module' => 'reporting', 'staff' => true],
        ['group' => 'reports', 'title' => 'nav.project_summary', 'route' => 'reporting.projects.index', 'icon' => 'folder-kanban', 'permission' => 'summary-projects.view', 'module' => ['reporting', 'contract']],
        ['group' => 'reports', 'title' => 'nav.surveys', 'route' => 'survey.surveys.index', 'icon' => 'star', 'permission' => 'surveys.view', 'module' => 'survey'],

        ['group' => 'help', 'title' => 'nav.manuals', 'route' => 'document.manuals.index', 'icon' => 'book-open', 'permission' => 'manuals.view'],
        // Settings: one sidebar entry ("ตั้งค่าบริษัท", nav_sets.settings), the pages as tabs
        // (ผู้ใช้และสิทธิ์ / บริษัท / งานบริการ / ระบบ) and sub-tabs.
        ['group' => 'settings', 'tab' => 'settings.users', 'title' => 'nav.users', 'route' => 'identity.users.index', 'icon' => 'users', 'permission' => 'users.view'],
        ['group' => 'settings', 'tab' => 'settings.users', 'title' => 'nav.account_requests', 'route' => 'identity.account-requests.index', 'icon' => 'user-check', 'permission' => 'users.manage', 'staff' => true, 'company' => true],
        ['group' => 'settings', 'tab' => 'settings.users', 'title' => 'nav.roles', 'route' => 'identity.roles.index', 'icon' => 'shield-check', 'permission' => 'roles.manage'],
        ['group' => 'settings', 'tab' => 'settings.company', 'title' => 'nav.company', 'route' => 'tenancy.company.edit', 'icon' => 'building', 'permission' => 'company.view', 'company' => true],
        ['group' => 'settings', 'tab' => 'settings.company', 'title' => 'nav.branches', 'route' => 'tenancy.branches.index', 'icon' => 'map-pin', 'permission' => 'branches.view', 'company' => true],
        ['group' => 'settings', 'tab' => 'settings.company', 'title' => 'nav.departments', 'route' => 'tenancy.departments.index', 'icon' => 'users', 'permission' => 'company.manage', 'company' => true],
        ['group' => 'settings', 'tab' => 'settings.company', 'title' => 'nav.holidays', 'route' => 'service.holidays.index', 'icon' => 'calendar-days', 'permission' => 'holidays.view', 'module' => 'service'],
        ['group' => 'settings', 'tab' => 'settings.company', 'title' => 'nav.company_shares', 'route' => 'platform.company-shares.index', 'icon' => 'share-2', 'permission' => 'company.manage', 'company' => true],
        ['group' => 'settings', 'tab' => 'settings.service', 'title' => 'nav.repair_presets', 'route' => 'service.presets.edit', 'icon' => 'list-checks', 'permission' => 'company.manage', 'module' => 'service', 'company' => true],
        ['group' => 'settings', 'tab' => 'settings.service', 'title' => 'nav.server_rooms', 'route' => 'room-access.rooms.index', 'icon' => 'server', 'permission' => 'room-access.manage', 'module' => 'room_access', 'staff' => true, 'company' => true],
        ['group' => 'settings', 'tab' => 'settings.system', 'title' => 'nav.alerts', 'route' => 'platform.alerts.edit', 'icon' => 'bell', 'permission' => 'alerts.manage', 'company' => true],
        ['group' => 'settings', 'tab' => 'settings.system', 'title' => 'nav.activity_log', 'route' => 'platform.activity-log', 'icon' => 'scroll-text', 'permission' => 'activity-log.view'],
        // Lists behind the drop-downs of assets and parts (both share them).
        ['group' => 'settings', 'title' => 'nav.asset_categories', 'route' => 'asset.categories.index', 'icon' => 'tags', 'permission' => 'asset-categories.view', 'module' => 'asset'],
        ['group' => 'settings', 'title' => 'nav.storage_locations', 'route' => 'asset.locations.index', 'icon' => 'warehouse', 'permission' => 'asset-categories.view', 'module' => 'asset'],

        ['group' => 'platform', 'title' => 'nav.tenants', 'route' => 'platform.impersonation.index', 'icon' => 'building-2', 'permission' => 'platform.impersonate'],
        ['group' => 'platform', 'title' => 'nav.linked_staff', 'route' => 'platform.linked-staff.index', 'icon' => 'users', 'permission' => 'platform.tenants'],
        ['group' => 'platform', 'title' => 'nav.platform_settings', 'route' => 'platform.settings.edit', 'icon' => 'settings', 'permission' => 'platform.tenants'],
        // A backup holds every company's data: the superadmin only.
        ['group' => 'platform', 'title' => 'nav.backups', 'route' => 'platform.backups.index', 'icon' => 'database-backup', 'permission' => 'platform.full_access'],
    ],
];
