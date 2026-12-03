<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Identity\Models\User;

/**
 * Approved issue/loan requests still waiting to be handed out, for the "my work" of whoever hands
 * things out (asset-checkouts.fulfill, within its scope; e.g. purchasing and the helpdesk): the
 * "to hand out" tab, by the day the things are needed (else the day it was approved).
 *
 * A request belongs to the one who approved it: only they get it. One approved automatically, or by
 * someone who may not hand things out (or is no longer active), goes to everyone who may.
 */
class CheckoutsToHandOut
{
    public const LIMIT = 100;

    public function __construct(private SearchCheckoutRequests $search) {}

    /**
     * @return list<array{id: int, ulid: string, request_no: string, borrower: string|null, items: string,
     *     date: string, needed: bool}> date = the day needed (needed true), else the day approved
     */
    public function handle(User $user): array
    {
        if (! $user->can('asset-checkouts.fulfill')) {
            return [];
        }
        $tz = config('app.timezone');

        $requests = $this->search->handle($user, ['tab' => 'fulfill', 'sort' => 'needed_by', 'direction' => 'asc'])
            ->limit(self::LIMIT)
            ->get();

        // Approvers who hand out themselves: their requests are theirs alone.
        $approverIds = $requests->where('auto_approved', false)->pluck('approved_by')->filter()->unique()
            ->reject(fn ($id) => (int) $id === (int) $user->id);
        $handOutThemselves = User::query()->whereIn('id', $approverIds)->where('is_active', true)->get()
            ->filter(fn (User $approver) => $approver->can('asset-checkouts.fulfill'))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $requests
            ->reject(fn (CheckoutRequest $request) => ! $request->auto_approved && $request->approved_by !== null
                && (int) $request->approved_by !== (int) $user->id && in_array((int) $request->approved_by, $handOutThemselves, true))
            ->map(fn (CheckoutRequest $request) => [
                'id' => $request->id,
                'ulid' => $request->ulid,
                'request_no' => $request->request_no,
                'borrower' => $request->borrower_name,
                // What is still to give, in short.
                'items' => $request->items
                    ->whereIn('status', [CheckoutItem::STATUS_APPROVED, CheckoutItem::STATUS_PARTIAL])
                    ->map(fn (CheckoutItem $item) => trim("{$item->item_name} × ".$item->remaining().' '.($item->unit ?? '')))
                    ->implode(', '),
                'date' => $request->needed_by?->toDateString() ?? ($request->approved_at ?? $request->created_at)->timezone($tz)->toDateString(),
                'needed' => $request->needed_by !== null,
            ])
            ->values()
            ->all();
    }
}
