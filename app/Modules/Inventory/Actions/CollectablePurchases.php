<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Inventory\Models\PurchaseRequest;
use Illuminate\Database\Eloquent\Builder;

/**
 * Bought goods that are in stock and nobody has asked to take out yet, ready to go to a job with
 * one press on its ticket page: the purchases made for the ticket, and those the person asked for
 * without naming one. Or ($ids) the ones given, e.g. asked for by another company of the checkout
 * group. The caller checks that the user may work on the ticket. With $lock the purchases stay
 * locked for the transaction, so two presses cannot both take the same goods.
 */
class CollectablePurchases
{
    public const LIMIT = 50;

    public function __construct(private PurchaseIssueLines $issueLines) {}

    /**
     * @param  list<int>|null  $ids
     * @return array<int, array{id: int, ulid: string, pr_no: string, item_name: string, unit: string, qty: int, for_ticket: bool, contract_id: int|null,
     *     purpose: string|null, purpose_other: string|null, for_internal: bool, customer_name: string|null, replaced_serial: string|null, ticket_id: int|null, received_on: string|null,
     *     lines: list<array{item_type: string, id: int, qty: int}>}> by purchase request id
     */
    public function handle(?int $ticketId, ?int $requesterId, ?array $ids = null, bool $lock = false): array
    {
        return PurchaseRequest::query()
            ->whereIn('status', PurchaseRequest::RECEIVING_STATUSES)
            ->whereColumn('qty_issued', '<', 'qty_registered')
            ->when($ids !== null, fn (Builder $q) => $q->whereKey($ids), fn (Builder $q) => $q->where(fn (Builder $q) => $q
                ->where('ticket_id', $ticketId)
                ->orWhere(fn (Builder $q) => $q->whereNull('ticket_id')->whereNotNull('requested_by')->where('requested_by', $requesterId))))
            ->latest('id')->limit(self::LIMIT)
            ->when($lock, fn (Builder $q) => $q->lockForUpdate())
            ->get()
            ->mapWithKeys(function (PurchaseRequest $request) use ($ticketId) {
                $lines = $this->issueLines->lines($request);

                return [$request->id => [
                    ...$request->only(['id', 'ulid', 'pr_no', 'item_name', 'unit', 'contract_id', 'purpose', 'purpose_other', 'for_internal', 'customer_name', 'replaced_serial', 'ticket_id']),
                    'received_on' => $request->received_at?->timezone(config('app.timezone'))->toDateString(),
                    'qty' => array_sum(array_column($lines, 'qty')),
                    'for_ticket' => $ticketId !== null && $request->ticket_id === $ticketId,
                    'lines' => $lines,
                ]];
            })
            ->filter(fn (array $row) => $row['qty'] > 0)
            ->all();
    }
}
