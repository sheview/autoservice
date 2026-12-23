<?php

namespace App\Modules\Inventory\Http\Requests;

use App\Modules\Inventory\Http\Requests\Concerns\ReadsReceivedGoods;
use App\Modules\Inventory\Models\Part;
use App\Modules\Inventory\Models\PurchaseReceipt;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Platform\Support\Modules;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * What a delivery becomes: an asset (in a category, at a place) for whoever may add assets, or
 * stock of a part (an existing one, or a new one, its code typed or made up) for whoever records stock.
 * Serial numbers not read when it came may be given now, and photos.
 */
class RegisterReceiptForm extends FormRequest
{
    use ReadsReceivedGoods;

    public const MAX_SERIALS = ReceivePurchaseForm::MAX_SERIALS;

    public function authorize(): bool
    {
        $request = $this->route('purchase_request');
        if (! $request instanceof PurchaseRequest || ! $this->user()->can('register', $request)) {
            return false;
        }

        return match ($this->input('as')) {
            PurchaseReceipt::AS_ASSET => app(Modules::class)->enabled('asset') && $this->user()->can('assets.create'),
            PurchaseReceipt::AS_PART => $this->user()->can('stock-movements.create')
                && (filled($this->input('part_id')) || $this->user()->can('parts.create')),
            default => true, // the rules say what is wrong
        };
    }

    public function rules(): array
    {
        $asset = $this->input('as') === PurchaseReceipt::AS_ASSET;

        return [
            'as' => ['required', Rule::in([PurchaseReceipt::AS_ASSET, PurchaseReceipt::AS_PART])],
            'category_id' => [Rule::requiredIf($asset), 'nullable', 'integer', Rule::exists('asset_categories', 'id')->whereNull('deleted_at')],
            'location' => ['nullable', 'string', 'max:255'],
            'part_id' => ['nullable', 'integer', Rule::exists('parts', 'id')->whereNull('deleted_at')],
            // A new part without a code gets the next one (GeneratePartCode).
            'part_code' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,30}$/',
                // Unique per tenant, ignoring case, like the part form.
                function (string $attribute, mixed $value, Closure $fail) {
                    if (Part::query()->whereRaw('lower(code) = ?', [mb_strtolower(trim((string) $value))])->exists()) {
                        $fail(__('validation.unique', ['attribute' => __('inventory.purchase_requests.fields.part_code')]));
                    }
                }],
            'track_serial' => ['nullable', 'boolean'],
            ...$this->goodsRules(),
        ];
    }

    /** @return array<string, mixed> for RegisterPurchaseReceipt */
    public function registerData(): array
    {
        return $this->allowed($this->validated(), $this->input('as') === PurchaseReceipt::AS_PART);
    }
}
