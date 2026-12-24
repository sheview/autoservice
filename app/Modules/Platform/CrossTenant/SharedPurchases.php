<?php

namespace App\Modules\Platform\CrossTenant;

use App\Modules\Asset\Actions\CategoryNames;
use App\Modules\Asset\Actions\IssuePurchaseToTicket;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\CollectablePurchases;
use App\Modules\Inventory\Actions\OpenPurchaseRequests;
use App\Modules\Inventory\Events\PurchaseStocked;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Platform\Models\CrossTenantLink;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Actions\TellGoodsArrived;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Central purchasing of the checkout group (CheckoutGroup::purchaser()): the other companies of
 * the group do not buy for themselves; their purchase requests are made in the purchaser company,
 * whose approver decides, whose buyers order and receive into its own stock. The person who asked
 * then takes it out for their job from its ticket page (collect()), or asks that company for it like
 * for any of its stock (SharedRequests). A link remembers the
 * asking company's ticket and person.
 */
class SharedPurchases
{
    public function __construct(
        private ShareGateway $gateway,
        private TenantContext $context,
        private Modules $modules,
        private SharedRequests $requests,
    ) {}

    /**
     * The company the user's purchase requests go to, when the company they work in buys through
     * another one of its group; null = it buys for itself.
     */
    public function purchaserFor(User $user): ?Tenant
    {
        $purchaser = CheckoutGroup::purchaser();
        if ($purchaser === null || $purchaser->id === $this->context->id()) {
            return null;
        }

        return $this->gateway->targets($user, CheckoutGroup::PURCHASE)->contains('id', $purchaser->id) ? $purchaser : null;
    }

    /**
     * Makes the purchase requests in the purchaser company, one per item (as the form does), and
     * links each to the ticket of the asking company it is for.
     *
     * @param  array<string, mixed>  $shared  what the items share (reason, needed_by, ...), as validated here
     * @param  list<array<string, mixed>>  $items  each item, as validated here
     * @param  array<int, string>  $tickets  ticket id => ticket number, of the tickets the items name (this company's)
     * @param  string|null  $project  the name of the project (contract) here it is for
     * @param  list<UploadedFile>  $files  quotations
     * @return list<CrossTenantLink>
     */
    public function request(User $user, array $shared, array $items, array $tickets, ?string $project, array $files = []): array
    {
        $purchaser = $this->purchaserFor($user);
        abort_if($purchaser === null, 403);
        $from = $this->context->tenant();
        $requester = "{$user->name} ({$from->name})";
        // The categories go by name: the purchaser's own of the same name, if it has one.
        $categories = $this->modules->enabled('asset') ? app(CategoryNames::class)->handle(true) : [];

        return DB::transaction(function () use ($user, $purchaser, $from, $requester, $shared, $items, $tickets, $project, $files, $categories) {
            $opened = $this->gateway->run($user, $purchaser, CheckoutGroup::PURCHASE, function () use ($shared, $items, $tickets, $project, $files, $categories, $from, $requester) {
                $theirs = $this->modules->enabled('asset') ? array_flip(app(CategoryNames::class)->handle()) : [];
                $about = collect([
                    __('platform.purchases.for_company', ['company' => $from->name]),
                    $project ? __('platform.purchases.project', ['project' => $project]) : null,
                ])->filter()->implode(' · ');

                return app(OpenPurchaseRequests::class)->handle(
                    [...$shared, 'contract_id' => null, 'checkout_request_id' => null,
                        'reason' => trim($about."\n".($shared['reason'] ?? ''))],
                    array_map(fn (array $item) => [
                        ...$item,
                        'ticket_id' => null,
                        'asset_category_id' => $theirs[$categories[(int) ($item['asset_category_id'] ?? 0)] ?? ''] ?? null,
                        // The job is the asking company's: its ticket number goes with the item.
                        'description' => trim((isset($tickets[(int) ($item['ticket_id'] ?? 0)])
                            ? __('platform.shares.for_ticket', ['no' => $tickets[(int) $item['ticket_id']], 'company' => $from->name])."\n" : '').($item['description'] ?? '')) ?: null,
                    ], $items),
                    null,
                    $files,
                    $requester,
                );
            });

            return array_map(fn (PurchaseRequest $pr, array $item) => CrossTenantLink::create([
                'source_tenant_id' => $from->id,
                'source_type' => CrossTenantLink::SOURCE_TICKET,
                'source_id' => isset($tickets[(int) ($item['ticket_id'] ?? 0)]) ? (int) $item['ticket_id'] : null,
                'source_label' => $tickets[(int) ($item['ticket_id'] ?? 0)] ?? null,
                'target_tenant_id' => $purchaser->id,
                'target_type' => CrossTenantLink::TARGET_PURCHASE,
                'target_id' => $pr->id,
                'target_label' => $pr->pr_no,
                'created_by_id' => $user->id,
                'created_by_name' => $user->name,
            ]), $opened, $items);
        });
    }

