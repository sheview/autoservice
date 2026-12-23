<?php

namespace App\Modules\Platform\CrossTenant;

use App\Modules\Asset\Actions\CheckoutRequestStatuses;
use App\Modules\Asset\Actions\OpenOutsideCheckoutRequest;
use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\PurchaseRequestStatuses;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Platform\Models\CrossTenantLink;
use App\Modules\Platform\Models\TenantShare;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Support\Collection;

/**
 * Asking another company for parts and assets through a share, and following what became of it.
 *
 * The request is made in the owner company (B) as an issue/loan request of an outside person,
 * which B's approver decides on and B's store hands out as usual. A link remembers the ticket of
 * the asking company (A) it is for: A reads where the request stands through the link (it asked;
 * no share needed any more), and B sees who asked and for which job.
 */
class SharedRequests
{
    /** A request in these is done with: nothing more will come of it. */
    public const FINISHED = [CheckoutRequest::STATUS_CLOSED, CheckoutRequest::STATUS_REJECTED, CheckoutRequest::STATUS_CANCELLED];

    /**
     * A purchase in these is done with: all of it in the purchaser's stock (the asker then asks for
     * it there like for any of its stock, a request of its own), or not bought.
     */
    public const PURCHASE_FINISHED = [PurchaseRequest::STATUS_REGISTERED, PurchaseRequest::STATUS_ISSUED, PurchaseRequest::STATUS_COMPLETED, PurchaseRequest::STATUS_REJECTED, PurchaseRequest::STATUS_CANCELLED];

    public function __construct(
        private ShareGateway $gateway,
        private TenantContext $context,
        private OpenOutsideCheckoutRequest $openRequest,
        private CheckoutRequestStatuses $statuses,
    ) {}

    /**
     * Makes the request in $target for the user's ticket (of the company they work in).
     *
     * @param  array{id: int, ticket_no: string}|null  $ticket
     * @param  array{purpose?: string|null, needed_by?: string|null, borrower_phone?: string|null, items: list<array<string, mixed>>}  $data
     */
    public function request(User $user, Tenant $target, ?array $ticket, array $data): CrossTenantLink
    {
        $from = $this->context->tenant();
        $abilities = collect($data['items'])
            ->map(fn (array $item) => $item['item_type'] === CheckoutItem::TYPE_PART ? 'parts.request' : 'assets.request')
            ->unique();
        foreach ($abilities as $ability) {
            abort_unless($this->gateway->targets($user, $ability)->contains('id', $target->id), 403);
        }

        $requester = "{$user->name} ({$from->name})";
        $request = $this->gateway->run($user, $target, $abilities->first(), fn (TenantShare $share) => $this->openRequest->handle(
            $requester,
            [...$data, 'purpose' => trim(($ticket ? __('platform.shares.for_ticket', ['no' => $ticket['ticket_no'], 'company' => $from->name]).' ' : '').($data['purpose'] ?? ''))],
            array_map('intval', $share->branch_ids),
        ));

        return CrossTenantLink::create([
            'source_tenant_id' => $from->id,
            'source_type' => CrossTenantLink::SOURCE_TICKET,
            'source_id' => $ticket['id'] ?? null,
            'source_label' => $ticket['ticket_no'] ?? null,
            'target_tenant_id' => $target->id,
            'target_type' => CrossTenantLink::TARGET_CHECKOUT,
            'target_id' => $request->id,
            'target_label' => $request->request_no,
            'created_by_id' => $user->id,
            'created_by_name' => $user->name,
        ]);
    }

    /**
     * Requests made in other companies for a ticket of the company being worked in, as they stand.
     *
     * @return list<array<string, mixed>>
     */
    public function forTicket(int $ticketId): array
    {
        return $this->withStatus(CrossTenantLink::query()
            ->where('source_tenant_id', $this->context->id())
            ->where('source_type', CrossTenantLink::SOURCE_TICKET)
            ->where('source_id', $ticketId)
            ->whereIn('target_type', [CrossTenantLink::TARGET_CHECKOUT, CrossTenantLink::TARGET_PURCHASE])
            ->get());
    }

    /**
     * The latest requests the user made in other companies from the company being worked in.
     *
     * @return list<array<string, mixed>>
     */
    public function madeBy(User $user, int $limit = 20): array
    {
        return $this->madeHere($user->id, $limit);
    }

    /**
     * The latest requests and purchases asked of other companies from the company being worked
     * in: by one person, or (null) by anyone of it.
     *
     * @return list<array<string, mixed>>
     */
    public function madeHere(?int $userId, int $limit = 50): array
    {
        return $this->withStatus(CrossTenantLink::query()
            ->where('source_tenant_id', $this->context->id())
            ->when($userId !== null, fn ($q) => $q->where('created_by_id', $userId))
            ->whereIn('target_type', [CrossTenantLink::TARGET_CHECKOUT, CrossTenantLink::TARGET_PURCHASE])
            ->latest('id')
            ->limit($limit)
            ->get());
    }

    /** Whether a row of madeHere() is done with: nothing more will come of it. */
    public static function finished(array $row): bool
    {
        return $row['status'] === null
            || in_array($row['status'], $row['type'] === 'purchase' ? self::PURCHASE_FINISHED : self::FINISHED, true);
    }

