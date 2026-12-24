<?php

namespace App\Modules\Identity\Support;

/**
 * Every permission in the system ({resource}.{action}) and the default roles of a tenant, as
 * agreed in permissions.json. Each grant of a role carries a scope (DataScope):
 *
 *   all       every record of the company
 *   branch    records of the user's own branch (and those of no branch)
 *   project   the user's own records and those of the projects (MA contracts) whose team they
 *             are on (contract_members); a resource without projects counts only its own
 *   own       records the user made, is assigned to or holds (each resource says which)
 *   customer  records of the customer the account belongs to (customer accounts only)
 *
 * Nothing is allowed unless granted. Permissions are global; roles are created per tenant from
 * DEFAULT_ROLES when the tenant is created, after which each tenant may change its own roles on
 * the roles matrix (except the admin role, which always holds everything). SyncPermissions adds
 * missing permission rows; `platform:sync-permissions --defaults` puts the default roles back.
 */
class PermissionCatalog
{
    public const SCOPE_ALL = 'all';

    public const SCOPE_BRANCH = 'branch';

    public const SCOPE_OWN = 'own';

    public const SCOPE_CUSTOMER = 'customer';

    public const SCOPE_PROJECT = 'project';

    /** Widest first: with several roles a user gets the widest scope any of them grants. */
    public const SCOPES = [self::SCOPE_ALL, self::SCOPE_BRANCH, self::SCOPE_CUSTOMER, self::SCOPE_PROJECT, self::SCOPE_OWN];

    /**
     * Technician grants that reach the projects of the user's team (scope project) rather than
     * only their own records: what they see, and which projects they may ask for (ContractOptions).
     * Changing and closing work stay "own".
     */
    public const TECHNICIAN_PROJECT_GRANTS = [
        'tickets.view', 'pm-visits.view', 'asset-checkouts.view', 'asset-checkouts.request', 'customers.view', 'contracts.view',
        'purchase-requests.view', 'purchase-requests.create', 'room-access.view', 'room-access.request',
    ];

    public const PERMISSIONS = [
        'dashboard' => ['view'],
        'tickets' => ['view', 'create', 'update', 'assign', 'close', 'delete', 'export', 'approve'],
        // The cause behind tickets that keep coming back.
        'problems' => ['view', 'create', 'update'],
        // Planned changes: approve = decide on a request (never one's own) and check its result.
        'changes' => ['view', 'create', 'update', 'approve'],
        // PM work orders: complete = do the work and hand it in; review = check what was handed in;
        // approve = approve the report (or send it back); publish = make it the customer's report and close.
        'pm-visits' => ['view', 'create', 'update', 'complete', 'review', 'approve', 'publish', 'delete'],
        'pm-plans' => ['view', 'create', 'update', 'delete'],
        'pm-checklists' => ['view', 'manage'],
        // Approved PM reports: view = the report pages and PDFs; share = make and revoke customers' links.
        'pm-reports' => ['view', 'share'],
        'pm-settings' => ['manage'],
        // Free IP / IP management: run = find, reserve, give out and release addresses;
        // manage = keep networks and subnets, exclude addresses.
        'ip-check' => ['view', 'run', 'manage'],
        // move = change only where a device is (branch, location), e.g. from its QR page.
        'assets' => ['view', 'create', 'update', 'delete', 'export', 'import', 'move'],
        // Issue/loan requests (assets and parts, several lines): request = ask for oneself; create =
        // a request for anyone; approve = decide; fulfill = hand out (and backorder); return = take back.
        'asset-checkouts' => ['view', 'request', 'create', 'approve', 'fulfill', 'return'],
        'asset-categories' => ['view', 'manage'],
        'labels' => ['view', 'print'],
        'customers' => ['view', 'create', 'update', 'delete'],
        'contracts' => ['view', 'create', 'update', 'delete', 'import', 'export'],
        // issue = take parts (to a ticket, or on a part issue/loan form); serials = part categories and
        // which parts are followed piece by piece by serial number (admin only by default).
        'parts' => ['view', 'create', 'update', 'delete', 'issue', 'import', 'export', 'serials'],
        // receive = mark an approved request ordered, then received.
        'purchase-requests' => ['view', 'create', 'update', 'approve', 'delete', 'receive'],
        'stock-movements' => ['view', 'create'],
        // Entering customers' server rooms: request = ask for oneself; approve = decide (never one's
        // own); manage = rooms, their rules and approvers; view-id = see entrants' full ID numbers.
        'room-access' => ['view', 'request', 'approve', 'manage', 'view-id'],
        // Outside technicians who signed up: view = find and contact them (also a register another
        // company shares); manage = approve, correct and remove them in the company's own register.
        'field-technicians' => ['view', 'manage'],
        'reports' => ['view', 'export'],
        'summary-people' => ['view'],
        'summary-projects' => ['view'],
        'surveys' => ['view', 'respond', 'manage'],
        'users' => ['view', 'manage'],
        'roles' => ['manage'],
        'branches' => ['view', 'manage'],
        'holidays' => ['view', 'manage'],
        'company' => ['view', 'manage'],
        'alerts' => ['manage'],
        'activity-log' => ['view'],
        // Not in permissions.json: the company's manuals (links and files).
        'manuals' => ['view', 'manage'],
        // impersonate = enter a customer tenant; full_access = pass every check while inside.
        'platform' => ['impersonate', 'tenants', 'full_access'],
    ];

