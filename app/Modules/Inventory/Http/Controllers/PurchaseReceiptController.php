<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Inventory\Actions\ReceivePurchase;
use App\Modules\Inventory\Actions\RegisterPurchaseReceipt;
use App\Modules\Inventory\Http\Requests\ReceivePurchaseForm;
use App\Modules\Inventory\Http\Requests\RegisterReceiptForm;
use App\Modules\Inventory\Models\PurchaseReceipt;
use App\Modules\Inventory\Models\PurchaseRequest;
use Illuminate\Http\RedirectResponse;

/**
 * The buyers' side of a purchase request once approved: record each delivery (some or all of it),
 * which goes into stock at once as an asset or a part. Whoever asked for it then takes it out on
 * an issue/loan request of their own, with its job ("เบิกต่อ"). A delivery recorded before this
 * that is not in the system yet is registered on its own.
 */
class PurchaseReceiptController extends Controller
{
    public function store(ReceivePurchaseForm $form, PurchaseRequest $purchaseRequest, ReceivePurchase $receive): RedirectResponse
    {
        $receipt = $receive->handle($purchaseRequest, $form->receiptData(), $form->user());

        return back()->with('success', __('inventory.purchase_requests.received', ['qty' => $receipt->quantity, 'unit' => $purchaseRequest->unit, 'no' => $purchaseRequest->pr_no]));
    }

    public function register(RegisterReceiptForm $form, PurchaseRequest $purchaseRequest, PurchaseReceipt $receipt, RegisterPurchaseReceipt $register): RedirectResponse
    {
        abort_unless($receipt->purchase_request_id === $purchaseRequest->id, 404);

        $receipt = $register->handle($receipt, $form->registerData(), $form->user());

        return back()->with('success', __("inventory.purchase_requests.registered.{$receipt->registered_as}", [
            'qty' => $receipt->quantity, 'unit' => $purchaseRequest->unit,
        ]));
    }
}
