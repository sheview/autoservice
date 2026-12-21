<?php

namespace App\Modules\Asset\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Actions\AssetHeldQuantities;
use App\Modules\Asset\Actions\AssetHolders;
use App\Modules\Asset\Actions\AssetStats;
use App\Modules\Asset\Actions\AssetSuggestions;
use App\Modules\Asset\Actions\ConfirmAssetReview;
use App\Modules\Asset\Actions\CreateAsset;
use App\Modules\Asset\Actions\DeleteAsset;
use App\Modules\Asset\Actions\DeleteAssets;
use App\Modules\Asset\Actions\FindDuplicateAssets;
use App\Modules\Asset\Actions\FindSimilarAssets;
use App\Modules\Asset\Actions\IpOfAsset;
use App\Modules\Asset\Actions\ItemRequestLines;
use App\Modules\Asset\Actions\MoveAsset;
use App\Modules\Asset\Actions\SameModelAssets;
use App\Modules\Asset\Actions\SaveAsset;
use App\Modules\Asset\Actions\SearchAssets;
use App\Modules\Asset\Actions\StorageLocationOptions;
use App\Modules\Asset\Exports\AssetsExport;
use App\Modules\Asset\Http\Requests\AssetRequest;
use App\Modules\Asset\Models\Asset;
use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Contract\Actions\AddAssetToContracts;
use App\Modules\Contract\Actions\ContractNumbersByAsset;
use App\Modules\Contract\Actions\ContractsForAsset;
use App\Modules\Contract\Actions\EditableContracts;
use App\Modules\Contract\Actions\ListCustomers;
use App\Modules\Document\Actions\AddAttachments;
use App\Modules\Document\Support\Attachments;
use App\Modules\Document\Support\PhotoSlots;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\DataScope;
use App\Modules\Identity\Support\PermissionCatalog;
use App\Modules\Inventory\Actions\AssetPartHistory;
use App\Modules\Inventory\Actions\PurchaseRequestDetails;
use App\Modules\Maintenance\Actions\PmHistoryForAsset;
use App\Modules\Platform\CrossTenant\StockCompanies;
use App\Modules\Platform\Support\Modules;
use App\Modules\Platform\Support\Money;
use App\Modules\Service\Actions\RemovedPartsOfAsset;
use App\Modules\Service\Actions\TicketLabels;
use App\Modules\Service\Actions\TicketsForAsset;
use App\Modules\Tenancy\Models\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AssetController extends Controller
{
    public function __construct(
        private Modules $modules,
        private ListCustomers $listCustomers,
        private AssetSuggestions $suggestions,
    ) {}

    public function index(Request $request, SearchAssets $search, AssetHeldQuantities $heldQuantities, AssetHolders $holders, AssetStats $stats): Response
    {
        Gate::authorize('viewAny', Asset::class);

        $filters = SearchAssets::filtersFrom($request);
        $user = $request->user();
        $customerNames = collect($this->customers(withTrashed: true))->pluck('name', 'id');

        $assets = $search->handle($user, $filters)
            ->with(['category:id,name'])
            ->paginate(50)
            ->withQueryString();
        $assets->getCollection()->load('media');
        // Held by request lines asked for, approved or out; the rest of each asset is available.
        $held = $heldQuantities->handle($assets->getCollection()->modelKeys());
        // Who has it now (handed out on a loan/issue form and not back).
        $holdersOf = $holders->handle($assets->getCollection()->modelKeys());

        $assets = $assets
            ->through(fn (Asset $asset) => [
                'quantity' => $asset->quantity,
                'available' => max(0, $asset->quantity - ($held[$asset->id] ?? 0)),
                'unit' => $asset->unit,
                'ulid' => $asset->ulid,
                'asset_code' => $asset->asset_code,
                'name' => $asset->name,
                'brand_model' => trim("{$asset->brand} {$asset->model}") ?: null,
                'serial_number' => $asset->serial_number,
                'property_no' => $asset->property_no,
                'category' => $asset->category?->name,
                'location' => $asset->location,
                'floor' => $asset->floor,
                'room' => $asset->room,
                'customer' => $customerNames[$asset->customer_id] ?? null,
                'used_by' => $asset->used_by,
                'department' => $asset->department,
                'holders' => $holdersOf[$asset->id] ?? [],
                'status' => $asset->status,
                'warranty_expires_at' => $asset->warranty_expires_at?->toDateString(),
                'needs_review' => $asset->needs_review,
                'photo' => PhotoSlots::thumbnail($asset, fn (int $slot) => route('asset.assets.photos.show', [$asset, $slot])),
            ]);

        return Inertia::render('Asset/Assets/Index', [
            'assets' => $assets,
            'filters' => $filters,
            'branches' => $this->branchOptions($user, 'assets.view'),
            'customers' => $this->customers(),
            'categories' => AssetCategory::orderBy('name')->get(['id', 'name', 'asset_type']),
            'locations' => app(StorageLocationOptions::class)->handle($filters['storage_location_id']),
            'assetTypes' => AssetCategory::ASSET_TYPES,
            'statuses' => Asset::STATUSES,
            'expiringDays' => SearchAssets::EXPIRING_DAYS,
            'stats' => $stats->handle($user),
            'can' => [
                'create' => $user->can('create', Asset::class),
                'import' => $user->can('import', Asset::class),
                'export' => $user->can('export', Asset::class),
                'bulkDelete' => $user->can('bulkDelete', Asset::class),
                // Categories and storage locations (Settings), the lists of the drop-downs.
                'lists' => $user->can('viewAny', AssetCategory::class),
            ],
        ]);
    }

    /**
     * ?from={ulid}: start from a copy of that asset (same model), with no code, serial or
     * equipment number, to add more devices of that model.
     * ?purchase_request={ulid}: register what a received purchase request brought (Inventory
     * module): its name, price and date, one row per unit bought.
     * ?company={ulid}: for the stock of another company of the group (StockCompanies): its lists.
     */
    public function create(Request $request, PurchaseRequestDetails $purchaseRequestDetails, StockCompanies $stock): Response
    {
        Gate::authorize('create', Asset::class);

        $user = $request->user();
        $companies = $stock->options($user, 'asset');
        $target = $stock->target($user, $request->query('company'), 'asset');
        if ($target !== null) {
            return Inertia::render('Asset/Assets/Form', [
                ...$stock->run($user, $target, fn () => $this->otherCompanyFormProps()),
                'companies' => $companies,
                'company' => $target->ulid,
            ]);
        }

        $from = $request->filled('from') ? Asset::where('ulid', $request->string('from'))->first() : null;
        if ($from !== null && ! $request->user()->can('view', $from)) {
            $from = null;
        }

        $purchase = $request->filled('purchase_request') && $this->modules->enabled('inventory')
            ? $purchaseRequestDetails->handle($request->string('purchase_request')->value(), $request->user())
            : null;

        return Inertia::render('Asset/Assets/Form', [
            ...$this->formProps($request->user(), null),
            'copy' => match (true) {
                $from !== null => [
                    ...collect($this->assetForm($from))->except(['ulid', 'asset_code', 'serials', 'property_no'])->all(),
                    'asset_code' => $from->asset_code,
                ],
                $purchase !== null => [
                    'name' => $purchase['item_name'],
                    'status' => Asset::STATUS_SPARE,
                    'purchased_at' => $purchase['received_on'],
                    'purchase_price' => $purchase['unit_price'],
                    'quantity' => $purchase['quantity'],
                    'notes' => __('asset.assets.from_purchase', ['no' => $purchase['pr_no'], 'name' => $purchase['requested_by_name'] ?? '-']),
                ],
                default => null,
            },
            'purchase' => $purchase ? ['pr_no' => $purchase['pr_no'], 'quantity' => $purchase['quantity']] : null,
            // Whose stock it goes into, when the user may pick another company of the group.
            'companies' => $companies,
            'company' => $companies === [] ? null : collect($companies)->firstWhere('current', true)['ulid'],
        ]);
    }

    public function store(AssetRequest $request, CreateAsset $createAsset, AddAssetToContracts $addToContracts, StockCompanies $stock): RedirectResponse
    {
        // Into another company's stock: made there, as its own; its page is that company's, so back to the list.
        if (($target = $request->stockCompany()) !== null) {
            $asset = $stock->run($request->user(), $target, fn () => $createAsset->handle(
                $request->assetData(),
                $request->serials(),
                $request->attachments(),
                null,
                $request->user(),
            ));

            return redirect()->route('asset.assets.index')
                ->with('success', __('asset.assets.created_for', ['code' => $asset->asset_code, 'company' => $target->name]));
        }

        $asset = DB::transaction(function () use ($request, $createAsset, $addToContracts) {
            $asset = $createAsset->handle(
                $request->assetData(),
                $request->serials(),
                $request->attachments(),
                $request->handedOut(),
                $request->user(),
            );
            $addToContracts->handle($asset->id, $request->contractIds());

            return $asset;
        });

        return redirect()->route('asset.assets.show', $asset)->with('success', __('asset.assets.created', ['code' => $asset->asset_code]));
    }

    /**
     * Parts put into the device and taken out of it on its jobs, newest first: pieces by serial
     * (Inventory module) and the pieces technicians noted as removed (Service module).
     *
     * @return list<array<string, mixed>>
     */
    private function partHistory(Asset $asset): array
    {
        $rows = [
            ...($this->modules->enabled('inventory') ? app(AssetPartHistory::class)->handle($asset->id) : []),
            ...app(RemovedPartsOfAsset::class)->handle($asset->id),
        ];
        $tickets = app(TicketLabels::class)->handle(array_column($rows, 'ticket_id'));
        usort($rows, fn (array $a, array $b) => strcmp($b['at'], $a['at']));

        return array_map(fn (array $row) => $row + ['ticket' => $tickets[$row['ticket_id']] ?? null], $rows);
    }

    public function show(
        Request $request,
        Asset $asset,
        ContractsForAsset $contractsForAsset,
        TicketsForAsset $ticketsForAsset,
        IpOfAsset $ipOfAsset,
        PmHistoryForAsset $pmHistoryForAsset,
        SameModelAssets $sameModelAssets,
        ItemRequestLines $requestLines,
        AssetHeldQuantities $heldQuantities,
    ): Response {
        Gate::authorize('view', $asset);

        $asset->load(['category', 'branch:id,name', 'serials']);
        $user = $request->user();
        $contracts = $this->modules->enabled('contract') && $user->can('contracts.view') ? $contractsForAsset->handle($asset->id) : null;
        $serviceOn = $this->modules->enabled('service');
        $available = max(0, (int) $asset->quantity - ($heldQuantities->handle([$asset->id])[$asset->id] ?? 0));

        // Its address in IP management, to open from the page.
        $ip = $asset->ip_address && $user->can('ip-check.view') && $user->customer_id === null ? $ipOfAsset->handle($asset->id) : null;

        return Inertia::render('Asset/Assets/Show', [
            'ipPage' => $ip ? route('asset.ip-check.ips.show', ['subnet' => (int) explode(':', $ip['key'])[0], 'ip' => $ip['ip']]) : null,
            'asset' => [
                ...$asset->only([
                    'id', 'ulid', 'asset_code', 'name', 'brand', 'model', 'subtype', 'serial_number', 'quantity', 'unit', 'property_no', 'status',
                    'location', 'ip_address', 'mac_address', 'used_by', 'department', 'notes', 'needs_review', 'added_note',
                ]),
                'serials' => $asset->serials->pluck('serial_number'),
                'available' => $available,
                'category' => $asset->category?->name,
                'storage_location' => $asset->storage_location_id
                    ? app(StorageLocationOptions::class)->names([$asset->storage_location_id])[$asset->storage_location_id] ?? null
                    : null,
                'branch' => $asset->branch?->name,
                'customer' => collect($this->customers(withTrashed: true))->firstWhere('id', $asset->customer_id)['name'] ?? null,
                'purchased_at' => $asset->purchased_at?->toDateString(),
                'purchase_price' => Money::toBaht($asset->purchase_price),
                'warranty_expires_at' => $asset->warranty_expires_at?->toDateString(),
                'specs' => collect($asset->category?->spec_fields ?? [])
                    ->map(fn (array $field) => ['label' => $field['label'], 'value' => $asset->specs[$field['key']] ?? null])
                    ->values(),
            ],
            // Every device of the same category, brand and model (this one included).
            'sameModel' => $sameModelAssets->handle($user, $asset),
            'checkouts' => $this->checkouts($user, $asset, $requestLines, $available),
            'photos' => PhotoSlots::list($asset, fn (int $slot) => route('asset.assets.photos.show', [$asset, $slot])),
            'attachments' => Attachments::list($asset, $asset->attachmentCollection(), fn (int $id) => route('asset.assets.attachments.show', [$asset, $id])),
            // null = the user cannot see contracts here (module off or no contracts.view)
            'contracts' => $contracts,
            // null = the user cannot put it into or take it out of contracts here
            'contractEdit' => $contracts !== null && $asset->customer_id !== null ? $this->contractEdit($user, $asset, $contracts) : null,
            // null = the user cannot see tickets here (module off or no tickets.view)
            'tickets' => $serviceOn && $user->can('tickets.view') ? $ticketsForAsset->handle($asset->id) : null,
            // null = the user cannot see PM rounds here (module off or no pm-visits.view)
            'partHistory' => $serviceOn && $user->can('tickets.view') && $user->customer_id === null ? $this->partHistory($asset) : null,
            'pmHistory' => $this->modules->enabled('maintenance') && $user->can('pm-visits.view') ? $pmHistoryForAsset->handle($asset->id) : null,
            'history' => $asset->activities()->latest('id')->limit(20)->get()->map(fn ($log) => [
                'id' => $log->id,
                'event' => $log->event,
                'actor' => $log->properties['actor']['name'] ?? null,
                'changed' => array_keys($log->properties['attributes'] ?? []),
                'at' => $log->created_at->toIso8601String(),
            ]),
            'can' => [
                'create' => $user->can('create', Asset::class),
                'update' => $user->can('update', $asset),
                'delete' => $user->can('delete', $asset),
                'openTicket' => $serviceOn && $user->can('tickets.create'),
                'printLabel' => $this->modules->enabled('labeling') && $user->can('labels.print'),
            ],
        ]);
    }

    /**
     * Contracts of the asset's customer it may be put into (running, not in yet) and those it may
     * be taken out of: the ones the user may change (EditableContracts), as on the contract page.
     *
     * @param  list<array{id: int}>  $contracts  the contracts it is in
     * @return array{joinable: list<array<string, mixed>>, removable: list<int>}|null
     */
    private function contractEdit(User $user, Asset $asset, array $contracts): ?array
    {
        $editable = app(EditableContracts::class);
        $customerId = (int) $asset->customer_id;
        $in = array_column($contracts, 'id');
        $removable = array_values(array_intersect($in, array_column($editable->handle($user, [$customerId], runningOnly: false)[$customerId] ?? [], 'id')));
        $joinable = array_values(array_filter($editable->handle($user, [$customerId])[$customerId] ?? [], fn (array $c) => ! in_array($c['id'], $in, true)));

        return $user->can('contracts.update') && $user->can('assets.view') ? ['joinable' => $joinable, 'removable' => $removable] : null;
    }

    public function edit(Request $request, Asset $asset): Response
    {
        Gate::authorize('update', $asset);

        return Inertia::render('Asset/Assets/Form', $this->formProps($request->user(), $asset));
    }

    public function update(AssetRequest $request, Asset $asset, SaveAsset $saveAsset, AddAttachments $addAttachments): RedirectResponse
    {
        $saveAsset->handle($asset, $request->assetData(), $request->serials());
        $addAttachments->handle($asset, $request->attachments());

        return redirect()->route('asset.assets.show', $asset)->with('success', __('asset.assets.updated'));
    }

    public function destroy(Asset $asset, DeleteAsset $deleteAsset): RedirectResponse
    {
        Gate::authorize('delete', $asset);

        $deleteAsset->handle($asset);

        return redirect()->route('asset.assets.index')->with('success', __('asset.assets.deleted', ['code' => $asset->asset_code]));
    }

    /** The assets ticked on the list (admin only), back to the list as it was. */
    public function bulkDestroy(Request $request, DeleteAssets $deleteAssets): RedirectResponse
    {
        Gate::authorize('bulkDelete', Asset::class);
        $data = $request->validate([
            'assets' => ['required', 'array', 'max:500'],
            'assets.*' => ['string', 'max:26'],
        ]);

        $deleted = $deleteAssets->handle(array_values($data['assets']), $request->user());

        return back()->with('success', __('asset.assets.bulk_deleted', ['count' => count($deleted)]));
    }

    /**
     * Assets the one on the form would repeat (FindDuplicateAssets), for the form to show while
     * typing: ?except = the asset edited (then only the blocking checks, as when saving).
     */
    public function duplicates(Request $request, FindDuplicateAssets $find, FindSimilarAssets $similar): JsonResponse
    {
        abort_unless($request->user()->can('create', Asset::class) || $request->user()->can('assets.update'), 403);

        $except = $request->filled('except') ? Asset::where('ulid', $request->string('except'))->value('id') : null;
        $duplicates = $find->handle($request->only(['property_no', 'ip_address', 'mac_address', 'name', 'brand', 'model', 'customer_id']), $except, $except === null, $request->user());
        // Then those that may be the same device (?serials[]=), a hint only.
        $shown = Asset::query()->whereIn('ulid', array_column($duplicates, 'ulid'))->pluck('id')->all();
        $duplicates = [...$duplicates, ...$similar->handle(
            [...$request->only(['name', 'brand', 'model', 'customer_id']), 'serials' => (array) $request->input('serials', [])],
            array_values(array_filter([$except, ...$shown])),
            $request->user(),
        )];

        return response()->json(array_map(fn (array $asset) => [
            ...$asset,
            'url' => $asset['viewable'] ? route('asset.assets.show', $asset['ulid']) : null,
            'copy_url' => $asset['viewable'] ? route('asset.assets.create', ['from' => $asset['ulid']]) : null,
        ], $duplicates));
    }

    /**
     * The assets of the list (same filters) as Excel.
     */
    public function export(Request $request, SearchAssets $search): BinaryFileResponse
    {
        Gate::authorize('export', Asset::class);

        $query = $search->handle($request->user(), SearchAssets::filtersFrom($request));

        $contractNos = $this->modules->enabled('contract') ? app(ContractNumbersByAsset::class)->handle($request->user()) : [];

        return Excel::download($this->sheet($query, $contractNos), 'assets-'.now()->format('Ymd-His').'.xlsx');
    }

    /**
     * An empty sheet with the import headings.
     */
    public function template(): BinaryFileResponse
    {
        Gate::authorize('import', Asset::class);

        return Excel::download($this->sheet(Asset::query()->whereRaw('false')), 'asset-import-template.xlsx');
    }

    private function sheet($query, array $contractNos = []): AssetsExport
    {
        // Spec fields of every category (key => label), one Excel column each.
        $specFields = AssetCategory::orderBy('name')->get(['spec_fields'])
            ->flatMap(fn (AssetCategory $category) => $category->spec_fields)
            ->unique('key')
            ->mapWithKeys(fn (array $field) => [$field['key'] => $field['label']])
            ->all();

        $customerCodes = collect($this->customers(withTrashed: true))->pluck('code', 'id')->all();

        return new AssetsExport($query, $specFields, $customerCodes, $contractNos);
    }

    private function formProps(User $user, ?Asset $asset): array
    {
        return [
            'asset' => $asset ? $this->assetForm($asset) : null,
            'attachments' => $asset
                ? Attachments::list($asset, $asset->attachmentCollection(), fn (int $id) => route('asset.assets.attachments.show', [$asset, $id]))
                : [],
            'copy' => null,
            'purchase' => null,
            'maxSerials' => AssetRequest::MAX_SERIALS,
            'categories' => AssetCategory::orderBy('name')->get(['id', 'name', 'code_prefix', 'requires_serial', 'spec_fields']),
            'locations' => app(StorageLocationOptions::class)->handle($asset?->storage_location_id),
            'branches' => $this->branchOptions($user, $asset ? 'assets.update' : 'assets.create'),
            'customers' => $this->customers(),
            'statuses' => Asset::STATUSES,
            // Creating only: the asset is already out with someone.
            'handedOutStatuses' => $asset ? [] : array_keys(AssetRequest::HANDED_OUT),
            // Creating only: running contracts of each customer the user may put the new asset into.
            'customerContracts' => $asset || ! $this->modules->enabled('contract')
                ? (object) []
                : (object) app(EditableContracts::class)->handle($user, array_column($this->customers(), 'id')),
            ...$this->suggestions->handle(),
        ];
    }

    /**
     * The form's lists for a new asset in another company's stock, read inside it: its categories,
     * locations and branches (any of them). No customers, contracts or holders: it is the
     * company's own, in its store.
     */
    private function otherCompanyFormProps(): array
    {
        return [
            'asset' => null,
            'attachments' => [],
            'copy' => null,
            'purchase' => null,
            'maxSerials' => AssetRequest::MAX_SERIALS,
            'categories' => AssetCategory::orderBy('name')->get(['id', 'name', 'code_prefix', 'requires_serial', 'spec_fields']),
            'locations' => app(StorageLocationOptions::class)->handle(),
            'branches' => Branch::query()->orderBy('name')->get(['id', 'name'])->toArray(),
            'customers' => [],
            'statuses' => Asset::STATUSES,
            'handedOutStatuses' => [],
            'customerContracts' => (object) [],
            ...$this->suggestions->handle(),
        ];
    }

    /**
     * Issue/loan requests on the asset page (ItemRequestsPanel): the lines of this asset, how much
     * of it may still be asked for, and whether the user may start a request with it. Null when
     * the user has nothing to do with requests.
     *
     * @return array<string, mixed>|null
     */
    /** Only where the device is (branch, location), e.g. from its QR page on site: assets.move. */
    public function move(Request $request, Asset $asset, MoveAsset $moveAsset): RedirectResponse
    {
        Gate::authorize('move', $asset);
        $data = $request->validate([
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')],
            'location' => ['nullable', 'string', 'max:255'],
        ], attributes: ['branch_id' => __('ui.assets.branch'), 'location' => __('ui.assets.location')]);

        $moveAsset->handle($asset, $data);

        return back()->with('success', __('asset.assets.moved'));
    }

    /** An asset registered on site, checked by the office (ConfirmAssetReview): who may change it. */
    public function confirmReview(Asset $asset, ConfirmAssetReview $confirm): RedirectResponse
    {
        Gate::authorize('update', $asset);

        $confirm->handle($asset);

        return back()->with('success', __('asset.assets.review_confirmed'));
    }

    private function checkouts(User $user, Asset $asset, ItemRequestLines $requestLines, int $available): ?array
    {
        $panel = $requestLines->handle($user, CheckoutItem::TYPE_ASSET, $asset->id);
        if ($panel === null) {
            return null;
        }

        $handOut = in_array($asset->status, [Asset::STATUS_IN_USE, Asset::STATUS_SPARE], true) && $available > 0;
        $askable = SearchAssets::askableBy(Asset::query()->whereKey($asset->id), $user)->exists();

        return [
            'lines' => $panel['lines'],
            'available' => $handOut,
            'available_quantity' => $available,
            'quantity' => (int) $asset->quantity,
            'unit' => $asset->unit,
            'can' => ['create' => $panel['can']['create'] && $askable],
        ];
    }

    /**
     * An asset's fields as the form edits them.
     *
     * @return array<string, mixed>
     */
    private function assetForm(Asset $asset): array
    {
        return [
            ...$asset->only([
                'ulid', 'asset_code', 'name', 'category_id', 'branch_id', 'customer_id', 'brand', 'model', 'subtype',
                'quantity', 'unit', 'property_no', 'status', 'location', 'storage_location_id', 'ip_address', 'mac_address', 'used_by', 'department', 'notes', 'specs',
            ]),
            'owner' => $asset->customer_id === null ? 'company' : 'customer',
            'serials' => $asset->serials()->pluck('serial_number')->all(),
            'purchased_at' => $asset->purchased_at?->toDateString(),
            'purchase_price' => Money::toBaht($asset->purchase_price),
            'warranty_expires_at' => $asset->warranty_expires_at?->toDateString(),
        ];
    }

    /**
     * Customers (Contract module) to pick from; none when the tenant has the module off.
     *
     * @return list<array{id: int, code: string, name: string}>
     */
    private function customers(bool $withTrashed = false): array
    {
        $customers = $this->modules->enabled('contract') ? $this->listCustomers->handle($withTrashed) : [];

        // A customer account only ever learns about its own customer.
        $own = request()->user()?->customer_id;

        return $own === null ? $customers : array_values(array_filter($customers, fn (array $c) => $c['id'] === $own));
    }

    /**
     * Branches the user may pick: all of them when $permission reaches the whole company (scope
     * all), otherwise only their own.
     */
    private function branchOptions(User $user, string $permission): array
    {
        return Branch::query()
            ->unless(DataScope::of($user, $permission) === PermissionCatalog::SCOPE_ALL, fn ($q) => $q->whereKey($user->branch_id))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->toArray();
    }
}
