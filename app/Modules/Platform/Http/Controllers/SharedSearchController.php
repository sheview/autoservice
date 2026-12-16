<?php

namespace App\Modules\Platform\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Actions\SharedAssetSearch;
use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Inventory\Actions\SharedPartSearch;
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

/**
 * Issuing and lending between the companies of the checkout group (CheckoutGroup), from the
 * issue/loan form: what another company of the group has (items(), in the shape of the form's own
 * picker) and the request made in that company (store(), SharedRequests), which its approver
 * decides on and its store hands out and takes back into its own stock.
 * Seeing needs the same view permission here; asking needs asset-checkouts.request (or create) here.
 */
class SharedSearchController extends Controller
{
    /** Parts and assets of company `company` for the form's picker (?q=). */
    public function items(Request $request, ShareGateway $gateway, SharedPartSearch $parts, SharedAssetSearch $assets): JsonResponse
    {
        abort_unless($this->mayAsk($request), 403);
        $user = $request->user();
        $search = $request->string('q')->trim()->value();
        $target = Tenant::query()->where('is_platform', false)->find($request->integer('company'));
        abort_if($target === null, 404);

        $read = fn (string $ability, callable $rows) => $user->can(str_replace('.request', '.view', $ability)) && $gateway->targets($user, $ability)->contains('id', $target->id)
            ? $gateway->run($user, $target, $ability, $rows)
            : [];

        return response()->json([
            'assets' => collect($read('assets.request', fn (TenantShare $share) => $assets->handle($search, array_map('intval', $share->branch_ids))))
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
                    'photo' => null,
                    'category' => $asset['category'],
                ])->values(),
            'parts' => collect($read('parts.request', fn () => $parts->handle($search)))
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
                    'photo' => null,
                    'category' => null,
                ])->values(),
        ]);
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
        ], attributes: __('platform.shares.fields'));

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

    /** Asking others for things takes the right to ask for them here. */
    private function mayAsk(Request $request): bool
    {
        $user = $request->user();

        return $user->customer_id === null && ($user->can('asset-checkouts.request') || $user->can('asset-checkouts.create'));
    }
}
