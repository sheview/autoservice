<?php

namespace App\Modules\Asset\Http\Requests;

use App\Modules\Asset\Actions\FindDuplicateAssets;
use App\Modules\Asset\Actions\StorageLocationOptions;
use App\Modules\Asset\Models\Asset;
use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetSerial;
use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Support\SpecFields;
use App\Modules\Contract\Actions\EditableContracts;
use App\Modules\Document\Support\Attachments;
use App\Modules\Identity\Support\DataScope;
use App\Modules\Identity\Support\PermissionCatalog;
use App\Modules\Platform\CrossTenant\StockCompanies;
use App\Modules\Platform\Support\Money;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class AssetRequest extends FormRequest
{
    /** At most this many serial numbers on one asset. */
    public const MAX_SERIALS = 500;

    public const MAX_QUANTITY = 1000000;

    /** Who owns the asset: the company itself, or a customer (customer_id). */
    public const OWNERS = ['company', 'customer'];

    /**
     * Statuses offered when creating only: the asset is already out with someone. It is saved in use,
     * with a request already handed out to that person (RecordHandedOut).
     */
    public const HANDED_OUT = ['issued' => CheckoutItem::ISSUE, 'loaned' => CheckoutItem::LOAN];

    private ?AssetCategory $category = null;

    /** A new asset for the stock of another company of the group (stock_company), or null. */
    private ?Tenant $stockCompany = null;

    /** For another company: whether the user may add assets, decided in their own company. */
    private bool $mayCreate = false;

    /**
     * For another company (stock_company), everything is checked inside it: its categories,
     * locations, branches, codes and serials. The user's permissions are their own company's,
     * read before moving there.
     */
    public function validateResolved(): void
    {
        $stock = app(StockCompanies::class);
        $this->stockCompany = $this->route('asset') instanceof Asset ? null : $stock->target($this->user(), $this->input('stock_company'), 'asset');
        if ($this->stockCompany === null) {
            parent::validateResolved();

            return;
        }

        $this->mayCreate = $this->user()->can('create', Asset::class);
        $stock->run($this->user(), $this->stockCompany, fn () => parent::validateResolved());
    }

    /** The other company the new asset goes into; null = the company being worked in. */
    public function stockCompany(): ?Tenant
    {
        return $this->stockCompany;
    }

    public function authorize(): bool
    {
        if ($this->stockCompany !== null) {
            return $this->mayCreate;
        }

        $asset = $this->route('asset');

        return $asset instanceof Asset
            ? $this->user()->can('update', $asset)
            : $this->user()->can('create', Asset::class);
    }

    /**
     * Serial numbers are trimmed and blank rows dropped; a category that requires serials counts
     * its quantity from them (otherwise, when not sent, it is the number of serials or 1); an asset of the company has no customer.
     */
    protected function prepareForValidation(): void
    {
        $serials = $this->input('serials', []);
        if (is_array($serials)) {
            $serials = array_values(array_filter(
                array_map(fn ($serial) => is_scalar($serial) ? trim((string) $serial) : $serial, $serials),
                fn ($serial) => $serial !== '' && $serial !== null,
            ));
        }

        // MAC written as aa-bb-cc-dd-ee-ff, aabb.ccdd.eeff or aabbccddeeff is kept as AA:BB:CC:DD:EE:FF.
        $mac = $this->input('mac_address');
        if (is_string($mac) && preg_match('/^[0-9a-f]{12}$/i', $hex = preg_replace('/[^0-9a-f]/i', '', $mac))) {
            $mac = strtoupper(implode(':', str_split($hex, 2)));
        }

        $this->merge([
            'serials' => $serials,
            'mac_address' => $mac,
            ...($this->input('owner') === 'company' ? ['customer_id' => null] : []),
            ...($this->has('quantity') ? [] : ['quantity' => max(is_array($serials) ? count($serials) : 0, 1)]),
            ...($this->category()?->requires_serial && is_array($serials) ? ['quantity' => max(count($serials), 1)] : []),
            // The location picked from (or typed as) a storage location is kept there too, for the filter.
            ...($this->has('location') ? ['storage_location_id' => app(StorageLocationOptions::class)->idFor($this->input('location'))] : []),
        ]);
    }

    /**
     * Category, branch and code rules only see rows of the current tenant (RLS + tenant scope),
     * so an id from another tenant fails "exists" and codes are unique per tenant.
     */
    public function rules(): array
    {
        $asset = $this->route('asset');
        // Into another company's stock: the company's own, in its store (no customer, contract or holder of ours).
        $other = $this->stockCompany !== null;
        $statuses = $asset || $other ? Asset::STATUSES : [...Asset::STATUSES, ...array_keys(self::HANDED_OUT)];
        $handedOut = 'in:'.implode(',', array_keys(self::HANDED_OUT));

        return [
            'category_id' => ['required', 'integer', Rule::exists('asset_categories', 'id')->whereNull('deleted_at')],
            // A branch or a location, at least one (checked in after()).
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at')],
            'location' => ['nullable', 'string', 'max:255'],
            'floor' => ['nullable', 'string', 'max:50'],
            'room' => ['nullable', 'string', 'max:100'],
            'storage_location_id' => ['nullable', 'integer', Rule::exists('storage_locations', 'id')->whereNull('deleted_at')],
            // The asset this one is part of (a monitor's PC); not itself (a loop is checked in after()).
            'parent_asset_id' => ['nullable', 'integer', Rule::notIn(array_filter([$asset?->id])), Rule::exists('assets', 'id')->whereNull('deleted_at')],
            'ip_address' => ['nullable', 'ip'],
            'mac_address' => ['nullable', 'regex:/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/'],
            'used_by' => ['nullable', 'string', 'max:255'],
            'department' => ['nullable', 'string', 'max:255'],
            'owner' => ['required', Rule::in($other ? ['company'] : self::OWNERS)],
            'customer_id' => ['nullable', 'required_if:owner,customer', 'integer', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            // Empty = next code of the category. Unique including deleted assets.
            'asset_code' => ['nullable', 'string', 'max:50', Rule::unique('assets', 'asset_code')->ignore($asset?->id)],
            'name' => ['required', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'model' => ['nullable', 'string', 'max:255'],
            'subtype' => ['nullable', 'string', 'max:100'],
            // Unique per tenant among the serials in use (checked in after(), which names the asset that has it).
            'serials' => [Rule::requiredIf(fn () => (bool) $this->category()?->requires_serial), 'array', 'max:'.self::MAX_SERIALS],
            'serials.*' => ['required', 'string', 'max:255', 'distinct:ignore_case'],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.self::MAX_QUANTITY],
            'unit' => ['nullable', 'string', 'max:30'],
            // Unique including deleted assets, like asset_code (the database index says the same).
            // Not used by another asset: checked in after() (FindDuplicateAssets), naming that asset.
            'property_no' => ['nullable', 'string', 'max:100'],
            // A new asset of the same name, brand, model and owner as one there: saved once confirmed.
            'confirm_duplicate' => ['boolean'],
            'status' => ['required', Rule::in($statuses)],
            'holder_name' => ['nullable', "required_if:status,{$handedOut}", 'string', 'max:255'],
            'handed_out_on' => ['nullable', "required_if:status,{$handedOut}", 'date', 'before_or_equal:today'],
            'purchased_at' => ['nullable', 'date'],
            'purchase_price' => ['nullable', 'numeric', 'min:0', 'max:9999999999', 'decimal:0,2'], // baht
            'warranty_expires_at' => ['nullable', 'required_with:purchased_at', 'date', 'after_or_equal:purchased_at'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'specs' => ['array'],
            ...SpecFields::rules($this->category()?->spec_fields ?? []),
            // Files attached when saving (more can be added on the asset page).
            ...Attachments::rules(),
            // Creating only: contracts of its customer to put it into (checked in after()).
            'contract_ids' => [$asset || $other ? 'prohibited' : 'nullable', 'array', 'max:20'],
            'contract_ids.*' => ['integer', 'distinct'],
        ];
    }

    /** @return list<UploadedFile> */
    public function attachments(): array
    {
        return array_values($this->file('attachments', []));
    }

    public function attributes(): array
    {
        return [
            ...collect(__('asset.columns'))->only([
                'name', 'brand', 'model', 'subtype', 'quantity', 'unit', 'property_no', 'status', 'location', 'floor', 'room', 'parent_asset_id', 'ip_address', 'mac_address',
                'used_by', 'department', 'purchased_at',
                'purchase_price', 'warranty_expires_at', 'notes',
            ])->all(),
            'category_id' => __('asset.columns.category'),
            'storage_location_id' => __('asset.locations.field'),
            'branch_id' => __('asset.columns.branch'),
            'customer_id' => __('asset.fields.customer'),
            'owner' => __('asset.fields.owner'),
            'asset_code' => __('asset.columns.asset_code'),
            'serials' => __('asset.columns.serial_number'),
            'serials.*' => __('asset.columns.serial_number'),
            'holder_name' => __('asset.fields.holder_name'),
            'handed_out_on' => __('asset.fields.handed_out_on'),
            'contract_ids' => __('asset.fields.contracts'),
            ...Attachments::attributes(),
            ...SpecFields::labels($this->category()?->spec_fields ?? []),
        ];
    }

    public function messages(): array
    {
        return [
            'serials.required' => __('asset.assets.serial_required', ['category' => $this->category()?->name ?? '']),
            'customer_id.required_if' => __('asset.assets.customer_required'),
            'holder_name.required_if' => __('asset.assets.handed_out_required'),
            'handed_out_on.required_if' => __('asset.assets.handed_out_required'),
            'handed_out_on.before_or_equal' => __('asset.assets.handed_out_future'),
            'warranty_expires_at.required_with' => __('asset.assets.warranty_required'),
            'warranty_expires_at.after_or_equal' => __('asset.assets.warranty_before_purchase'),
            'ip_address.ip' => __('asset.assets.ip_invalid'),
            'mac_address.regex' => __('asset.assets.mac_invalid'),
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator) {
                if (blank($this->input('branch_id')) && blank($this->input('location'))) {
                    $validator->errors()->add('branch_id', __('asset.assets.place_required'));
                }
            },
            function (Validator $validator) {
                $serials = $this->input('serials');
                if (! is_array($serials) || $this->category()?->requires_serial) {
                    return;
                }
                // Typed-in quantity: never fewer than the serial numbers listed.
                if (is_numeric($this->input('quantity')) && (int) $this->input('quantity') < count($serials)) {
                    $validator->errors()->add('quantity', __('asset.assets.quantity_below_serials', ['count' => count($serials)]));
                }
            },
            function (Validator $validator) {
                // One level only: the parent is not itself a part, so no asset ends up under its own part.
                $parentId = $this->input('parent_asset_id');
                if (filled($parentId) && Asset::query()->whereKey($parentId)->whereNotNull('parent_asset_id')->exists()) {
                    $validator->errors()->add('parent_asset_id', __('asset.assets.parent_is_part'));
                }
            },
            fn (Validator $validator) => $this->checkSerialsTaken($validator),
            fn (Validator $validator) => $this->checkDuplicates($validator),
            fn (Validator $validator) => $this->checkContracts($validator),
            function (Validator $validator) {
                $user = $this->user();
                $permission = $this->route('asset') instanceof Asset ? 'assets.update' : 'assets.create';
                // Another company's branches are not the user's: any of them.
                if ($this->stockCompany !== null || DataScope::of($user, $permission) === PermissionCatalog::SCOPE_ALL) {
                    return;
                }

                // Without reach over the whole company an asset can only be put in the user's own branch (or none).
                $branchId = $this->input('branch_id') === null ? null : (int) $this->input('branch_id');
                if (! in_array($branchId, [null, $user->branch_id], true)) {
                    $validator->errors()->add('branch_id', __('asset.assets.branch_not_allowed'));
                }
            },
        ];
    }

    /**
     * The validated data for SaveAsset (purchase_price converted to satang), without the serials,
     * the hand-over and files.
     *
     * @return array<string, mixed>
     */
    public function assetData(): array
    {
        $data = collect($this->validated())
            ->except(['serials', 'attachments', 'owner', 'holder_name', 'handed_out_on', 'contract_ids', 'confirm_duplicate'])
            ->all();
        $data['purchase_price'] = Money::toSatang($data['purchase_price'] ?? null);

        if (isset(self::HANDED_OUT[$data['status']])) {
            $data['status'] = Asset::STATUS_IN_USE;
        }

        return $data;
    }

    /** @return list<string> */
    public function serials(): array
    {
        return array_values($this->validated('serials') ?? []);
    }

    /**
     * Contracts to put the new asset into (checked: running contracts of its customer the user may change).
     *
     * @return list<int>
     */
    public function contractIds(): array
    {
        return array_map('intval', $this->validated('contract_ids') ?? []);
    }

    /**
     * The person who has the asset already (status "issued" or "loaned"), or null.
     *
     * @return array{type: string, borrower_name: string, on: string}|null
     */
    public function handedOut(): ?array
    {
        $type = self::HANDED_OUT[$this->validated('status')] ?? null;

        return $type === null ? null : [
            'type' => $type,
            'borrower_name' => $this->validated('holder_name'),
            'on' => $this->validated('handed_out_on'),
        ];
    }

    /**
     * Only running contracts of the asset's own customer that the user may change (EditableContracts).
     */
    private function checkContracts(Validator $validator): void
    {
        $ids = $this->input('contract_ids');
        if (! is_array($ids) || $ids === [] || $validator->errors()->hasAny(['contract_ids', 'contract_ids.*'])) {
            return;
        }

        $customerId = $this->input('owner') === 'customer' ? (int) $this->input('customer_id') : null;
        $allowed = $customerId
            ? array_column(app(EditableContracts::class)->handle($this->user(), [$customerId])[$customerId] ?? [], 'id')
            : [];

        if (array_diff(array_map('intval', $ids), $allowed) !== []) {
            $validator->errors()->add('contract_ids', __('asset.assets.contract_not_allowed'));
        }
    }

    /**
     * The same device twice (FindDuplicateAssets): an equipment number, IP or MAC another asset has
     * is refused; a new asset of the same name, brand, model and owner as one there needs
     * confirm_duplicate. Each message names the asset it repeats.
     */
    private function checkDuplicates(Validator $validator): void
    {
        $asset = $this->route('asset');
        $new = ! $asset instanceof Asset;
        $duplicates = app(FindDuplicateAssets::class)->handle([
            'property_no' => $this->input('property_no'),
            'ip_address' => $this->input('ip_address'),
            'mac_address' => $this->input('mac_address'),
            'name' => $this->input('name'),
            'brand' => $this->input('brand'),
            'model' => $this->input('model'),
            'customer_id' => $this->input('customer_id'),
        ], $new ? null : $asset->id, $new && ! $this->boolean('confirm_duplicate'));

        foreach ($duplicates as $duplicate) {
            foreach ($duplicate['reasons'] as $reason) {
                $field = $reason === 'same_model' ? 'duplicate' : $reason;
                if (! $validator->errors()->has($field)) {
                    $validator->errors()->add($field, __("asset.assets.duplicate_{$reason}", ['code' => $duplicate['asset_code'], 'name' => $duplicate['name']]));
                }
            }
        }
    }

    /**
     * A serial number may be on one asset only: say which asset already has it.
     */
    private function checkSerialsTaken(Validator $validator): void
    {
        $serials = $this->input('serials');
        if (! is_array($serials) || $serials === [] || $validator->errors()->has('serials.*')) {
            return;
        }

        $asset = $this->route('asset');
        $lower = array_map(fn ($serial) => mb_strtolower((string) $serial), $serials);

        $taken = AssetSerial::query()
            ->with('asset:id,asset_code')
            ->whereIn(DB::raw('lower(serial_number)'), $lower)
            ->when($asset instanceof Asset, fn ($q) => $q->where('asset_id', '!=', $asset->id))
            ->get()
            ->keyBy(fn (AssetSerial $serial) => mb_strtolower($serial->serial_number));

        foreach ($lower as $index => $serial) {
            if ($taken->has($serial)) {
                $validator->errors()->add("serials.{$index}", __('asset.assets.serial_taken', [
                    'serial' => $serials[$index],
                    'code' => $taken[$serial]->asset?->asset_code ?? '-',
                ]));
            }
        }
    }

    private function category(): ?AssetCategory
    {
        $id = $this->input('category_id');

        return $this->category ??= is_numeric($id) ? AssetCategory::find((int) $id) : null;
    }
}