    /**
     * Where each resource sits on the sidebar (config/modules.php "navigation"): its section
     * (lang ui.nav_groups; null = above the sections) and the module it belongs to (null = always
     * there). The roles matrix lists resources in this order, by section, and leaves out those of
     * modules the company does not use. Every resource but "platform" and NO_MENU is here.
     */
    public const MENU = [
        'dashboard' => [null, null],
        'tickets' => ['service', 'service'],
        'problems' => ['service', 'problem'],
        'changes' => ['service', 'change'],
        'room-access' => ['service', 'room_access'],
        // No module: a company may read another's register through a share without keeping its own.
        'field-technicians' => ['service', null],
        'pm-visits' => ['pm', 'maintenance'],
        'pm-plans' => ['pm', 'maintenance'],
        'pm-checklists' => ['pm', 'maintenance'],
        'pm-reports' => ['pm', 'maintenance'],
        'pm-settings' => ['pm', 'maintenance'],
        'ip-check' => ['service', 'asset'],
        'assets' => ['assets', 'asset'],
        'asset-checkouts' => ['assets', 'asset'],
        'asset-categories' => ['assets', 'asset'],
        'labels' => ['assets', 'labeling'],
        'customers' => ['customers', 'contract'],
        'contracts' => ['customers', 'contract'],
        'parts' => ['stock', 'inventory'],
        'purchase-requests' => ['stock', 'inventory'],
        'stock-movements' => ['stock', 'inventory'],
        'reports' => ['reports', 'reporting'],
        'summary-people' => ['reports', 'reporting'],
        'summary-projects' => ['reports', 'reporting'],
        'surveys' => ['reports', 'survey'],
        'manuals' => ['help', null],
        'users' => ['settings', null],
        'roles' => ['settings', null],
        'branches' => ['settings', null],
        'holidays' => ['settings', 'service'],
        'company' => ['settings', null],
        'alerts' => ['settings', null],
        'activity-log' => ['settings', null],
    ];

    /**
     * Resources whose menu was taken off the sidebar: left off the roles matrix too. Their
     * permissions still exist and grants already held are kept (the pages still check them).
     */
    public const NO_MENU = [];

    public const SUPERADMIN = 'superadmin';

    public const CENTRAL_HELPDESK = 'central_helpdesk';

    public const CENTRAL_TECHNICIAN = 'central_technician';

    /**
     * Roles of the platform tenant. '*' = every permission. Central staff enter any customer
     * tenant (platform.impersonate) and work there with the tenant permissions listed here,
     * always over the whole company (scope all): the daily work, nothing that configures it.
     *
     * @var array<string, array{label: string, permissions: list<string>|string}>
     */
    public const PLATFORM_ROLES = [
        self::SUPERADMIN => [
            'label' => 'ผู้ดูแลแพลตฟอร์ม',
            'permissions' => '*',
        ],
        self::CENTRAL_HELPDESK => [
            'label' => 'Helpdesk ส่วนกลาง',
            'permissions' => [
                'platform.impersonate',
                'dashboard.view', 'branches.view',
                'tickets.view', 'tickets.create', 'tickets.update', 'tickets.assign',
                'problems.view', 'problems.create', 'problems.update', 'changes.view', 'changes.create', 'changes.update',
                'pm-visits.view', 'pm-visits.update', 'pm-visits.review', 'pm-plans.view', 'pm-plans.update', 'pm-checklists.view', 'pm-reports.view', 'pm-reports.share',
                'ip-check.view', 'ip-check.run',
                'assets.view', 'assets.move', 'asset-checkouts.view', 'asset-checkouts.create', 'asset-checkouts.fulfill', 'asset-checkouts.return', 'asset-categories.view', 'labels.view',
                'customers.view', 'contracts.view',
                'parts.view', 'stock-movements.view', 'purchase-requests.view', 'purchase-requests.create',
                'reports.view', 'summary-people.view', 'summary-projects.view', 'surveys.view', 'holidays.view', 'manuals.view',
            ],
        ],
        self::CENTRAL_TECHNICIAN => [
            'label' => 'ช่างส่วนกลาง',
            'permissions' => [
                'platform.impersonate',
                'dashboard.view', 'branches.view',
                'tickets.view', 'tickets.update', 'tickets.close',
                'problems.view', 'changes.view',
                'pm-visits.view', 'pm-visits.update', 'pm-visits.complete', 'pm-plans.view', 'pm-checklists.view',
                'ip-check.view', 'ip-check.run',
                'assets.view', 'assets.update', 'assets.move', 'asset-checkouts.view', 'asset-checkouts.request', 'asset-checkouts.return',
                'labels.view', 'labels.print',
                'customers.view', 'contracts.view',
                'parts.view', 'parts.issue', 'stock-movements.view', 'purchase-requests.view', 'purchase-requests.create',
                'manuals.view',
            ],
        ],
    ];

