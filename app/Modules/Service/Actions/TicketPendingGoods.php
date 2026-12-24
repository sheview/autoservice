<?php

namespace App\Modules\Service\Actions;

use App\Modules\Asset\Actions\CheckoutLinesToHandOut;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\PurchasesOfTicket;
use App\Modules\Platform\CrossTenant\SharedRequests;
use App\Modules\Platform\Support\Modules;

/**
 * What a job still waits for, shown before it is closed and as the reason to put it on hold:
 *   purchasing  asked to be bought, not in stock yet
 *   collect     bought and in stock, nobody asked to take it out
 *   hand_out    on an issue/loan request, not handed out yet
 * Also at the other companies of the checkout group.
 */
class TicketPendingGoods
{
    public function __construct(
        private Modules $modules,
        private PurchasesOfTicket $purchases,
        private CheckoutLinesToHandOut $checkouts,
        private GoodsToCollect $toCollect,
        private SharedRequests $shared,
    ) {}

    /** @return list<array{step: string, no: string|null, item: string, company: string|null}> */
    public function handle(int $ticketId, User $user): array
    {
        $row = fn (string $step, ?string $no, string $item, int $qty, ?string $unit, ?string $company = null) => [
            'step' => $step, 'no' => $no, 'item' => trim("{$item} × {$qty} {$unit}"), 'company' => $company,
        ];
        $pending = [];

        if ($this->modules->enabled('inventory')) {
            foreach ($this->purchases->handle($ticketId, $user) as $purchase) {
                if ($purchase['to_come'] > 0) {
                    $pending[] = $row('purchasing', $purchase['pr_no'], $purchase['item_name'], $purchase['to_come'], $purchase['unit']);
                }
            }
        }
        foreach ($this->toCollect->handle($ticketId, $user) as $goods) {
            if ($goods['for_ticket']) {
                $pending[] = $row('collect', $goods['pr_no'], $goods['item_name'], $goods['qty'], $goods['unit'], $goods['company']);
            }
        }
        if ($this->modules->enabled('asset')) {
            foreach ($this->checkouts->handle($ticketId) as $line) {
                $pending[] = $row('hand_out', $line['request_no'], $line['item_name'], $line['qty'], $line['unit']);
            }
        }
        foreach ($this->shared->forTicket($ticketId) as $request) {
            if (SharedRequests::finished($request)) {
                continue;
            }
            foreach ($request['items'] as $item) {
                // A purchase waits for what is not in stock yet; the rest is counted above (collect, hand_out).
                $left = $item['qty_requested'] - ($item['qty_registered'] ?? $item['qty_fulfilled'] ?? 0);
                if ($left > 0) {
                    $pending[] = $row($request['type'] === 'purchase' ? 'purchasing' : 'hand_out', $request['request_no'], $item['item_name'], $left, $item['unit'] ?? null, $request['company']);
                }
            }
        }

        return $pending;
    }
}
