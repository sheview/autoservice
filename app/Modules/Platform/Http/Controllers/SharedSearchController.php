<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Actions\CategoryNames;
use App\Modules\Asset\Actions\SharedAssetSearch;
use App\Modules\Asset\Http\Requests\CheckoutRequestForm;
use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Document\Http\Concerns\ServesPhotoSlots;
use App\Modules\Inventory\Actions\SharedPartSearch;
use App\Modules\Platform\Actions\SharedItemPhoto;
use App\Modules\Platform\CrossTenant\SharedRequests;
use App\Modules\Platform\CrossTenant\ShareGateway;
use App\Modules\Platform\Models\TenantShare;
use App\Modules\Service\Actions\TicketsForCheckout;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Issuing and lending between the companies of the checkout group (CheckoutGroup), from the
 * issue/loan form: what another company of the group has (items(), in the shape of the form's own
 * picker) and the request made in that company (store(), SharedRequests), which its approver
 * decides on and its store hands out and takes back into its own stock.
 * Seeing needs the same view permission here; asking needs asset-checkouts.request (or create) here.
 */
class SharedSearchController extends Controller
{
    use ServesPhotoSlots;

    /** Parts and assets of company `company` for the form's picker (?q=, ?category=), with its categories. */
    public function items(Request $request, ShareGateway $gateway, SharedPartSearch $parts, SharedAssetSearch $assets, CategoryNames $categoryNames): JsonResponse
    {
        abort_unless($this->mayAsk($request), 403);
        $target = $this->target($request);
        $search = $request->string('q')->trim()->value();
        $category = $request->integer('category') ?: null;
        $photo = fn (string $type, int $id, ?int $media) => $media
            ? route('platform.shared-search.photo', ['company' => $target->id, 'type' => $type, 'id' => $id]).'?thumb=1&v='.$media
            : null;
        // Asset categories are shared with parts: the company's names, for the parts too.
        $names = $this->read($request, $gateway, $target, 'parts.request', fn () => $categoryNames->handle(true))
            ?: $this->read($request, $gateway, $target, 'assets.request', fn () => $categoryNames->handle(true));

        return response()->json([
            'assets' => collect($this->read($request, $gateway, $target, 'assets.request', fn (TenantShare $share) => $assets->handle($search, array_map('intval', $share->branch_ids), categoryId: $category)))
                ->map(fn (array $asset) => [
                    'item_type' => CheckoutItem::TYPE_ASSET,
                    'asset_id' => $asset['id'],
                    'asset_ulid' => null,
                    'part_id' => null,
                    'code' => $asset['asset_code'],
                    'name' => $asset['name'],
                    'detail' => collect([$asset['brand'], $asset['model'], $asset['serial_number']])->filter()->implode(' · '),
                    'unit' => $asset['unit'],
                    'lot' => (int) $asset['quantity'] > 1,
                    'available' => $asset['available'],
                    'photo' => $photo(CheckoutItem::TYPE_ASSET, $asset['id'], $asset['photo_id']),
                    'category' => $asset['category'],
                ])->values(),
            'parts' => collect($this->read($request, $gateway, $target, 'parts.request', fn () => $parts->handle($search, categoryId: $category)))
                ->map(fn (array $part) => [
                    'item_type' => CheckoutItem::TYPE_PART,
                    'asset_id' => null,
                    'asset_ulid' => null,
                    'part_id' => $part['id'],
                    'code' => $part['code'],
                    'name' => $part['name'],
                    'detail' => $part['part_number'],
                    'unit' => $part['unit'],
                    'lot' => true,
                    'available' => $part['qty_on_hand'],
                    'photo' => $photo(CheckoutItem::TYPE_PART, $part['id'], $part['photo_id']),
                    'category' => $names[$part['category_id'] ?? 0] ?? null,
                ])->values(),
        ]);
    }

    /**
     * How many items matching ?q= each other company of the group has free, for when this company
     * has none: where else to ask (none listed with nothing free).
     */
    public function elsewhere(Request $request, ShareGateway $gateway, SharedPartSearch $parts, SharedAssetSearch $assets): JsonResponse
    {
        abort_unless($this->mayAsk($request), 403);
        $user = $request->user();
        $search = $request->string('q')->trim()->value();
        if (mb_strlen($search) < 2) {
            return response()->json([]);
        }
        $free = fn (array $rows, string $key) => collect($rows)->filter(fn (array $row) => (int) $row[$key] > 0)->count();

        return response()->json($gateway->targets($user, 'parts.request')->merge($gateway->targets($user, 'assets.request'))->unique('id')->sortBy('name')
            ->map(fn (Tenant $target) => [
                'id' => $target->id,
                'name' => $target->name,
                'count' => $free($this->read($request, $gateway, $target, 'parts.request', fn () => $parts->handle($search)), 'qty_on_hand')
                    + $free($this->read($request, $gateway, $target, 'assets.request', fn (TenantShare $share) => $assets->handle($search, array_map('intval', $share->branch_ids))), 'available'),
            ])
            ->filter(fn (array $company) => $company['count'] > 0)
            ->values());
    }

    /** The categories of company `company`, for the picker's category select. */
    public function categories(Request $request, ShareGateway $gateway, CategoryNames $categoryNames): JsonResponse
    {
        abort_unless($this->mayAsk($request), 403);
        $target = $this->target($request);
        $names = $this->read($request, $gateway, $target, 'parts.request', fn () => $categoryNames->handle())
            ?: $this->read($request, $gateway, $target, 'assets.request', fn () => $categoryNames->handle());

        return response()->json(collect($names)->map(fn (string $name, int $id) => ['id' => $id, 'name' => $name])->values());
    }

