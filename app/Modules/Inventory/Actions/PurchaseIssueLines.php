<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Asset\Actions\FreeAssetUnits;
use App\Modules\Asset\Actions\PurchaseQuantitiesRequested;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\Part;
use App\Modules\Inventory\Models\PartUnit;
use App\Modules\Inventory\Models\PurchaseReceipt;
use App\Modules\Inventory\Models\PurchaseReceiptAsset;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Platform\Support\Modules;

/**
 * What a purchase request brought into the system and is not handed out yet, for starting an
 * issue/loan request with it (Asset module): the assets and parts its receipts were registered
 * as, each with the quantity still to hand out and not asked for on another request. Null when there is nothing (or the user may not
 * see the request).
 */
class PurchaseIssueLines
{
    /**
     * @return array{id: int, ulid: string, pr_no: string, requested_by: int|null, contract_id: int|null, checkout_request_id: int|null,
     *     ticket_id: int|null, purpose: string|null, purpose_other: string|null, for_internal: bool, customer_name: string|null, replaced_serial: string|null,
     *     lines: list<array{item_type: string, id: int, qty: int, unit_ids?: list<int>}>}|null  unit_ids: the pieces of a part
     *     followed by serial number (those of the delivery first, still in stock)
     */
    public function handle(string $ulid, User $user): ?array
    {
        $request = PurchaseRequest::query()->where('ulid', $ulid)->first();
        if ($request === null || ! $user->can('view', $request) || $request->qty_registered <= $request->qty_issued) {
            return null;
        }

        return [
            ...$request->only(['id', 'ulid', 'pr_no', 'requested_by', 'contract_id', 'checkout_request_id',
                'ticket_id', 'purpose', 'purpose_other', 'for_internal', 'customer_name', 'replaced_serial']),
            'lines' => $this->lines($request),
        ];
    }

    /**
     * The lines alone, whoever asks (the caller checks who may).
     *
     * @return list<array{item_type: string, id: int, qty: int, unit_ids?: list<int>}>
     */
    public function lines(PurchaseRequest $request): array
    {
        $units = $request->receipts()->with('assets')->whereNotNull('registered_at')->get()
            ->flatMap(fn (PurchaseReceipt $receipt) => $receipt->registered_as === PurchaseReceipt::AS_ASSET
                ? $receipt->assets->map(fn (PurchaseReceiptAsset $row) => ['item_type' => 'asset', 'id' => (int) $row->asset_id, 'qty' => $row->quantity])
                : [['item_type' => 'part', 'id' => (int) $receipt->part_id, 'qty' => $receipt->quantity, 'receipt_id' => $receipt->id]]);

        // Assets: each device as far as it is still free (whichever went out first). Parts are
        // all alike: what was handed out is taken from the earliest deliveries.
        $free = app(Modules::class)->enabled('asset')
            ? app(FreeAssetUnits::class)->handle($units->where('item_type', 'asset')->pluck('id')->all())
            : [];
        // Asked for on a request already (waiting to be handed out): gone too.
        $asked = app(Modules::class)->enabled('asset') ? (app(PurchaseQuantitiesRequested::class)->handle([$request->id])[$request->id] ?? 0) : 0;
        $issued = $request->qty_issued + $asked;
        $left = $request->qty_registered - $issued;
        $lines = [];
        foreach ($units as $unit) {
            if ($unit['item_type'] === 'asset') {
                $qty = min($unit['qty'], $free[$unit['id']] ?? 0);
            } else {
                $qty = $unit['qty'] - min($issued, $unit['qty']);
                $issued = max(0, $issued - $unit['qty']);
            }
            $qty = min($qty, $left);
            if ($qty > 0) {
                $lines[] = [...$unit, 'qty' => $qty];
                $left -= $qty;
            }
        }

        // Parts followed by serial number go out by pieces: those this delivery brought, then any in stock.
        $taken = [];
        foreach ($lines as $i => $line) {
            if ($line['item_type'] !== 'part' || ! Part::withTrashed()->whereKey($line['id'])->value('track_serial')) {
                continue;
            }
            $ids = PartUnit::query()->where('part_id', $line['id'])->where('status', PartUnit::STATUS_IN_STOCK)->whereNotIn('id', $taken)
                ->orderByRaw('coalesce(purchase_receipt_id = ?, false) desc', [$line['receipt_id']])->orderBy('id')->limit($line['qty'])->pluck('id')->all();
            $taken = [...$taken, ...$ids];
            $lines[$i]['unit_ids'] = $ids;
        }

        return $lines;
    }
}
