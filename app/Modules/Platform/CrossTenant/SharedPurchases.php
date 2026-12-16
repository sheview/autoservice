<?php

namespace App\Modules\Platform\CrossTenant;

use App\Modules\Asset\Actions\CategoryNames;
use App\Modules\Asset\Actions\HandOutPurchase;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\OpenPurchaseRequests;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Platform\Models\CrossTenantLink;
use App\Modules\Platform\Support\Modules;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Central purchasing of the checkout group (CheckoutGroup::purchaser()): the other companies of
 * the group do not buy for themselves; their purchase requests are made in the purchaser company,
 * whose approver decides, whose buyers order and receive into its own stock, and who then hands
 * what came to the person who asked (an issue request there, made by name; SharedRequests shows
 * it to the asking company). A link remembers the asking company's ticket and person.
 */
class SharedPurchases
{
    public function __construct(
        private ShareGateway $gateway,
        private TenantContext $context,
        private Modules $modules,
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

    /**
     * Hands what a purchase asked for by another company brought to the person who asked: an
     * issue request here made by name (HandOutPurchase), which the asking company follows like
     * any request it made here (a link from its ticket to it).
     *
     * @param  array<string, mixed>  $lines  from PurchaseIssueLines
     */
    public function handOut(array $lines, User $actor, CrossTenantLink $asked): CheckoutRequest
    {
        return DB::transaction(function () use ($lines, $actor, $asked) {
            $checkout = app(HandOutPurchase::class)->handle($lines, $actor, "{$asked->created_by_name} ({$asked->sourceTenant?->name})");
            CrossTenantLink::create([
                ...$asked->only(['source_tenant_id', 'source_type', 'source_id', 'source_label', 'target_tenant_id', 'created_by_id', 'created_by_name']),
                'target_type' => CrossTenantLink::TARGET_CHECKOUT,
                'target_id' => $checkout->id,
                'target_label' => $checkout->request_no,
            ]);

            return $checkout;
        });
    }
}