    /** The main photo of an item of company `company` that the picker lists (?thumb=1 for the small copy). */
    public function photo(Request $request, ShareGateway $gateway, SharedItemPhoto $photos, int $company, string $type, int $id): Response
    {
        abort_unless($this->mayAsk($request), 403);
        $target = $this->target($request);
        $ability = $type === CheckoutItem::TYPE_ASSET ? 'assets.request' : 'parts.request';
        $model = $this->read($request, $gateway, $target, $ability, fn (TenantShare $share) => $photos->handle($type, $id, array_map('intval', $share->branch_ids)));
        abort_if($model === null || $model === [], 404);

        // The photo is read inside the owner company (its media rows are its own).
        return $gateway->run($request->user(), $target, $ability, fn () => $this->showPhoto($model, 0));
    }

    /** Asks company `company` for the items, for one of our tickets. */
    public function store(Request $request, ShareGateway $gateway, SharedRequests $sharedRequests, TicketsForCheckout $tickets): RedirectResponse
    {
        abort_unless($this->mayAsk($request), 403);
        $user = $request->user();

        $data = $request->validate([
            'company' => ['required', 'integer'],
            'ticket_id' => ['nullable', 'integer'],
            'purpose' => ['nullable', 'string', 'max:2000'],
            'needed_by' => ['nullable', 'date'],
            'borrower_phone' => ['nullable', 'string', 'max:50'],
            'items' => ['required', 'array', 'min:1', 'max:50'],
            'items.*.item_type' => ['required', Rule::in([CheckoutItem::TYPE_ASSET, CheckoutItem::TYPE_PART])],
            'items.*.id' => ['required', 'integer'],
            'items.*.qty' => ['required', 'integer', 'min:1', 'max:100000'],
            'items.*.checkout_type' => ['nullable', Rule::in([CheckoutItem::ISSUE, CheckoutItem::LOAN])],
            'items.*.due_return_date' => ['nullable', 'date', 'after_or_equal:today'],
            'items.*.note' => ['nullable', 'string', 'max:500'],
            // The paper job sheet, when no ticket of ours is named: one or the other, as within the company.
            'work_orders' => ['nullable', 'array', 'max:'.CheckoutRequest::MAX_WORK_ORDERS],
            'work_orders.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:'.CheckoutRequestForm::WORK_ORDER_KB],
        ], attributes: __('platform.shares.fields'));
        if (empty($data['ticket_id']) && empty($data['work_orders'])) {
            throw ValidationException::withMessages(['work_orders' => __('platform.shares.job_required')]);
        }

        $target = Tenant::query()->where('is_platform', false)->find($data['company']);
        abort_if($target === null, 404);
        $ticket = null;
        if (! empty($data['ticket_id'])) {
            $ticket = $tickets->handle($user, [(int) $data['ticket_id']])[(int) $data['ticket_id']] ?? null;
            if ($ticket === null) {
                throw ValidationException::withMessages(['ticket_id' => __('platform.shares.ticket_unknown')]);
            }
        }

        $link = $sharedRequests->request($user, $target, $ticket ? ['id' => $ticket['id'], 'ticket_no' => $ticket['ticket_no']] : null, [
            'purpose' => $data['purpose'] ?? null,
            'needed_by' => $data['needed_by'] ?? null,
            'borrower_phone' => $data['borrower_phone'] ?? null,
            // Kept with the request there, for its approver and store to see.
            'work_orders' => array_values($data['work_orders'] ?? []),
            'items' => array_map(fn (array $item) => [
                'item_type' => $item['item_type'],
                'asset_id' => $item['item_type'] === CheckoutItem::TYPE_ASSET ? (int) $item['id'] : null,
                'part_id' => $item['item_type'] === CheckoutItem::TYPE_PART ? (int) $item['id'] : null,
                'qty' => (int) $item['qty'],
                'checkout_type' => $item['checkout_type'] ?? CheckoutItem::ISSUE,
                'due_return_date' => $item['due_return_date'] ?? null,
                'note' => $item['note'] ?? null,
            ], $data['items']),
        ]);

        return to_route('asset.requests.index')->with('success', __('platform.shares.requested', ['no' => $link->target_label, 'company' => $target->name]));
    }

    /** The company of the group asked about (?company= or the route's {company}). */
    private function target(Request $request): Tenant
    {
        $target = Tenant::query()->where('is_platform', false)->find($request->route('company') ?? $request->integer('company'));
        abort_if($target === null, 404);

        return $target;
    }

    /**
     * Runs $rows inside $target when the user may reach it with $ability and has the matching
     * view permission here; otherwise nothing.
     */
    private function read(Request $request, ShareGateway $gateway, Tenant $target, string $ability, callable $rows): mixed
    {
        $user = $request->user();

        return $user->can(str_replace('.request', '.view', $ability)) && $gateway->targets($user, $ability)->contains('id', $target->id)
            ? $gateway->run($user, $target, $ability, $rows)
            : [];
    }

    /** Asking others for things takes the right to ask for them here. */
    private function mayAsk(Request $request): bool
    {
        $user = $request->user();

        return $user->customer_id === null && ($user->can('asset-checkouts.request') || $user->can('asset-checkouts.create'));
    }
}
