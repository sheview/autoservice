<?php

namespace App\Modules\Service\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Service\Models\Ticket;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Closing a job at a desk, from the ticket page: what was done and who accepted it, in one go
 * (warranty, start if not started, repair report, resolve). No signature is asked for, as with the
 * report and "resolve" by themselves; the signed sheet can go along as a photo. The sign-off on
 * the screen, photos and parts are on the technician's page (QuickCloseTicket). All or nothing.
 */
class FinishTicket
{
    public function __construct(
        private MoveTicket $moveTicket,
        private CheckTicketWarranty $checkWarranty,
        private AssetWarranty $assetWarranty,
        private SaveRepairReport $saveReport,
    ) {}

    /** @param  array{cause: string, approver_name: string, warranty_status?: string|null}  $data  validated */
    public function handle(Ticket $ticket, User $actor, array $data, ?UploadedFile $signedSheet = null): Ticket
    {
        if (! in_array($ticket->status, QuickCloseTicket::CLOSABLE, true)) {
            throw ValidationException::withMessages(['ticket' => __('service.tickets.not_allowed')]);
        }
        // Not checked yet: what was picked, else the asset register's warranty date.
        $unchecked = $ticket->warranty_checked_at === null;
        $picked = $data['warranty_status'] ?? null;
        $fromAsset = $unchecked && blank($picked) ? $this->assetWarranty->handle($ticket) : null;
        if ($unchecked && blank($picked) && $fromAsset === null) {
            throw ValidationException::withMessages(['warranty_status' => __('service.tickets.warranty_first')]);
        }

        return DB::transaction(function () use ($ticket, $actor, $data, $signedSheet, $unchecked, $picked, $fromAsset) {
            if ($unchecked) {
                $this->checkWarranty->handle($ticket, $actor, $fromAsset['status'] ?? $picked, $fromAsset['expires_on'] ?? null, fromAsset: $fromAsset !== null);
            }
            $this->saveReport->handle($ticket, $actor, ['cause' => $data['cause'], 'extra_cost' => $ticket->extra_cost, 'approver_name' => $data['approver_name']]);
            if ($signedSheet !== null) {
                $ticket->addMedia($signedSheet)->withCustomProperties(['stage' => 'signed_sheet', 'by' => $actor->name, 'signer' => $data['approver_name']])
                    ->toMediaCollection(Ticket::PHOTOS);
            }

            $ticket = $ticket->fresh();
            if ($ticket->status !== Ticket::STATUS_IN_PROGRESS) {
                $ticket = $this->moveTicket->handle($ticket, 'start', $actor);
            }

            return $this->moveTicket->handle($ticket, 'resolve', $actor);
        });
    }
}
