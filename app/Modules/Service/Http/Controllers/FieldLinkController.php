<?php

namespace App\Modules\Service\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Document\Actions\RenderPdf;
use App\Modules\Document\Exceptions\PdfUnavailable;
use App\Modules\Platform\Support\Modules;
use App\Modules\Platform\Support\PublicLookupGuard;
use App\Modules\Service\Actions\ApprovePartsChange;
use App\Modules\Service\Actions\FieldLinkByToken;
use App\Modules\Service\Actions\RepairClaimSheet;
use App\Modules\Service\Actions\RepairPresetList;
use App\Modules\Service\Actions\SubmitFieldReport;
use App\Modules\Service\Actions\TicketSheet;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Models\TicketFieldLink;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\CompanyCodes;
use App\Modules\Tenancy\Support\PublicTenant;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * A ticket's link, without an account, from a phone or an iPad (/job/{token} on the company's host,
 * or /t/{code}/job/{token}): the job, the form to send the work back (or only the customer's
 * signature), and the job sheet to print for signing on paper. One ticket only, while the link
 * is valid; anything wrong reads "not found".
 */
class FieldLinkController extends Controller
{
    public const MAX_PHOTOS = 6;

    public const PHOTO_KB = 5120;

    public function __construct(private TenantContext $context, private Modules $modules, private FieldLinkByToken $find) {}

    public function showOnHost(PublicTenant $publicTenant, string $token, TicketSheet $sheet, RepairPresetList $presets): Response
    {
        return $this->show($publicTenant->resolve(), $token, $sheet, $presets);
    }

    public function showOnPath(string $code, string $token, TicketSheet $sheet, RepairPresetList $presets): Response
    {
        return $this->show(CompanyCodes::tenant($code), $token, $sheet, $presets);
    }

    public function submitOnHost(Request $request, PublicTenant $publicTenant, string $token, SubmitFieldReport $submit): RedirectResponse
    {
        return $this->submit($request, $publicTenant->resolve(), $token, $submit);
    }

    public function submitOnPath(Request $request, string $code, string $token, SubmitFieldReport $submit): RedirectResponse
    {
        return $this->submit($request, CompanyCodes::tenant($code), $token, $submit);
    }

    public function approvePartsOnHost(Request $request, PublicTenant $publicTenant, string $token, ApprovePartsChange $approve): RedirectResponse
    {
        return $this->approveParts($request, $publicTenant->resolve(), $token, $approve);
    }

    public function approvePartsOnPath(Request $request, string $code, string $token, ApprovePartsChange $approve): RedirectResponse
    {
        return $this->approveParts($request, CompanyCodes::tenant($code), $token, $approve);
    }

    public function printOnHost(PublicTenant $publicTenant, string $token, TicketSheet $sheet): Response
    {
        return $this->print($publicTenant->resolve(), $token, $sheet);
    }

    public function printOnPath(string $code, string $token, TicketSheet $sheet): Response
    {
        return $this->print(CompanyCodes::tenant($code), $token, $sheet);
    }

    public function claimFormOnHost(PublicTenant $publicTenant, string $token, RepairClaimSheet $sheet, RenderPdf $renderPdf): HttpResponse
    {
        return $this->claimForm($publicTenant->resolve(), $token, $sheet, $renderPdf);
    }

    public function claimFormOnPath(string $code, string $token, RepairClaimSheet $sheet, RenderPdf $renderPdf): HttpResponse
    {
        return $this->claimForm(CompanyCodes::tenant($code), $token, $sheet, $renderPdf);
    }

    private function usable(?Tenant $tenant): bool
    {
        return $tenant !== null && ! $tenant->is_platform && $tenant->isActive() && $this->modules->enabled('service', $tenant);
    }

    private function show(?Tenant $tenant, string $token, TicketSheet $sheet, RepairPresetList $presets): Response
    {
        $usable = $this->usable($tenant);
        $claimForm = $usable && $this->modules->enabled('repair_claim', $tenant);
        $page = $this->context->run($usable ? $tenant : null, function () use ($token, $sheet, $presets, $claimForm) {
            $link = $this->find->handle($token);
            if ($link?->ticket === null) {
                return null;
            }
            $job = $sheet->handle($link->ticket, null);

            return [
                'company' => $job['company'],
                'link' => [
                    ...$link->only(['mode', 'holder_name', 'holder_company', 'parts_request', 'parts_reason', 'created_by_name']),
                    'usable' => $link->usable(),
                    'expires_at' => $link->expires_at->toIso8601String(),
                    'submitted_at' => $link->submitted_at?->toIso8601String(),
                ],
                'ticket' => collect($job['ticket'])->only(['ticket_no', 'title', 'description', 'status', 'customer', 'contact_name', 'contact_phone', 'device', 'branch', 'report'])->all(),
                'signature' => $job['signature'] ? ['signer' => $job['signature']['signer'], 'signed_at' => $job['signature']['signed_at']] : null,
                'presets' => $link->isWork() ? $presets->handle() : null,
                // The repair fee claim form to download: outside technicians of companies that switched it on.
                'claim_form' => $claimForm && $link->mode === TicketFieldLink::MODE_WORK,
                // The customer's approvals of parts to change, signed already on this job (no pictures).
                'parts_approvals' => $link->isWork() || $link->mode === TicketFieldLink::MODE_PARTS ? $link->ticket->getMedia(Ticket::PARTS_APPROVAL)->map(fn ($m) => [
                    'parts' => $m->getCustomProperty('parts'),
                    'signer' => $m->getCustomProperty('signer'),
                    'signed_at' => $m->getCustomProperty('signed_at'),
                ])->values() : [],
                // Our own technician goes back to the ticket (signed in) when done.
                'ticket_url' => $link->mode === TicketFieldLink::MODE_STAFF ? route('service.tickets.show', $link->ticket) : null,
            ];
        });
        if ($page === null) {
            PublicLookupGuard::missed(request()->ip(), $usable ? $tenant : null, 'field-link');
        }

        return Inertia::render('Service/FieldLink', ['page' => $page, 'limits' => ['photos' => self::MAX_PHOTOS, 'photo_kb' => self::PHOTO_KB]]);
    }

