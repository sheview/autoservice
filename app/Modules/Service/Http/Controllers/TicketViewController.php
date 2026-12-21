<?php

namespace App\Modules\Service\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Document\Http\Concerns\ServesAttachments;
use App\Modules\Platform\Support\Modules;
use App\Modules\Platform\Support\PublicLookupGuard;
use App\Modules\Service\Actions\TicketSheet;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Support\TicketViewLink;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\CompanyCodes;
use App\Modules\Tenancy\Support\PublicTenant;
use App\Modules\Tenancy\Support\TenantContext;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A ticket seen from the link in an alert (TicketViewLink), without signing in: /view/{ulid}/{signature}
 * on the company's host, or /t/{code}/view/{ulid}/{signature}. Read only — the job as an outside
 * technician sees it, without internal notes or costs. Anything wrong reads "not found".
 */
class TicketViewController extends Controller
{
    use ServesAttachments;

    public function __construct(private TenantContext $context, private Modules $modules) {}

    public function showOnHost(PublicTenant $publicTenant, string $ticket, string $signature, TicketSheet $sheet): Response
    {
        return $this->show($publicTenant->resolve(), $ticket, $signature, $sheet);
    }

    public function showOnPath(string $code, string $ticket, string $signature, TicketSheet $sheet): Response
    {
        return $this->show(CompanyCodes::tenant($code), $ticket, $signature, $sheet);
    }

    public function photoOnHost(PublicTenant $publicTenant, string $ticket, string $signature, int $photo): StreamedResponse
    {
        return $this->photo($publicTenant->resolve(), $ticket, $signature, $photo);
    }

    public function photoOnPath(string $code, string $ticket, string $signature, int $photo): StreamedResponse
    {
        return $this->photo(CompanyCodes::tenant($code), $ticket, $signature, $photo);
    }

    /** One photo of the ticket (a JPEG/PNG attachment), under the page's signature; else 404. */
    private function photo(?Tenant $tenant, string $ulid, string $signature, int $photo): StreamedResponse
    {
        $usable = $this->usable($tenant);
        $response = $this->context->run($usable ? $tenant : null, function () use ($ulid, $signature, $photo) {
            $ticket = Ticket::query()->where('ulid', $ulid)->first();
            if ($ticket === null || ! TicketViewLink::valid($ticket, $signature) || ! in_array($photo, TicketViewLink::photoIds($ticket), true)) {
                return null;
            }

            return $this->showAttachment($ticket, $photo);
        });
        if ($response === null) {
            PublicLookupGuard::missed(request()->ip(), $usable ? $tenant : null, 'ticket-view');
            abort(404);
        }

        return $response;
    }

    private function usable(?Tenant $tenant): bool
    {
        return $tenant !== null && ! $tenant->is_platform && $tenant->isActive() && $this->modules->enabled('service', $tenant);
    }

    private function show(?Tenant $tenant, string $ulid, string $signature, TicketSheet $sheet): Response
    {
        $usable = $this->usable($tenant);
        $page = $this->context->run($usable ? $tenant : null, function () use ($ulid, $signature, $sheet) {
            $ticket = Ticket::query()->where('ulid', $ulid)->first();
            if ($ticket === null || ! TicketViewLink::valid($ticket, $signature)) {
                return null;
            }
            $job = $sheet->handle($ticket, null);

            return [
                'company' => $job['company'],
                'ticket' => [
                    ...collect($job['ticket'])->only([
                        'ticket_no', 'title', 'description', 'status', 'priority', 'customer', 'branch', 'contact_name', 'contact_phone',
                        'device', 'assignee', 'created_at', 'resolved_at', 'closed_at',
                    ])->all(),
                    'cause' => $job['ticket']['report']['cause'] ?? null,
                    'appointment_at' => $ticket->appointment_at?->toIso8601String(),
                    'resolve_due_at' => $ticket->resolve_due_at?->toIso8601String(),
                ],
                'notes' => $job['notes'],
                // What the device is, as photographed when the job was reported.
                'photos' => TicketViewLink::photoUrls($ticket),
            ];
        });
        if ($page === null) {
            PublicLookupGuard::missed(request()->ip(), $usable ? $tenant : null, 'ticket-view');
        }

        return Inertia::render('Service/TicketView', ['page' => $page]);
    }
}
