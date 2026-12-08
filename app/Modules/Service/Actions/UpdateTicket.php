<?php

namespace App\Modules\Service\Actions;

use App\Modules\Contract\Actions\ContractTerms;
use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Models\TicketEvent;
use App\Modules\Service\Support\TicketSla;
use Illuminate\Support\Facades\DB;

/**
 * Edits the details of an open ticket, and its device when that is not in the system (described
 * by hand when the ticket was opened). A new priority takes that priority's SLA from the
 * ticket's contract (the default SLA out of contract) and moves the due times.
 */
class UpdateTicket
{
    public const DEVICE_FIELDS = ['device_name', 'device_brand', 'device_model', 'device_serial', 'device_serial_unknown', 'device_location', 'device_ip'];

    public const FIELDS = ['title', 'description', 'priority', 'source', 'contact_name', 'contact_phone', ...self::DEVICE_FIELDS];

    public function __construct(
        private ContractTerms $contractTerms,
        private TicketSla $sla,
        private RecordTicketEvent $recordEvent,
    ) {}

    /**
     * @param  array<string, mixed>  $data  validated, keys of FIELDS
     */
    public function handle(Ticket $ticket, array $data, User $actor): Ticket
    {
        return DB::transaction(function () use ($ticket, $data, $actor) {
            // A registered device's facts come from its asset: not changed here.
            $fields = $ticket->asset_id === null ? self::FIELDS : array_diff(self::FIELDS, self::DEVICE_FIELDS);
            $ticket->fill(collect($data)->only($fields)->all());
            $changed = array_keys($ticket->getDirty());

            if ($ticket->isDirty('priority')) {
                $contract = $ticket->contract_id === null ? null
                    : ($this->contractTerms->handle([(int) $ticket->contract_id])[$ticket->contract_id] ?? null);
                $this->sla->applyTerms($ticket, $contract);
            }

            $ticket->save();

            if ($changed !== []) {
                $this->recordEvent->handle($ticket, TicketEvent::TYPE_UPDATED, $actor, [
                    'body' => collect($changed)->map(fn ($field) => __("service.fields.{$field}"))->join(', '),
                ]);
            }

            return $ticket;
        });
    }
}