    private function submit(Request $request, ?Tenant $tenant, string $token, SubmitFieldReport $submit): RedirectResponse
    {
        abort_unless($this->usable($tenant), 404);
        $data = $request->validate([
            'symptoms' => ['array', 'max:20'],
            'symptoms.*' => ['string', 'max:100'],
            'solutions' => ['array', 'max:20'],
            'solutions.*' => ['string', 'max:100'],
            'parts' => ['nullable', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:2000'],
            'signer_name' => ['nullable', 'string', 'max:255'],
            // A PNG drawn on the screen, as a data URL, at most about 300 KB.
            'signature' => ['nullable', 'string', 'starts_with:data:image/png;base64,', 'max:400000'],
            // The technician's, signed before the customer's.
            'tech_signature' => ['nullable', 'string', 'starts_with:data:image/png;base64,', 'max:400000'],
            'before' => ['array', 'max:'.self::MAX_PHOTOS],
            'before.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::PHOTO_KB],
            'after' => ['array', 'max:'.self::MAX_PHOTOS],
            'after.*' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::PHOTO_KB],
            // A photo of the printed job sheet signed on paper.
            'signed_sheet' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:'.self::PHOTO_KB],
        ], [], __('service.field_links.fields'));

        $this->context->run($tenant, function () use ($token, $data, $request, $submit) {
            $link = $this->find->handle($token);
            abort_if($link === null, 404);
            $submit->handle($link, $data, [
                'before' => $request->file('before', []),
                'after' => $request->file('after', []),
                'signed_sheet' => $request->file('signed_sheet'),
            ]);
        });

        return back()->with('success', __('service.field_links.sent'));
    }

    /** Before the repair: the customer signs on the screen to approve the parts to change. */
    private function approveParts(Request $request, ?Tenant $tenant, string $token, ApprovePartsChange $approve): RedirectResponse
    {
        abort_unless($this->usable($tenant), 404);
        $data = $request->validate([
            // Typed on the on-site form; a "parts" link carries its own.
            'parts' => ['nullable', 'string', 'max:1000'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'signer_name' => ['required', 'string', 'max:255'],
            'signature' => ['required', 'string', 'starts_with:data:image/png;base64,', 'max:400000'],
        ], [], __('service.parts_approval.fields'));

        $this->context->run($tenant, function () use ($token, $data, $approve) {
            $link = $this->find->handle($token);
            abort_if($link === null, 404);
            $approve->handle($link, $data);
        });

        return back()->with('success', __('service.parts_approval.sent'));
    }

    /** The job sheet to print and have the customer sign on paper (as the helpdesk prints it). */
    private function print(?Tenant $tenant, string $token, TicketSheet $sheet): Response
    {
        $usable = $this->usable($tenant);
        $props = $this->context->run($usable ? $tenant : null, function () use ($token, $sheet) {
            $link = $this->find->handle($token);

            return $link?->ticket && $link->usable() ? $sheet->handle($link->ticket, null) : null;
        });
        abort_if($props === null, 404);

        return Inertia::render('Service/Tickets/Print', [...$props, 'publicView' => true]);
    }

    /**
     * The repair fee claim form for the outside technician to print and fill in (work links only):
     * a PDF to save, or the same page to print from the browser when the PDF service is down.
     */
    private function claimForm(?Tenant $tenant, string $token, RepairClaimSheet $sheet, RenderPdf $renderPdf): HttpResponse
    {
        $usable = $this->usable($tenant) && $this->modules->enabled('repair_claim', $tenant);
        $data = $this->context->run($usable ? $tenant : null, function () use ($token, $sheet) {
            $link = $this->find->handle($token);

            return $link?->ticket && $link->usable() && $link->mode === TicketFieldLink::MODE_WORK ? $sheet->handle($link) : null;
        });
        abort_if($data === null, 404);

        try {
            return $this->context->run($tenant, fn () => $renderPdf->handle('documents.repair-claim', $data, __('document.repair_claim.file').'.pdf', download: true));
        } catch (PdfUnavailable) {
            return $this->context->run($tenant, fn () => response()->view('documents.repair-claim', [...$data, 'forBrowser' => true]));
        }
    }
}
