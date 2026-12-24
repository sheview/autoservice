<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Models\PurchaseRequest;

/**
 * Where purchase requests of the current company stand, as plain arrays, for the company of the
 * checkout group that asked the central purchaser to buy (Platform\CrossTenant\SharedPurchases).
 */
class PurchaseRequestStatuses
{
    /**
     * @param  list<int>  $ids
     * @return array<int, array{request_no: string, status: string, reject_reason: string|null, needed_by: string|null,
     *     items: list<array{item_name: string, item_type: string|null, checkout_type: string, unit: string|null,
     *     qty_requested: int, qty_approved: int|null, qty_fulfilled: int, qty_registered: int, qty_received: int, qty_returned: int, due_return_date: null, status: string}>}>
     */
    public function handle(array $ids): array
    {
        return PurchaseRequest::query()
            ->whereKey($ids)
            ->get()
            ->mapWithKeys(fn (PurchaseRequest $request) => [$request->id => [
                'request_no' => $request->pr_no,
                'status' => $request->status,
                'reject_reason' => $request->status === PurchaseRequest::STATUS_REJECTED ? $request->decision_note : null,
                'needed_by' => $request->needed_by?->toDateString(),
                'items' => [[
                    'item_name' => $request->item_name,
                    'item_type' => $request->item_kind,
                    'checkout_type' => 'issue',
                    'unit' => $request->unit,
                    'qty_requested' => (int) $request->quantity,
                    'qty_approved' => null,
                    'qty_fulfilled' => (int) $request->qty_issued,
                    'qty_registered' => (int) $request->qty_registered,
                    'qty_received' => (int) $request->qty_received,
                    'qty_returned' => 0,
                    'due_return_date' => null,
                    'status' => $request->status,
                ]],
            ]])
            ->all();
    }
}
