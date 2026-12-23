<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Events\PurchasedItemHandedOut;
use App\Modules\Asset\Models\Asset;
use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Asset\Support\CheckoutStatus;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\IssuePartToTicket;
use App\Modules\Inventory\Actions\PartsForCheckout;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Actions\TicketAssetId;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hands out (some of) an approved line. A part comes out of stock against the line's ticket
 * (its cost goes to the job); no more than is on hand. A part followed by serial number goes by
 * the pieces chosen (in stock, as many as handed out), tied to this line and hand-over and put
 * into the ticket's device (its page shows what went in). An asset is handed over (a single asset
 * becomes "in use" by the borrower). What is still missing afterwards is backordered when the
 * stock cannot cover it, otherwise the line stays partly handed out. When that was the last thing
 * to hand out and nothing is lent, the request is closed (a loan closes once all of it is back).
 */
class FulfillCheckoutItem
{
    public function __construct(
        private IssuePartToTicket $issuePart,
        private PartsForCheckout $parts,
        private CloseCheckoutRequest $close,
        private Modules $modules,
        private TicketAssetId $ticketAsset,
    ) {}

    /**
     * @param  list<int>  $unitIds  the pieces handed out, for a part followed by serial number
     */
    public function handle(CheckoutItem $item, int $qty, User $actor, array $unitIds = []): CheckoutItem
    {
        $request = $item->request;
        if (! in_array($request->status, [CheckoutRequest::STATUS_APPROVED, CheckoutRequest::STATUS_PARTIAL], true)
            || ! in_array($item->status, CheckoutItem::TO_FULFILL, true)) {
            throw ValidationException::withMessages(['qty' => __('asset.requests.not_to_fulfill')]);
        }
        if ($qty < 1 || $qty > $item->remaining()) {
            throw ValidationException::withMessages(['qty' => __('asset.requests.qty_over_remaining', ['remaining' => $item->remaining()])]);
        }

        return DB::transaction(function () use ($item, $request, $qty, $actor, $unitIds) {
            $fulfillment = $item->fulfillments()->create([
                'qty' => $qty,
                'fulfilled_by' => $actor->id,
                'fulfilled_by_name' => $actor->name,
                'fulfilled_at' => now(),
            ]);

            if ($item->item_type === CheckoutItem::TYPE_PART) {
                // Refuses more than is on hand (the part row is locked meanwhile).
                // A request of another company has no ticket here: the note names the request (and so them).
                $ticketId = $item->ticketId();
                $movement = $this->issuePart->handle($ticketId, (int) $item->part_id, $qty, $actor,
                    __('asset.requests.issued_for', ['no' => $request->request_no]).($ticketId ? '' : ' · '.$request->requester_name),
                    unitIds: $unitIds,
                    links: ['checkout_item_id' => $item->id, 'checkout_fulfillment_id' => $fulfillment->id, 'reference' => $request->request_no,
                        'asset_id' => $ticketId && $this->modules->enabled('service') ? $this->ticketAsset->handle($ticketId) : null]);
                $fulfillment->update(['stock_movement_id' => $movement->id]);
            } else {
                $asset = Asset::query()->lockForUpdate()->find($item->asset_id);
                if ($asset === null || ! in_array($asset->status, [Asset::STATUS_IN_USE, Asset::STATUS_SPARE], true)) {
                    throw ValidationException::withMessages(['qty' => __('asset.requests.asset_not_available')]);
                }
                if ((int) $asset->quantity <= 1) {
                    $asset->update(['status' => Asset::STATUS_IN_USE, 'used_by' => $request->borrower_name]);
                }
            }

            $item->qty_fulfilled += $qty;
            $item->status = match (true) {
                $item->remaining() === 0 => CheckoutItem::STATUS_FULFILLED,
                $item->item_type === CheckoutItem::TYPE_PART && $this->onHand($item) < $item->remaining() => CheckoutItem::STATUS_BACKORDERED,
                default => CheckoutItem::STATUS_PARTIAL,
            };
            $item->save();

            if ($item->purchase_request_id !== null) {
                // Bought for this line: the purchase request counts it as handed out (before the
                // request may close below, which completes the purchase).
                PurchasedItemHandedOut::dispatch((int) $item->purchase_request_id, $qty, $actor->id);
            }

            CheckoutStatus::refresh($request);
            if (CheckoutStatus::settled($request)) {
                // The last line handed out and nothing lent: nothing is left to do, so it is closed.
                $this->close->handle($request, $actor);
            }

            activity()->performedOn($request)->causedBy($actor)->event('checkout_item_fulfilled')
                ->withProperties(['request_no' => $request->request_no, 'item' => $item->item_name, 'qty' => $qty, 'status' => $item->status])
                ->log("จ่าย {$item->item_name} × {$qty}");

            return $item;
        });
    }

    private function onHand(CheckoutItem $item): int
    {
        return (int) ($this->parts->handle([(int) $item->part_id])[$item->part_id]['qty_on_hand'] ?? 0);
    }
}
