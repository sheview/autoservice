<?php

namespace App\Modules\Contract\Http\Requests;

use App\Modules\Contract\Actions\CoveringContracts;
use App\Modules\Contract\Models\Contract;

/**
 * A project (contract) added while opening a ticket, for a customer that has none running: the
 * rules of the contract form, in force today so that it covers the job. The rest (SLA, value, PM)
 * is filled in later on the contract's own page; until then the standard SLA applies.
 */
class QuickContractRequest extends ContractRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['status' => Contract::STATUS_ACTIVE, 'notify_days_before' => 60, 'parts_included' => true]);
    }

    public function rules(): array
    {
        return [
            'starts_on' => ['required', 'date', 'before_or_equal:today'],
            'ends_on' => ['required', 'date', 'after_or_equal:today'],
            // The device the job is about: it joins the project, or the project would not cover it.
            'asset_id' => ['nullable', 'integer'],
        ] + parent::rules();
    }

    public function after(): array
    {
        return [function ($validator) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if ($running = app(CoveringContracts::class)->handle($this->integer('customer_id'))[0] ?? null) {
                $validator->errors()->add('contract_no', __('contract.contracts.already_there', ['no' => $running['contract_no'], 'title' => $running['title']]));
            }
        }];
    }

    public function contractData(): array
    {
        return collect(parent::contractData())->except('asset_id')->all();
    }
}
