<?php

use App\Modules\Asset\Actions\SaveAsset;
use App\Modules\Asset\Models\Asset;
use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Contract\Actions\SaveContract;
use App\Modules\Contract\Models\Contract;
use App\Modules\Contract\Models\Customer;
use App\Modules\Identity\Actions\SyncRoleGrants;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\PermissionCatalog;
use App\Modules\Inventory\Actions\IssuePartToTicket;
use App\Modules\Inventory\Actions\ReceivePartUnits;
use App\Modules\Inventory\Actions\RecordStockMovement;
use App\Modules\Inventory\Actions\SavePart;
use App\Modules\Inventory\Models\Part;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Maintenance\Actions\SavePmPlan;
use App\Modules\Maintenance\Actions\SchedulePmVisits;
use App\Modules\Maintenance\Actions\SyncTemplateAssignments;
use App\Modules\Maintenance\Models\PmChecklist;
use App\Modules\Maintenance\Models\PmInstrument;
use App\Modules\Maintenance\Models\PmPlan;
use App\Modules\Service\Actions\CheckTicketWarranty;
use App\Modules\Service\Actions\OpenTicket;
use App\Modules\Service\Actions\SaveRepairReport;
use App\Modules\Service\Models\Ticket;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function createTenant(string $slug): Tenant
{
    return Tenant::create(['name' => ucfirst($slug), 'slug' => $slug, 'subdomain' => $slug]);
}

/**
 * Run a callback inside a tenant, then restore the previous tenant context.
 */
function asTenant(Tenant $tenant, callable $callback): mixed
{
    return app(TenantContext::class)->run($tenant, $callback);
}

/**
 * A paper job sheet (PDF) for an issue/loan request with no ticket: a request is sent with one or
 * the other (SubmitCheckoutRequest).
 */