    /**
     * Bought by the purchaser for a ticket of the company being worked in (or for the user, who named
     * no ticket) and in its stock, not asked for yet: what the ticket page offers to take out.
     *
     * @return list<array{link: int, company: string, pr_no: string, item_name: string, unit: string, qty: int, for_ticket: bool, customer_name: string|null}>
     */
    public function collectable(User $user, int $ticketId): array
    {
        $purchaser = $this->purchaserFor($user);
        $links = $purchaser === null ? collect() : $this->linksFor($user, $purchaser, [$ticketId]);
        if ($links->isEmpty()) {
            return [];
        }
        $rows = $this->gateway->run($user, $purchaser, CheckoutGroup::PURCHASE,
            fn () => app(CollectablePurchases::class)->handle(null, null, $links->pluck('target_id')->map(fn ($id) => (int) $id)->all()));

        return $links->filter(fn (CrossTenantLink $link) => isset($rows[$link->target_id]))->map(fn (CrossTenantLink $link) => [
            'link' => $link->id,
            'company' => $purchaser->name,
            ...collect($rows[$link->target_id])->only(['pr_no', 'item_name', 'unit', 'qty', 'customer_name'])->all(),
            'for_ticket' => $link->source_id !== null,
        ])->values()->all();
    }

    /**
     * The same for the user's "my work": bought for any of these tickets, or asked for by the user.
     *
     * @param  list<int>  $ticketIds
     * @return list<array{link: int, company: string, pr_no: string, item_name: string, unit: string, qty: int, ticket_id: int|null, received_on: string|null}>
     */
    public function toCollect(User $user, array $ticketIds): array
    {
        $purchaser = $this->purchaserFor($user);
        $links = $purchaser === null ? collect() : $this->linksFor($user, $purchaser, $ticketIds, any: true);
        if ($links->isEmpty()) {
            return [];
        }
        $rows = $this->gateway->run($user, $purchaser, CheckoutGroup::PURCHASE,
            fn () => app(CollectablePurchases::class)->handle(null, null, $links->pluck('target_id')->map(fn ($id) => (int) $id)->all()));

        return $links->filter(fn (CrossTenantLink $link) => isset($rows[$link->target_id]))->map(fn (CrossTenantLink $link) => [
            'link' => $link->id,
            'company' => $purchaser->name,
            ...collect($rows[$link->target_id])->only(['pr_no', 'item_name', 'unit', 'qty', 'received_on'])->all(),
            'ticket_id' => $link->source_id === null ? null : (int) $link->source_id,
        ])->values()->all();
    }

    /** Bought here for another company and in stock now: whoever asked, and its technician, are told there. */
    public function tellArrived(PurchaseStocked $event): void
    {
        $link = $this->askedFor($event->purchaseRequestId);
        if ($link === null || $link->sourceTenant === null) {
            return;
        }
        $here = $this->context->tenant();

        $this->context->run($link->sourceTenant, function () use ($link, $event, $here) {
            if ($this->modules->enabled('service')) {
                app(TellGoodsArrived::class)->handle([
                    'no' => $event->prNo, 'item' => $event->itemName, 'qty' => $event->quantity, 'unit' => $event->unit, 'company' => $here->name,
                ], $link->source_id === null ? null : (int) $link->source_id, $link->created_by_id === null ? null : (int) $link->created_by_id,
                    $event->actorId, route('service.my-work'));
            }
        });
    }

    /**
     * Takes out what the purchaser bought, for a ticket of the company being worked in: a request in
     * the purchaser company tied to the purchase, approved already with it, for its store to hand out.
     *
     * @param  array{id: int, ticket_no: string}  $ticket  one the user may work on
     */
    public function collect(User $user, int $linkId, array $ticket): CrossTenantLink
    {
        $purchaser = $this->purchaserFor($user);
        abort_if($purchaser === null, 403);
        $link = $this->linksFor($user, $purchaser, [$ticket['id']])->firstWhere('id', $linkId);
        abort_if($link === null, 404);

        return DB::transaction(function () use ($user, $purchaser, $link, $ticket) {
            $purchase = $this->gateway->run($user, $purchaser, CheckoutGroup::PURCHASE,
                fn () => app(CollectablePurchases::class)->handle(null, null, [(int) $link->target_id], lock: true)[$link->target_id] ?? null);
            if ($purchase === null) {
                throw ValidationException::withMessages(['purchase' => __('asset.requests.purchase_not_collectable')]);
            }

            return $this->requests->request($user, $purchaser, $ticket, [
                'items' => IssuePurchaseToTicket::items($purchase, $ticket['ticket_no'], null),
            ]);
        });
    }

    /**
     * The purchases asked of $purchaser from here for the tickets, or by the user (without a ticket; $any: for any).
     *
     * @param  list<int>  $ticketIds
     * @return Collection<int, CrossTenantLink>
     */
    private function linksFor(User $user, Tenant $purchaser, array $ticketIds, bool $any = false): Collection
    {
        return CrossTenantLink::query()
            ->where('source_tenant_id', $this->context->id())
            ->where('source_type', CrossTenantLink::SOURCE_TICKET)
            ->where('target_tenant_id', $purchaser->id)
            ->where('target_type', CrossTenantLink::TARGET_PURCHASE)
            ->where(fn ($q) => $q->whereIn('source_id', $ticketIds)
                ->orWhere(fn ($q) => $q->when(! $any, fn ($q) => $q->whereNull('source_id'))->where('created_by_id', $user->id)))
            // All of them: CollectablePurchases cuts the list after leaving out those already handed out.
            ->latest('id')->get();
    }

    /**
     * For a purchase request of the company being worked in: the link of the company of the group
     * that asked for it, if one did.
     */
    public function askedFor(int $purchaseRequestId): ?CrossTenantLink
    {
        return CrossTenantLink::query()
            ->with('sourceTenant')
            ->where('target_tenant_id', $this->context->id())
            ->where('target_type', CrossTenantLink::TARGET_PURCHASE)
            ->where('target_id', $purchaseRequestId)
            ->first();
    }
}
