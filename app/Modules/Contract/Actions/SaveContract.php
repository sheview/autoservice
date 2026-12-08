<?php

namespace App\Modules\Contract\Actions;

use App\Modules\Contract\Events\ContractTermsChanged;
use App\Modules\Contract\Models\Contract;
use Illuminate\Support\Facades\DB;

/**
 * Creates or updates a contract and its SLA rows.
 * Moving the end date re-arms the "about to expire" e-mail. A new service window or SLA is
 * followed by the contract's open tickets (ContractTermsChanged).
 */
class SaveContract
{
    /**
     * @param  array<string, mixed>  $data  validated; value in satang;
     *                                      slas = [priority => ['response_minutes' => int, 'resolve_minutes' => int]] (missing priority = no SLA)
     */
    public function handle(?Contract $contract, array $data): Contract
    {
        return DB::transaction(function () use ($contract, $data) {
            $contract ??= new Contract;
            $slas = $data['slas'] ?? [];
            unset($data['slas']);

            $before = $contract->exists ? $this->terms($contract) : null;
            $contract->fill($data);
            if ($contract->exists && $contract->isDirty('ends_on')) {
                $contract->expiry_notified_at = null;
            }
            $contract->save();

            $contract->slas()->whereNotIn('priority', array_keys($slas))->delete();
            foreach ($slas as $priority => $sla) {
                $contract->slas()->updateOrCreate(['priority' => $priority], $sla);
            }

            if ($before !== null && $before !== $this->terms($contract)) {
                ContractTermsChanged::dispatch($contract->id);
            }

            return $contract;
        });
    }

    /** @return array{0: string|null, 1: array<string, array{int, int}>} */
    private function terms(Contract $contract): array
    {
        return [
            $contract->service_window,
            $contract->slas()->orderBy('priority')->get()
                ->mapWithKeys(fn ($sla) => [$sla->priority => [$sla->response_minutes, $sla->resolve_minutes]])->all(),
        ];
    }
}
