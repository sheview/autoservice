<?php

namespace App\Modules\Contract\Actions;

use App\Modules\Contract\Models\Contract;

/**
 * The service window and SLA of contracts, by id, whatever their status or period: for the
 * Service module working out the SLA of tickets already on a contract.
 */
class ContractTerms
{
    /**
     * @param  list<int>  $ids
     * @return array<int, array{service_window: string, slas: array<string, array{response_minutes: int, resolve_minutes: int}>}>
     */
    public function handle(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Contract::withTrashed()->with('slas')->whereKey(array_values(array_unique($ids)))->get()
            ->mapWithKeys(fn (Contract $contract) => [$contract->id => [
                'service_window' => $contract->service_window,
                'slas' => $contract->slas->mapWithKeys(fn ($sla) => [$sla->priority => [
                    'response_minutes' => $sla->response_minutes,
                    'resolve_minutes' => $sla->resolve_minutes,
                ]])->all(),
            ]])
            ->all();
    }
}