function workOrderFile(): UploadedFile
{
    return UploadedFile::fake()->createWithContent('job-sheet.pdf', '%PDF-1.4
1 0 obj << /Type /Catalog >> endobj
trailer << /Root 1 0 R >>
%%EOF
');
}

/**
 * A user with one role, created in $tenant (default: the current tenant).
 */
function userWithRole(string $role, array $attributes = [], ?Tenant $tenant = null): User
{
    $create = fn () => User::factory()->withRole($role)->create($attributes);

    return $tenant ? asTenant($tenant, $create) : $create();
}

/**
 * Sets the scope of every grant of a role of the current tenant (or only of $permissions).
 */
function setRoleScope(string $role, string $scope, ?array $permissions = null): void
{
    $sync = app(SyncRoleGrants::class);
    $model = Role::findByName($role);
    $grants = $sync->grantsOf($model);
    foreach ($grants as $name => $current) {
        if ($permissions === null || in_array($name, $permissions, true)) {
            $grants[$name] = $scope;
        }
    }
    $sync->handle($model, $grants);
}

/**
 * Lets a role of the current tenant reach every branch (scope "all" on all its grants), as a
 * company does for its head-office dispatchers.
 */
function allowAllBranches(string $role): void
{
    setRoleScope($role, PermissionCatalog::SCOPE_ALL);
}

/**
 * Gives a role of the current tenant permissions (scope all unless said), on top of what it has.
 */
function grantTo(string $role, array $permissions, string $scope = PermissionCatalog::SCOPE_ALL): void
{
    $sync = app(SyncRoleGrants::class);
    $model = Role::findByName($role);
    $sync->handle($model, [...$sync->grantsOf($model), ...array_fill_keys($permissions, $scope)]);
}

/**
 * A superadmin: a user with the "superadmin" role in the platform tenant.
 */
function createSuperadmin(array $attributes = []): User
{
    $platform = Tenant::create(['name' => 'Platform', 'slug' => 'platform', 'subdomain' => 'admin', 'is_platform' => true]);

    return userWithRole(PermissionCatalog::SUPERADMIN, $attributes, $platform);
}

/**
 * An asset category in the current tenant.
 */
function createAssetCategory(array $attributes = []): AssetCategory
{
    static $n = 0;

    return AssetCategory::create($attributes + ['name' => 'Category '.++$n, 'code_prefix' => 'PC']);
}

/**
 * An asset in the current tenant, saved through SaveAsset (so it gets a generated code).
 */
function createAsset(AssetCategory $category, array $attributes = []): Asset
{
    return app(SaveAsset::class)->handle(null, $attributes + [
        'category_id' => $category->id,
        'name' => 'Asset',
        'status' => Asset::STATUS_IN_USE,
    ]);
}

/**
 * Many assets of one category at once, inserted directly (for load tests: SaveAsset takes a few
 * queries each), in the current tenant. Codes are "{prefix}-L0001"…; $attributes go on every row.
 *
 * @return list<int> their ids, in code order
 */
function seedPmAssets(AssetCategory $category, int $count, string $prefix, array $attributes = []): array
{
    $tenantId = app(TenantContext::class)->tenant()->id;
    $now = now();
    $rows = [];
    for ($i = 1; $i <= $count; $i++) {
        $rows[] = $attributes + [
            'tenant_id' => $tenantId,
            'ulid' => (string) Str::ulid(),
            'category_id' => $category->id,
            'asset_code' => sprintf('%s-L%04d', $prefix, $i),
            'name' => sprintf('%s %d', $prefix, $i),
            'status' => Asset::STATUS_IN_USE,
            'specs' => '{}',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    foreach (array_chunk($rows, 200) as $chunk) {
        Asset::query()->insert($chunk);
    }

    return Asset::query()->where('category_id', $category->id)->where('asset_code', 'like', $prefix.'-L%')->orderBy('asset_code')->pluck('id')->all();
}

/**
 * A PM plan (SavePmPlan) with the work orders of all its rounds not ended yet made at once, as if
 * the daily run had reached them all (only the near ones are made on saving).
 */
function pmPlanWithAllRounds(array $data): PmPlan
{
    $plan = app(SavePmPlan::class)->handle(null, $data);
    app(SchedulePmVisits::class)->handle($plan, 3650);

    return $plan;
}

/**
 * A published PM template (pm_checklists row) in the current tenant, tied to its
 * asset_category_id (none = the default template). Items are stored as given.
 */
function createPmTemplate(array $attributes = []): PmChecklist
{
    static $n = 0;
    $n++;

    $template = PmChecklist::create($attributes + ['code' => "T{$n}", 'name' => "Template {$n}", 'items' => []]);
    app(SyncTemplateAssignments::class)->handle($template->code, [['asset_category_id' => $template->asset_category_id]]);

    return $template;
}

/**
 * A measuring instrument (PM) in the current tenant.
 */
function createPmInstrument(array $attributes = []): PmInstrument
{
    static $n = 0;
    $n++;

    return PmInstrument::create($attributes + ['name' => "Meter {$n}", 'serial_no' => "SN-{$n}"]);
}

/**
 * A customer (Contract module) in the current tenant.
 */
function createCustomer(array $attributes = []): Customer
{
    static $n = 0;
    $n++;

    return Customer::create($attributes + ['code' => "C{$n}", 'name' => "Customer {$n}"]);
}

/**
 * An active contract that runs from a month ago to 11 months from now.
 */
function createContract(Customer $customer, array $attributes = []): Contract
{
    static $n = 0;
    $n++;

    return app(SaveContract::class)->handle(null, $attributes + [
        'customer_id' => $customer->id,
        'contract_no' => "MA-{$n}",
        'title' => "Contract {$n}",
        'status' => Contract::STATUS_ACTIVE,
        'starts_on' => now()->subMonth()->toDateString(),
        'ends_on' => now()->addMonths(11)->toDateString(),
        'service_window' => '8x5',
        'notify_days_before' => 60,
    ]);
}

/**
 * A part (Inventory module) in the current tenant, with $stock pieces received into stock.
 */
function createPart(array $attributes = [], int $stock = 0): Part
{
    static $n = 0;
    $n++;

    $part = app(SavePart::class)->handle(null, $attributes + ['code' => "P{$n}", 'name' => "Part {$n}", 'unit' => 'pcs']);
    if ($stock > 0) {
        app(RecordStockMovement::class)->handle($part, StockMovement::TYPE_RECEIVE, $stock, null);
    }

    return $part;
}

/**
 * A part followed by serial number (Inventory module), with one piece in stock per serial.
 *
 * @param  list<string>  $serials
 */
function createTrackedPart(array $attributes = [], array $serials = []): Part
{
    $part = createPart($attributes + ['track_serial' => true]);
    if ($serials !== []) {
        app(ReceivePartUnits::class)->handle($part, $serials, null);
    }

    return $part->fresh();
}

/**
 * A ticket opened by $actor through OpenTicket (number, SLA and due times as in the app).
 * Its warranty is already checked (work cannot start before that) unless $warrantyChecked is false,
 * and its repair report is filled in (the job cannot be done before that) unless $reportFilled is false,
 * and the customer has approved a part change (parts for a job they pay for wait for that) unless
 * $partsApproved is false.
 */
function openTicket(User $actor, array $attributes = [], bool $warrantyChecked = true, bool $reportFilled = true, bool $partsApproved = true): Ticket
{
    $ticket = app(OpenTicket::class)->handle($actor, $attributes + [
        'title' => 'Printer does not print',
        'priority' => 'medium',
        'source' => 'phone',
    ]);

    if ($reportFilled) {
        app(SaveRepairReport::class)->handle($ticket, $actor, ['cause' => 'Worn part', 'extra_cost' => null, 'approver_name' => 'Customer IT']);
    }
    if ($partsApproved) {
        approvePartsChange($ticket);
    }

    return $warrantyChecked ? checkWarranty($ticket, $actor) : $ticket;
}

/**
 * The customer's signed approval of a part change on $ticket (as ApprovePartsChange keeps it).
 */
function approvePartsChange(Ticket $ticket, string $parts = 'Worn part'): Ticket
{
    $ticket->addMediaFromString(base64_decode(substr(signaturePng(), strlen('data:image/png;base64,'))))
        ->usingFileName('parts-approval.png')
        ->withCustomProperties(['parts' => $parts, 'reason' => null, 'signer' => 'Customer IT', 'signed_at' => now()->toIso8601String(), 'technician' => null, 'by' => null])
        ->toMediaCollection(Ticket::PARTS_APPROVAL);

    return $ticket;
}

/**
 * Records the device's warranty on $ticket through CheckTicketWarranty, so work on it can start.
 */
function checkWarranty(Ticket $ticket, User $actor, string $status = 'out_of_warranty'): Ticket
{
    return app(CheckTicketWarranty::class)->handle($ticket, $actor, $status, null);
}

/**
 * Takes $qty of $part out of stock for $ticket, as handing out an issue request for the job does
 * (IssuePartToTicket; old records were also taken straight from the ticket page).
 *
 * @param  list<int>  $unitIds
 */
function issueToTicket(Ticket $ticket, Part $part, int $qty, User $actor, string $type = StockMovement::TYPE_ISSUE, array $unitIds = []): StockMovement
{
    return app(IssuePartToTicket::class)->handle($ticket->id, $part->id, $qty, $actor, null, $type, $unitIds, ['asset_id' => $ticket->asset_id]);
}

/**
 * A signature as the signature pad sends it: a 1×1 PNG data URL.
 */
function signaturePng(): string
{
    return 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';
}

/**
 * An uploaded .xlsx file with these rows (first row = headings). Here, where every test file sees
 * it: a parallel run does not load the other test files.
 */
function xlsxUpload(array $rows): UploadedFile
{
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray($rows, null, 'A1', true);
    $path = tempnam(sys_get_temp_dir(), 'assets').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return new UploadedFile($path, 'assets.xlsx', null, null, true);
}