    /** The role of customer accounts (users with customer_id); the only role they may have. */
    public const CUSTOMER_ROLE = 'customer_it';

    /** The company's admin role: always every permission over the whole company. */
    public const ADMIN_ROLE = 'admin_company';

    /**
     * Roles seeded into every customer tenant (permissions.json). '*' = every permission except
     * platform.*, scope all. Otherwise permission => scope.
     *
     * @var array<string, array{label: string, grants: array<string, string>|string, external?: bool}>
     */
    public const DEFAULT_ROLES = [
        self::ADMIN_ROLE => [
            'label' => 'ผู้ดูแลระบบบริษัท',
            'grants' => '*',
        ],
        'helpdesk' => [
            'label' => 'เจ้าหน้าที่ Helpdesk',
            'grants' => [
                'dashboard.view' => 'all',
                'tickets.view' => 'all', 'tickets.create' => 'all', 'tickets.update' => 'all', 'tickets.assign' => 'all',
                'tickets.close' => 'all', 'tickets.export' => 'all',
                'problems.view' => 'all', 'problems.create' => 'all', 'problems.update' => 'all',
                'changes.view' => 'all', 'changes.create' => 'all', 'changes.update' => 'all',
                'pm-visits.view' => 'all', 'pm-visits.create' => 'all', 'pm-visits.update' => 'all', 'pm-visits.review' => 'all',
                'pm-plans.view' => 'all', 'pm-plans.create' => 'all', 'pm-plans.update' => 'all',
                'pm-checklists.view' => 'all',
                'pm-reports.view' => 'all', 'pm-reports.share' => 'all',
                'ip-check.view' => 'all', 'ip-check.run' => 'all', 'ip-check.manage' => 'all',
                'assets.view' => 'all', 'assets.create' => 'all', 'assets.update' => 'all', 'assets.export' => 'all', 'assets.move' => 'all',
                'asset-checkouts.view' => 'all', 'asset-checkouts.create' => 'all', 'asset-checkouts.fulfill' => 'all', 'asset-checkouts.return' => 'all',
                'asset-categories.view' => 'all',
                'labels.view' => 'all', 'labels.print' => 'all',
                'customers.view' => 'all', 'customers.create' => 'all', 'customers.update' => 'all',
                'contracts.view' => 'all',
                'parts.view' => 'all', 'parts.create' => 'all', 'parts.update' => 'all', 'parts.issue' => 'all',
                'purchase-requests.view' => 'all', 'purchase-requests.create' => 'all', 'purchase-requests.update' => 'all',
                'stock-movements.view' => 'all', 'stock-movements.create' => 'all',
                'reports.view' => 'all',
                'summary-projects.view' => 'all',
                'surveys.view' => 'all',
                'holidays.view' => 'all',
                'manuals.view' => 'all',
                'room-access.view' => 'all', 'room-access.request' => 'all', 'room-access.approve' => 'all', 'room-access.view-id' => 'all',
                'field-technicians.view' => 'all', 'field-technicians.manage' => 'all',
            ],
        ],
        'technician' => [
            'label' => 'ช่างเทคนิค',
            'grants' => [
                'dashboard.view' => 'own',
                'tickets.view' => 'project', 'tickets.create' => 'own', 'tickets.update' => 'own',
                // Every known error, for its workaround.
                'problems.view' => 'all', 'problems.create' => 'own', 'problems.update' => 'own',
                'changes.view' => 'all', 'changes.create' => 'own', 'changes.update' => 'own',
                'pm-visits.view' => 'project', 'pm-visits.update' => 'own', 'pm-visits.complete' => 'own',
                'pm-plans.view' => 'branch',
                'pm-checklists.view' => 'all',
                'ip-check.view' => 'all', 'ip-check.run' => 'all',
                'assets.view' => 'branch', 'assets.move' => 'branch',
                'asset-checkouts.view' => 'project', 'asset-checkouts.request' => 'project', 'asset-checkouts.return' => 'own',
                'labels.view' => 'all', 'labels.print' => 'all',
                'customers.view' => 'project',
                'contracts.view' => 'project',
                'parts.view' => 'all', 'parts.issue' => 'own',
                'purchase-requests.view' => 'project', 'purchase-requests.create' => 'project',
                'stock-movements.view' => 'own',
                'summary-people.view' => 'own',
                'surveys.view' => 'own',
                'manuals.view' => 'all',
                'room-access.view' => 'project', 'room-access.request' => 'project',
            ],
        ],
        // Buys what was asked for: orders, takes deliveries, registers them as assets or parts
        // and hands them out. Deciding on purchase requests stays with whoever holds purchase-requests.approve.
        'purchasing' => [
            'label' => 'ฝ่ายจัดซื้อ',
            'grants' => [
                'dashboard.view' => 'all',
                'purchase-requests.view' => 'all', 'purchase-requests.create' => 'all', 'purchase-requests.update' => 'own',
                'purchase-requests.receive' => 'all',
                // Fixes and removes what it registered (or anyone did); every change is in the activity log.
                'assets.view' => 'all', 'assets.create' => 'all', 'assets.update' => 'all', 'assets.delete' => 'all',
                'asset-categories.view' => 'all',
                // Decides on issue/loan requests too: whoever approves one hands it out (MyWork).
                'asset-checkouts.view' => 'all', 'asset-checkouts.create' => 'all', 'asset-checkouts.approve' => 'all', 'asset-checkouts.fulfill' => 'all',
                'parts.view' => 'all', 'parts.create' => 'all', 'parts.update' => 'all',
                'stock-movements.view' => 'all', 'stock-movements.create' => 'all',
                'contracts.view' => 'all',
                'manuals.view' => 'all',
            ],
        ],
        'user' => [
            'label' => 'ผู้ใช้งานทั่วไป',
            'grants' => [
                'dashboard.view' => 'own',
                'tickets.view' => 'own', 'tickets.create' => 'own',
                'assets.view' => 'own',
                'asset-checkouts.view' => 'own', 'asset-checkouts.request' => 'own',
                'manuals.view' => 'all',
            ],
        ],
        // Staff of a customer: only ever see records of their own customer.
        self::CUSTOMER_ROLE => [
            'label' => 'เจ้าหน้าที่ไอทีของลูกค้า',
            'external' => true,
            'grants' => [
                'dashboard.view' => 'customer',
                'tickets.view' => 'customer', 'tickets.create' => 'customer',
                // Not in permissions.json: confirming a repair is done, kept from before.
                'tickets.approve' => 'customer',
                'pm-visits.view' => 'customer', 'pm-plans.view' => 'customer', 'pm-reports.view' => 'customer',
                'assets.view' => 'customer',
                'contracts.view' => 'customer',
                'reports.view' => 'customer',
                'summary-projects.view' => 'customer',
                'surveys.view' => 'customer', 'surveys.respond' => 'customer',
            ],
        ],
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $names = [];
        foreach (self::PERMISSIONS as $resource => $actions) {
            foreach ($actions as $action) {
                $names[] = "{$resource}.{$action}";
            }
        }

        return $names;
    }

    /**
     * Permissions a customer tenant may grant (everything except platform.*).
     *
     * @return list<string>
     */
    public static function tenantPermissions(): array
    {
        return array_values(array_filter(self::all(), fn ($name) => ! str_starts_with($name, 'platform.')));
    }

    /**
     * The default grants of a company role: permission => scope.
     *
     * @return array<string, string>
     */
    public static function grantsFor(string $role): array
    {
        $grants = self::DEFAULT_ROLES[$role]['grants'];

        return $grants === '*' ? array_fill_keys(self::tenantPermissions(), self::SCOPE_ALL) : $grants;
    }

    /**
     * @return list<string>
     */
    public static function permissionsFor(string $role): array
    {
        return array_keys(self::grantsFor($role));
    }

    /**
     * @return list<string>
     */
    public static function platformPermissionsFor(string $role): array
    {
        $permissions = self::PLATFORM_ROLES[$role]['permissions'];

        return $permissions === '*' ? self::all() : $permissions;
    }
}
