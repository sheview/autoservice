<?php

namespace App\Modules\Contract\Actions;

use App\Modules\Contract\Models\Contract;
use App\Modules\Contract\Support\ContractScope;
use App\Modules\Identity\Models\User;

/**
 * The projects (contracts) that have assets, to pick assets by project (e.g. printing labels):
 * only those the user may see (contracts.view, ContractScope), cancelled ones left out,
 * newest end date first.
 */
class ProjectsWithAssets
{
    /**
     * @return list<array{id: int, customer_id: int, label: string}>
     */
    public function handle(User $user): array
    {
        if (! $user->can('contracts.view')) {
            return [];
        }

        return ContractScope::contracts(Contract::query(), $user)
            ->where('status', '!=', Contract::STATUS_CANCELLED)
            ->whereHas('contractAssets')
            ->orderByDesc('ends_on')
            ->orderBy('contract_no')
            ->get(['id', 'customer_id', 'contract_no', 'title'])
            ->map(fn (Contract $contract) => [
                'id' => $contract->id,
                'customer_id' => (int) $contract->customer_id,
                'label' => $contract->contract_no.' · '.$contract->title,
            ])
            ->all();
    }
}
