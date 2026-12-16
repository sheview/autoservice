<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Hands what a purchase brought (Inventory module, PurchaseIssueLines) to whoever asked for it, in
 * one go: an issue request for them with those lines, approved at once (bought on an approved
 * purchase, SubmitCheckoutRequest) and handed out in full, so its papers can be printed. For the
 * project of the purchase, and the ticket of the request it was asked from (parts need one).
 * All or nothing.
 */
class HandOutPurchase
{
    public function __construct(
        private SaveCheckoutRequest $save,
        private SubmitCheckoutRequest $submit,
        private FulfillCheckoutItem $fulfill,
    ) {}

    /**
     * @param  string|null  $outsideRequester  bought by the central purchaser for a person of another company of the group:
     *                                         handed to them by name, with no ticket of this company (the job is theirs)
     * @param  array{id: int, pr_no: string, requested_by: int|null, contract_id: int|null, checkout_request_id: int|null, ticket_id?: int|null,
     *     purpose?: string|null, purpose_other?: string|null, for_internal?: bool, customer_name?: string|null, replaced_serial?: string|null,
     *     lines: list<array{item_type: string, id: int, qty: int, unit_ids?: list<int>}>}  $purchase  from PurchaseIssueLines
     */
    public function handle(array $purchase, User $actor, ?string $outsideRequester = null): CheckoutRequest
    {
        if ($purchase['lines'] === []) {
            throw ValidationException::withMessages(['hand_out' => __('asset.requests.nothing_to_hand_out')]);
        }
        $source = $purchase['checkout_request_id'] ? CheckoutRequest::query()->find($purchase['checkout_request_id']) : null;
        $ticketId = $purchase['ticket_id'] ?? $source?->ticket_id;
        if ($outsideRequester === null && $ticketId === null && collect($purchase['lines'])->contains('item_type', CheckoutItem::TYPE_PART)) {
            throw ValidationException::withMessages(['hand_out' => __('asset.requests.hand_out_needs_ticket')]);
        }
        $borrower = $purchase['requested_by'] ? User::query()->find($purchase['requested_by']) : null;

        return DB::transaction(function () use ($purchase, $actor, $source, $ticketId, $borrower, $outsideRequester) {
            $checkout = $this->save->handle(null, [
                'borrower_user_id' => $borrower?->id,
                'borrower_name' => $borrower ? null : ($outsideRequester ?? $source?->borrower_name ?? $actor->name),
                'borrower_department' => $source?->borrower_department,
                'borrower_phone' => $source?->borrower_phone,
                'ticket_id' => $ticketId,
                'contract_id' => $purchase['contract_id'],
                'purpose' => __('asset.requests.hand_out_purpose', ['no' => $purchase['pr_no']]).($source ? " ({$source->request_no})" : ''),
                'items' => collect($purchase['lines'])->map(fn (array $line) => [
                    'item_type' => $line['item_type'],
                    'asset_id' => $line['item_type'] === CheckoutItem::TYPE_ASSET ? $line['id'] : null,
                    'part_id' => $line['item_type'] === CheckoutItem::TYPE_PART ? $line['id'] : null,
                    'checkout_type' => CheckoutItem::ISSUE,
                    'qty' => $line['qty'],
                    'purchase_request_id' => $purchase['id'],
                    // For what it was bought for.
                    'purpose' => $purchase['purpose'] ?? null,
                    'purpose_other' => $purchase['purpose_other'] ?? null,
                    'for_internal' => $purchase['for_internal'] ?? false,
                    'customer_name' => $purchase['customer_name'] ?? null,
                    'replaced_serial' => $purchase['replaced_serial'] ?? null,
                ])->all(),
            ], $actor, $outsideRequester);

            $checkout = $this->submit->handle($checkout, $actor);
            if ($checkout->status !== CheckoutRequest::STATUS_APPROVED) {
                throw ValidationException::withMessages(['hand_out' => __('asset.requests.nothing_to_hand_out')]);
            }
            // The lines are made in the order of the purchase's; parts by serial go with the pieces it names.
            foreach ($checkout->items()->orderBy('id')->get()->values() as $i => $item) {
                $this->fulfill->handle($item, $item->remaining(), $actor, $purchase['lines'][$i]['unit_ids'] ?? []);
            }

            return $checkout->refresh();
        });
    }
}
