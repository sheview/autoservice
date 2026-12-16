<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Policies\PurchaseRequestPolicy;
use App\Modules\Inventory\Support\PurchaseWorkflow;

/**
 * Purchase requests waiting on the user, for their "my work": to decide on (approvers,
 * purchase-requests.approve) and, once approved, to order, to receive and to register what came
 * (the buyers — purchasing, purchase-requests.receive), each within its scope. Dated by the day
 * the things are needed, else the day it was asked for.
 */
class PurchasesToHandle
{
    public const LIMIT = 100;

    /**
     * What is left to do on each: step = approve | order | receive | register.
     *
     * @return list<array{id: int, ulid: string, pr_no: string, title: string, step: string, date: string, needed: bool}>
     */
    public function handle(User $user): array
    {
        if ($user->customer_id !== null || ! ($user->can('purchase-requests.approve') || $user->can('purchase-requests.receive'))) {
            return [];
        }
        $policy = app(PurchaseRequestPolicy::class);
        $tz = config('app.timezone');

        return PurchaseRequest::query()
            ->whereIn('status', [...PurchaseRequest::OPEN_STATUSES, PurchaseRequest::STATUS_RECEIVED])
            ->orderByRaw('needed_by is null')
            ->orderBy('needed_by')
            ->orderBy('id')
            ->limit(self::LIMIT)
            ->get()
            ->map(function (PurchaseRequest $request) use ($user, $policy) {
                $step = match (true) {
                    $request->status === PurchaseRequest::STATUS_PENDING => $policy->approves($user, $request) ? 'approve' : null,
                    PurchaseWorkflow::registrable($request) && $policy->buys($user, $request) => 'register',
                    $request->status === PurchaseRequest::STATUS_APPROVED => $policy->buys($user, $request) ? 'order' : null,
                    PurchaseWorkflow::receivable($request) => $policy->buys($user, $request) ? 'receive' : null,
                    default => null,
                };

                return $step === null ? null : [$request, $step];
            })
            ->filter()
            ->map(fn (array $pair) => [
                'id' => $pair[0]->id,
                'ulid' => $pair[0]->ulid,
                'pr_no' => $pair[0]->pr_no,
                'title' => trim("{$pair[0]->item_name} × {$pair[0]->quantity} ".($pair[0]->unit ?? '')),
                'step' => $pair[1],
                'date' => $pair[0]->needed_by?->toDateString() ?? $pair[0]->created_at->timezone($tz)->toDateString(),
                'needed' => $pair[0]->needed_by !== null,
            ])
            ->values()
            ->all();
    }
}
