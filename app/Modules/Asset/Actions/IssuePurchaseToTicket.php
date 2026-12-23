<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\CollectablePurchases;
use App\Modules\Platform\Support\ItemPurpose;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * One press on a ticket page: an issue request, in the technician's name, for everything a
 * purchase brought that is still in stock (parts or assets), tied to the ticket and the purchase.
 * It was approved when it was asked to buy, so it goes straight to the store to hand out
 * (SubmitCheckoutRequest).
 */
class IssuePurchaseToTicket
{
    public function __construct(
        private CollectablePurchases $purchases,
        private SaveCheckoutRequest $save,
        private SubmitCheckoutRequest $submit,
    ) {}

    /** @param  array{id: int, ticket_no: string, contract_id: int|null}  $ticket  one the user may work on */
    public function handle(int $purchaseRequestId, array $ticket, User $actor): CheckoutRequest
    {
        return DB::transaction(function () use ($purchaseRequestId, $ticket, $actor) {
            // Only what the ticket page offers: bought for this ticket, or asked for by this person without one.
            $purchase = $this->purchases->handle($ticket['id'], $actor->id, lock: true)[$purchaseRequestId] ?? null;
            if ($purchase === null) {
                throw ValidationException::withMessages(['purchase' => __('asset.requests.purchase_not_collectable')]);
            }

            $request = $this->save->handle(null, [
                'borrower_user_id' => $actor->id,
                'ticket_id' => $ticket['id'],
                'contract_id' => $purchase['contract_id'] ?? $ticket['contract_id'],
                'items' => self::items($purchase, $ticket['ticket_no'], $ticket['id']),
            ], $actor);

            return $this->submit->handle($request, $actor);
        });
    }

    /**
     * The lines of the request, for what the purchase was for.
     *
     * @param  array<string, mixed>  $purchase  from CollectablePurchases
     * @param  int|null  $ticketId  null: the ticket is another company's
     * @return list<array<string, mixed>>
     */
    public static function items(array $purchase, ?string $ticketNo, ?int $ticketId): array
    {
        return array_map(fn (array $line) => [
            'item_type' => $line['item_type'],
            'asset_id' => $line['item_type'] === CheckoutItem::TYPE_ASSET ? $line['id'] : null,
            'part_id' => $line['item_type'] === CheckoutItem::TYPE_PART ? $line['id'] : null,
            'qty' => $line['qty'],
            'checkout_type' => CheckoutItem::ISSUE,
            'purchase_request_id' => $purchase['id'],
            'purpose' => $purchase['purpose'] ?? ItemPurpose::OTHER,
            'purpose_other' => $purchase['purpose'] === null ? __('asset.requests.for_ticket', ['no' => $ticketNo ?? '-']) : $purchase['purpose_other'],
            'for_internal' => $purchase['for_internal'],
            'customer_name' => $purchase['customer_name'],
            'replaced_serial' => $purchase['replaced_serial'],
            'ticket_id' => $ticketId,
        ], $purchase['lines']);
    }
}