    /**
     * What the user still waits for from other companies of the group, for their "my work": their
     * requests not decided on yet or approved and not all handed out, and the things they borrowed
     * there and have not given back (with the day to return them).
     *
     * @return array{requests: list<array{id: int, company: string|null, request_no: string|null, ticket_no: string|null, step: string,
     *     date: string, needed: bool, items: string}>, loans: list<array{key: string, link_id: int, company: string|null, request_no: string|null,
     *     item_name: string, qty: int, unit: string|null, due: string}>}
     */
    public function waitingFor(User $user): array
    {
        $links = $this->withStatus(CrossTenantLink::query()
            ->where('source_tenant_id', $this->context->id())
            ->where('created_by_id', $user->id)
            ->whereIn('target_type', [CrossTenantLink::TARGET_CHECKOUT, CrossTenantLink::TARGET_PURCHASE])
            ->where('created_at', '>=', now()->subYear())
            ->latest('id')
            ->limit(200)
            ->get());
        $open = array_filter($links, fn (array $link) => ! self::finished($link));

        $requests = [];
        $loans = [];
        foreach ($open as $link) {
            $waiting = $link['type'] === 'purchase'
                ? match ($link['status']) {
                    PurchaseRequest::STATUS_PENDING => 'purchase_pending',
                    PurchaseRequest::STATUS_APPROVED, PurchaseRequest::STATUS_ORDERED => 'purchase_ordered',
                    default => 'purchase_arrived',
                }
            : match ($link['status']) {
                CheckoutRequest::STATUS_PENDING => 'pending',
                CheckoutRequest::STATUS_APPROVED, CheckoutRequest::STATUS_PARTIAL => 'approved',
                default => null,
            };
            if ($waiting !== null) {
                $requests[] = [
                    'id' => $link['id'],
                    'company' => $link['company'],
                    'request_no' => $link['request_no'],
                    'ticket_no' => $link['ticket_no'],
                    'step' => $waiting,
                    'date' => $link['needed_by'] ?? substr($link['at_local'], 0, 10),
                    'needed' => $link['needed_by'] !== null,
                    'items' => collect($link['items'])->map(fn (array $item) => "{$item['item_name']} × {$item['qty_requested']}")->implode(', '),
                ];
            }
            foreach ($link['items'] as $index => $item) {
                $out = $item['qty_fulfilled'] - $item['qty_returned'];
                if ($link['type'] === 'checkout' && $item['checkout_type'] === CheckoutItem::LOAN && $out > 0 && $item['due_return_date'] !== null) {
                    $loans[] = [
                        'key' => "{$link['id']}-{$index}",
                        'link_id' => $link['id'],
                        'company' => $link['company'],
                        'request_no' => $link['request_no'],
                        'item_name' => $item['item_name'],
                        'qty' => $out,
                        'unit' => $item['unit'],
                        'due' => $item['due_return_date'],
                    ];
                }
            }
        }

        return ['requests' => $requests, 'loans' => $loans];
    }

    /**
     * Of these tickets of the company being worked in, those with a request in another company not
     * finished yet (not ready to close: what was asked for there has not all come and gone).
     *
     * @param  list<int>  $ticketIds
     * @return list<int>
     */
    public function unfinishedTickets(array $ticketIds): array
    {
        if ($ticketIds === []) {
            return [];
        }

        return collect($this->withStatus(CrossTenantLink::query()
            ->where('source_tenant_id', $this->context->id())
            ->where('source_type', CrossTenantLink::SOURCE_TICKET)
            ->whereIn('source_id', $ticketIds)
            ->whereIn('target_type', [CrossTenantLink::TARGET_CHECKOUT, CrossTenantLink::TARGET_PURCHASE])
            ->get()))
            ->reject(fn (array $link) => self::finished($link))
            ->pluck('ticket_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * For a request of the company being worked in: which company asked, by whom, for which job.
     *
     * @return array{company: string|null, ticket_no: string|null, by: string|null}|null
     */
    public function askedBy(int $requestId): ?array
    {
        $link = CrossTenantLink::query()
            ->with('sourceTenant')
            ->where('target_tenant_id', $this->context->id())
            ->where('target_type', CrossTenantLink::TARGET_CHECKOUT)
            ->where('target_id', $requestId)
            ->first();

        return $link ? ['company' => $link->sourceTenant?->name, 'ticket_no' => $link->source_label, 'by' => $link->created_by_name] : null;
    }

    /**
     * The links with their requests as they stand, read inside each owner company.
     *
     * @param  Collection<int, CrossTenantLink>  $links
     * @return list<array<string, mixed>>
     */
    private function withStatus(Collection $links): array
    {
        $links->load('targetTenant');
        $ids = fn (Collection $group, string $type) => $group->where('target_type', $type)->pluck('target_id')->map(fn ($id) => (int) $id)->values()->all();
        $byCompany = $links->groupBy('target_tenant_id')->map(fn (Collection $group) => $this->context->run(
            $group->first()->targetTenant,
            fn () => [
                CrossTenantLink::TARGET_CHECKOUT => $this->statuses->handle($ids($group, CrossTenantLink::TARGET_CHECKOUT)),
                CrossTenantLink::TARGET_PURCHASE => ($purchases = $ids($group, CrossTenantLink::TARGET_PURCHASE)) !== []
                    ? app(PurchaseRequestStatuses::class)->handle($purchases) : [],
            ],
        ));

        return $links->map(fn (CrossTenantLink $link) => [
            'id' => $link->id,
            'type' => $link->target_type === CrossTenantLink::TARGET_PURCHASE ? 'purchase' : 'checkout',
            'ticket_id' => $link->source_id === null ? null : (int) $link->source_id,
            'company' => $link->targetTenant?->name,
            'ticket_no' => $link->source_label,
            'request_no' => $link->target_label,
            'by' => $link->created_by_name,
            'at' => $link->created_at->toIso8601String(),
            'at_local' => $link->created_at->timezone(config('app.timezone'))->toDateString(),
            ...($byCompany[$link->target_tenant_id][$link->target_type][$link->target_id] ?? ['status' => null, 'items' => []]),
        ])->values()->all();
    }
}
