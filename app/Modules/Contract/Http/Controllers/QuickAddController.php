<?php

namespace App\Modules\Contract\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Contract\Actions\AddContractAssets;
use App\Modules\Contract\Actions\SaveContract;
use App\Modules\Contract\Actions\SaveCustomer;
use App\Modules\Contract\Http\Requests\QuickContractRequest;
use App\Modules\Contract\Http\Requests\QuickCustomerRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Adds a customer or a project without leaving the form being filled in (opening a ticket).
 */
class QuickAddController extends Controller
{
    public function customer(QuickCustomerRequest $request, SaveCustomer $saveCustomer): RedirectResponse
    {
        $saveCustomer->handle(null, $request->customerData());

        return back()->with('success', __('contract.customers.created'));
    }

    public function contract(QuickContractRequest $request, SaveContract $saveContract, AddContractAssets $addAssets): RedirectResponse
    {
        $assetId = $request->integer('asset_id');
        if ($assetId) {
            Gate::authorize('assets.view');
        }

        DB::transaction(function () use ($request, $saveContract, $addAssets, $assetId) {
            $contract = $saveContract->handle(null, $request->contractData());
            if ($assetId) {
                $addAssets->handle($contract, [$assetId]);
            }
        });

        return back()->with('success', __('contract.contracts.created'));
    }
}
