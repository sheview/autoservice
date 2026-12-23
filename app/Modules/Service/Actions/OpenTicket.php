<?php

namespace App\Modules\Service\Actions;

use App\Modules\Asset\Actions\AssetDetails;
use App\Modules\Asset\Actions\AssetDevices;
use App\Modules\Contract\Actions\CoveringContracts;
use App\Modules\Document\Actions\AddAttachments;
use App\Modules\Identity\Actions\UserNames;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Actions\SendAlert;
use App\Modules\Platform\Support\AlertSender;
use App\Modules\Service\Http\Controllers\TicketController;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Models\TicketEvent;
use App\Modules\Service\Support\TicketSla;
use App\Modules\Service\Support\TicketViewLink;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opens a ticket: number, branch (from the asset), SLA copied from the covering contract,
 * due times, and the first timeline entries. With an assignee it starts as "assigned".
 * $assignOpener (the staff form): one who may work on tickets but not hand them out (a technician
 * opening a job to take things out for it) is given the job they open, not left "new" for the helpdesk.
 */
class OpenTicket
{
    public function __construct(
        private GenerateTicketNumber $generateNumber,
        private AssetDetails $assetDetails,
        private AssetDevices $assetDevices,
        private CoveringContracts $coveringContracts,
        private TicketSla $sla,
        private RecordTicketEvent $recordEvent,
        private UserNames $userNames,
        private NotifyTicketEvent $notify,
        private OpenTicketOfAsset $openTicketOfAsset,
    ) {}

    /**
     * @param  array{customer_id?: int|null, asset_id?: int|null, contract_id?: int|null, title: string,
     *     description?: string|null, priority: string, source: string, contact_name?: string|null,
     *     contact_phone?: string|null, assignee_id?: int|null, device_name?: string|null, device_brand?: string|null,
     *     device_model?: string|null, device_serial?: string|null, device_serial_unknown?: bool, device_location?: string|null,
     *     device_ip?: string|null}  $data
     *     validated (asset, contract and customer agree); the device fields describe a device that is not in the system
     * @param  list<UploadedFile>  $attachments  attached before the alert goes out, so it shows the photos
     */
    public function handle(User $actor, array $data, bool $assignOpener = false, array $attachments = []): Ticket
    {
        if ($assignOpener && empty($data['assignee_id']) && empty($data['assignee_role']) && empty($data['assignee_department_id']) && $actor->customer_id === null
            && ! $actor->can('tickets.assign') && $actor->can(TicketController::ASSIGNABLE_PERMISSION)) {
            $data['assignee_id'] = $actor->id;
        }

        return DB::transaction(function () use ($actor, $data, $attachments) {
            // One ticket at a time per device: the old one is closed (or cancelled) first. Under a lock
            // on the asset, for two people opening at once.
            if (isset($data['asset_id'])) {
                DB::table('assets')->where('tenant_id', $actor->tenant_id)->where('id', $data['asset_id'])->lockForUpdate()->first();
                if ($open = $this->openTicketOfAsset->handle($data['asset_id'], untilClosed: true)) {
                    throw ValidationException::withMessages(['asset_id' => __('service.tickets.asset_has_open', ['no' => $open->ticket_no])]);
                }
            }

            $asset = isset($data['asset_id']) ? ($this->assetDetails->handle([$data['asset_id']])[$data['asset_id']] ?? null) : null;

            $ticket = new Ticket(collect($data)->except(['assignee_id', 'assignee_role', 'assignee_department_id'])->all());
            if ($asset !== null) {
                $this->copyDevice($ticket, $asset['id']);
            }
            $ticket->ticket_no = $this->generateNumber->handle();
            $ticket->customer_id = $asset['customer_id'] ?? $data['customer_id'] ?? null;
            $ticket->branch_id = $asset['branch_id'] ?? $actor->branch_id;
            $ticket->reported_by = $actor->id;
            $ticket->created_at = now();
            $this->copySla($ticket, $actor);
            $ticket->save();

            $this->recordEvent->handle($ticket, TicketEvent::TYPE_CREATED, $actor, ['to_status' => Ticket::STATUS_NEW]);

            // To a person, or else to a department or a role (everyone in it sees the job; whoever starts it takes it).
            if (! empty($data['assignee_id']) || ! empty($data['assignee_role']) || ! empty($data['assignee_department_id'])) {
                app(AssignTicket::class)->handle($ticket, $data['assignee_id'] ?? null, $actor, $data['assignee_role'] ?? null, $data['assignee_department_id'] ?? null);
            }

            // A ticket from the portal needs someone to pick it up.
            if ($actor->customer_id !== null) {
                $this->notify->handle($ticket, 'opened', $actor);
            }

            app(AddAttachments::class)->handle($ticket, $attachments);

            // LINE / Telegram / e-mail of the company, if it wants them, with the photos of the device.
            app(SendAlert::class)->handle('ticket_opened', [
                'no' => $ticket->ticket_no,
                'title' => $ticket->title,
                'priority' => __("ui.tickets.priorities.{$ticket->priority}"),
                'contact' => $ticket->contact_name,
                'actor' => $actor->name,
            ], TicketViewLink::url($ticket), TicketViewLink::photoUrls($ticket, AlertSender::PHOTOS));

            return $ticket;
        });
    }

    /**
     * A registered asset: the job sheet keeps the device as it was when the job was opened, so nobody
     * types it again.
     */
    private function copyDevice(Ticket $ticket, int $assetId): void
    {
        $device = $this->assetDevices->handle([$assetId])[$assetId] ?? null;
        if ($device === null) {
            return;
        }

        $ticket->fill([
            'device_name' => $device['name'],
            'device_brand' => $device['brand'],
            'device_model' => $device['model'],
            'device_serial' => $device['serial_number'],
            'device_serial_unknown' => false,
            'device_location' => $device['location'],
            'device_ip' => $device['ip_address'],
        ]);
    }

    /**
     * Copy the service window and the SLA of the ticket's priority from its contract (the default
     * SLA out of contract). A customer account does not choose the contract: the first covering one is used.
     */
    private function copySla(Ticket $ticket, User $actor): void
    {
        $covering = collect($this->coveringContracts->handle($ticket->customer_id, $ticket->asset_id));
        $contract = $actor->customer_id !== null && $ticket->contract_id === null
            ? $covering->first()
            : $covering->firstWhere('id', $ticket->contract_id);

        $ticket->contract_id = $contract['id'] ?? null;
        $this->sla->applyTerms($ticket, $contract);
    }
}
