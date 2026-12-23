<?php

namespace App\Modules\Labeling\Actions;

use App\Modules\Contract\Actions\ContractsForAsset;
use App\Modules\Contract\Actions\CustomerLabelNames;
use App\Modules\Document\Support\ThaiDate;
use App\Modules\Platform\Support\Modules;
use App\Modules\Platform\Support\PublicUrl;
use App\Modules\Tenancy\Support\TenantContext;

/**
 * What is printed on each label, from the asset rows (AssetSummaries) the user may see. A detailed
 * label also carries the contract that covers the device (or the next one to start), with the
 * Buddhist-year period the customer reads on the sticker.
 */
class BuildLabels
{
    public function __construct(
        private QrSvg $qr,
        private CustomerLabelNames $customerNames,
        private ContractsForAsset $contractsForAsset,
        private Modules $modules,
        private TenantContext $context,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $assets  rows of AssetSummaries
     * @return list<array<string, mixed>>
     */
    public function handle(array $assets, bool $detailed): array
    {
        $contractOn = $this->modules->enabled('contract');
        // Short names where a customer has one: the label has little room.
        $customers = $contractOn ? collect($this->customerNames->handle()) : collect();

        return array_map(fn (array $asset) => [
            ...collect($asset)->only(['ulid', 'asset_code', 'name', 'category', 'serial_number', 'property_no', 'brand', 'model'])->all(),
            // Only the detailed label has room for it.
            'ip_address' => $detailed ? ($asset['ip_address'] ?? null) : null,
            'customer' => $customers[$asset['customer_id']] ?? null,
            'province' => $asset['branch_province'] ?? null,
            'contract' => $detailed && $contractOn ? $this->contract($asset['id']) : null,
            // The asset's QR page: staff signed in see everything, anyone else only what is public (with its key).
            'qr' => $this->qr->handle(PublicUrl::forTenant($this->context->tenant(), '/q/'.rawurlencode($asset['asset_code']).'?k='.$asset['public_key'])),
        ], $assets);
    }

    /**
     * @return array{title: string, contract_no: string, period: string}|null
     */
    private function contract(int $assetId): ?array
    {
        $contracts = collect($this->contractsForAsset->handle($assetId));
        $contract = $contracts->firstWhere('covering', true) ?? $contracts->firstWhere('phase', 'upcoming');

        return $contract === null ? null : [
            'title' => $contract['title'],
            'contract_no' => $contract['contract_no'],
            'period' => __('ui.labels.contract_period', [
                'from' => ThaiDate::long($contract['starts_on']),
                'to' => ThaiDate::long($contract['ends_on']),
            ]),
        ];
    }
}
