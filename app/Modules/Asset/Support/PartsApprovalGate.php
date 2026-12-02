<?php

namespace App\Modules\Asset\Support;

use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Actions\TicketsAwaitingPartsApproval;
use Illuminate\Validation\ValidationException;

/**
 * A part for a job the customer pays for (outside a contract, or one without parts) is asked for
 * only after the customer approved the part change on the ticket. Lines bought on an approved
 * purchase request were decided then and are not held up.
 */
class PartsApprovalGate
{
    /**
     * @param  iterable<array{item_type?: string|null, ticket_id?: int|string|null, purchase_request_id?: int|string|null}>  $lines
     * @return array<int, string> ticket id => number, of those still waiting for the customer
     */
    public static function waiting(?int $requestTicketId, iterable $lines): array
    {
        if (! app(Modules::class)->enabled('service')) {
            return [];
        }
        $ids = [];
        foreach ($lines as $line) {
            if (($line['item_type'] ?? null) === CheckoutItem::TYPE_PART && empty($line['purchase_request_id'])) {
                $ids[] = (int) ($line['ticket_id'] ?? 0) ?: $requestTicketId;
            }
        }

        return app(TicketsAwaitingPartsApproval::class)->handle($ids);
    }

    /** The message for the form: which jobs wait for the customer. */
    public static function message(array $waiting): string
    {
        return __('asset.requests.parts_approval_missing', [
            'tickets' => implode(', ', $waiting),
        ]);
    }

    /** @throws ValidationException when a part line waits for the customer */
    public static function check(?int $requestTicketId, iterable $lines, string $key = 'items'): void
    {
        $waiting = self::waiting($requestTicketId, $lines);
        if ($waiting !== []) {
            throw ValidationException::withMessages([$key => self::message($waiting)]);
        }
    }
}
