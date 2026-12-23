<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\PurchaseRequest;
use Illuminate\Support\Facades\DB;

/**
 * The requests that took out what these purchases brought are closed (whoever asked has the
 * goods): a purchase all handed out is completed on its own. One with something still to come or
 * to hand out stays as it is, until the last request is closed.
 */
class CompletePurchases
{
    public function __construct(private LogPurchaseEvent $logEvent) {}

    /** @param  list<int>  $ids */
    public function handle(array $ids, ?User $actor, string $requestNo): void
    {
        DB::transaction(function () use ($ids, $actor, $requestNo) {
            $requests = PurchaseRequest::query()->whereKey($ids)->where('status', PurchaseRequest::STATUS_ISSUED)->lockForUpdate()->get();
            foreach ($requests as $request) {
                $request->update(['status' => PurchaseRequest::STATUS_COMPLETED]);
                $this->logEvent->handle($request, 'complete', PurchaseRequest::STATUS_ISSUED, $actor,
                    __('inventory.purchase_requests.completed_note', ['no' => $requestNo]));
            }
        });
    }
}
