<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Identity\Models\User;

/**
 * Issue/loan requests waiting for a decision, for the "my work" of everyone who may approve them
 * (asset-checkouts.approve, within its scope; e.g. purchasing): on the list as soon as they are
 * sent, by the day the things are needed (else the day sent). Whoever approves one takes it
 * (CheckoutsToHandOut); the others no longer see it.
 */
class CheckoutsToApprove
{
    public const LIMIT = 100;

    public function __construct(private SearchCheckoutRequests $search) {}

    /**
     * @return list<array{id: int, ulid: string, request_no: string, borrower: string|null, items: string,
     *     date: string, needed: bool}> date = the day needed (needed true), else the day sent
     */
    public function handle(User $user): array
    {
        if (! $user->can('asset-checkouts.approve')) {
            return [];
        }
        $tz = config('app.timezone');

        return $this->search->handle($user, ['tab' => 'approve', 'sort' => 'needed_by', 'direction' => 'asc'])
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (CheckoutRequest $request) => [
                'id' => $request->id,
                'ulid' => $request->ulid,
                'request_no' => $request->request_no,
                'borrower' => $request->borrower_name,
                'items' => $request->items
                    ->map(fn (CheckoutItem $item) => trim("{$item->item_name} × {$item->qty_requested} ".($item->unit ?? '')))
                    ->implode(', '),
                'date' => $request->needed_by?->toDateString() ?? ($request->submitted_at ?? $request->created_at)->timezone($tz)->toDateString(),
                'needed' => $request->needed_by !== null,
            ])
            ->values()
            ->all();
    }
}
