<?php

namespace App\Modules\Inventory\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Actions\AssetLabels;
use App\Modules\Asset\Actions\CategoryOptions;
use App\Modules\Asset\Actions\CheckoutRequestRef;
use App\Modules\Asset\Actions\CheckoutsForPurchase;
use App\Modules\Contract\Actions\ContractLabels;
use App\Modules\Contract\Actions\ContractOptions;
use App\Modules\Contract\Actions\ListCustomers;
use App\Modules\Document\Actions\RenderPdf;
use App\Modules\Document\Exceptions\PdfUnavailable;
use App\Modules\Document\Http\Concerns\ServesAttachments;
use App\Modules\Document\Support\Attachments;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Actions\MovePurchaseBatch;
use App\Modules\Inventory\Actions\MovePurchaseRequest;
use App\Modules\Inventory\Actions\OpenPurchaseRequests;
use App\Modules\Inventory\Actions\PurchaseBatchOf;
use App\Modules\Inventory\Actions\PurchaseIssueLines;
use App\Modules\Inventory\Actions\PurchaseItemSuggestions;
use App\Modules\Inventory\Actions\PurchaseReceiptDefaults;
use App\Modules\Inventory\Actions\SavePurchaseRequest;
use App\Modules\Inventory\Actions\SearchPurchaseRequests;
use App\Modules\Inventory\Http\Requests\PurchaseRequestRequest;
use App\Modules\Inventory\Models\Part;
use App\Modules\Inventory\Models\PurchaseReceipt;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\PurchaseRequestEvent;
use App\Modules\Inventory\Policies\PurchaseRequestPolicy;
use App\Modules\Inventory\Support\PurchaseRequestRow;
use App\Modules\Inventory\Support\PurchaseWorkflow;
use App\Modules\Platform\CrossTenant\SharedPurchases;
use App\Modules\Platform\Support\ItemPurpose;
use App\Modules\Platform\Support\Modules;
use App\Modules\Platform\Support\Money;
use App\Modules\Service\Actions\PartsApprovalsOfTickets;
use App\Modules\Service\Actions\TicketsForCheckout;
use App\Modules\Tenancy\Support\CompanyProfile;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Purchase requests: asked for, approved, ordered, received (PurchaseWorkflow), printed for
 * signatures, with quotations attached.
 */
class PurchaseRequestController extends Controller
{
    use ServesAttachments;

    public function index(Request $request, SearchPurchaseRequests $search): Response
    {
        Gate::authorize('viewAny', PurchaseRequest::class);

        $filters = SearchPurchaseRequests::filtersFrom($request);

        $user = $request->user();
        $queues = $this->queuesOf($user);
        if ($filters['queue'] !== null && ! in_array($filters['queue'], $queues, true)) {
            $filters['queue'] = null;
        }

        return Inertia::render('Inventory/PurchaseRequests/Index', [
            'requests' => $search->handle($user, $filters)->paginate(20)->withQueryString()
                ->through(fn (PurchaseRequest $pr) => PurchaseRequestRow::of($pr)),
            'filters' => $filters,
            'statuses' => PurchaseRequest::STATUSES,
            // The tabs of the user's work, with how many wait in each.
            'queues' => collect($queues)->mapWithKeys(fn (string $queue) => [
                $queue => SearchPurchaseRequests::inQueue(SearchPurchaseRequests::visibleTo(PurchaseRequest::query(), $user), $queue)->count(),
            ]),
            'can' => ['create' => $user->can('create', PurchaseRequest::class), 'viewAll' => PurchaseRequestPolicy::seesEveryone($user)],
        ]);
    }

    /**
     * ?item= starts the request from what was searched for on the issue/loan page; ?checkout= is
     * that issue/loan request (saved as a draft), which the purchase is tied to; ?ticket= is the job
     * it is for, which fills in the customer, the project and the unit replaced.
     */
    public function create(Request $request, Modules $modules): Response
    {
        Gate::authorize('create', PurchaseRequest::class);

        $source = $request->filled('checkout') && $modules->enabled('asset')
            ? app(CheckoutRequestRef::class)->handle($request->string('checkout')->value(), $request->user())
            : null;

        return Inertia::render('Inventory/PurchaseRequests/Form', [
            'request' => null,
            'attachments' => [],
            'item' => $request->string('item')->trim()->limit(255, '')->value(),
            // Bought by the central purchaser of the group: the name of that company.
            'central' => app(SharedPurchases::class)->purchaserFor($request->user())?->name,
            'source' => $source,
            'maxLinks' => PurchaseRequest::MAX_LINKS,
            'contracts' => $modules->enabled('contract') ? app(ContractOptions::class)->handle(null, $request->user(), 'purchase-requests.create') : [],
            ...$this->purposeProps($request->user(), $modules, null),
            'ticket' => $request->filled('ticket') && $modules->enabled('service')
                ? (app(TicketsForCheckout::class)->handle($request->user(), [$request->integer('ticket')])[$request->integer('ticket')] ?? null)
                : null,
        ]);
    }

    /** What to suggest while the item name is typed (?q=): parts in stock and items bought before. */
    public function suggestions(Request $request, PurchaseItemSuggestions $suggestions): JsonResponse
    {
        Gate::authorize('create', PurchaseRequest::class);

        return response()->json($suggestions->handle($request->user(), $request->string('q')->trim()->limit(100, '')->value()));
    }

    /** Open tickets the user may see, for an item's ticket (?q=; Service module). */
    public function tickets(Request $request, Modules $modules, TicketsForCheckout $tickets): JsonResponse
    {
        Gate::authorize('create', PurchaseRequest::class);

        return response()->json($modules->enabled('service') ? array_values($tickets->handle($request->user(), null, $request->string('q')->trim()->value())) : []);
    }

    /** The photo of the broken unit it replaces. */
    public function replacedPhoto(PurchaseRequest $purchaseRequest): StreamedResponse
    {
        Gate::authorize('view', $purchaseRequest);
        $photo = $purchaseRequest->getFirstMedia(PurchaseRequest::REPLACED_PHOTO);
        abort_if($photo === null, 404);

        return response()->stream(fn () => fpassthru($photo->stream()), 200, [
            'Content-Type' => $photo->mime_type, 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, max-age=86400',
        ]);
    }

    /** One item, or several asked for together (one request each, in one batch). */
    public function store(PurchaseRequestRequest $request, OpenPurchaseRequests $open, SharedPurchases $central, Modules $modules): RedirectResponse
    {
        // The company buys through the central purchaser of its group: the requests are made there.
        if (($purchaser = $central->purchaserFor($request->user())) !== null) {
            $shared = $request->shared();
            $items = $request->items();
            $ticketIds = collect($items)->pluck('ticket_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();
            $tickets = $ticketIds !== [] && $modules->enabled('service')
                ? collect(app(TicketsForCheckout::class)->handle($request->user(), $ticketIds))->map(fn (array $ticket) => $ticket['ticket_no'])->all()
                : [];
            $contract = ! empty($shared['contract_id']) && $modules->enabled('contract')
                ? (app(ContractLabels::class)->handle([(int) $shared['contract_id']])[(int) $shared['contract_id']] ?? null)
                : null;
            $project = $contract ? "{$contract['contract_no']} {$contract['title']}" : null;
            $links = $central->request($request->user(), $shared, $items, $tickets, $project, $request->attachments());

            return ($this->backToTicket($request, $modules) ?? redirect()->route('inventory.purchase-requests.index'))->with('success', __('platform.purchases.sent', [
                'company' => $purchaser->name, 'no' => collect($links)->pluck('target_label')->implode(', '),
            ]));
        }

        $opened = $open->handle($request->shared(), $request->items(), $request->user(), $request->attachments());
        $pr = $opened[0];

        return ($this->backToTicket($request, $modules) ?? redirect()->route('inventory.purchase-requests.show', $pr))->with('success', count($opened) > 1
            ? __('inventory.purchase_requests.created_batch', ['count' => count($opened), 'from' => $pr->pr_no, 'to' => end($opened)->pr_no])
            : __('inventory.purchase_requests.created', ['no' => $pr->pr_no]));
    }

    /** Asked from a ticket's page: back to it (one the user may see: validated as the item's ticket). */
    private function backToTicket(PurchaseRequestRequest $request, Modules $modules): ?RedirectResponse
    {
        $id = (int) $request->validated('ticket_id');
        if (! $request->boolean('from_ticket') || $id === 0 || ! $modules->enabled('service')) {
            return null;
        }
        $ticket = app(TicketsForCheckout::class)->handle($request->user(), [$id])[$id] ?? null;

        return $ticket ? redirect()->route('service.tickets.show', $ticket['ulid']) : null;
    }

    public function show(Request $request, PurchaseRequest $purchaseRequest, Modules $modules): Response
    {
        Gate::authorize('view', $purchaseRequest);
        $user = $request->user();
        $receipts = $purchaseRequest->receipts()->with(['part:id,code,name', 'assets'])->get();
        $assets = $modules->enabled('asset') ? app(AssetLabels::class)->handle($receipts->flatMap->assets->pluck('asset_id')->all()) : [];
        $checkouts = $modules->enabled('asset')
            ? app(CheckoutsForPurchase::class)->handle($purchaseRequest->id, $purchaseRequest->checkout_request_id, $user)
            : [];
        // The state is checked apart from the policy, which a superadmin passes whatever the state.
        $canRegister = PurchaseWorkflow::registrable($purchaseRequest) && $user->can('register', $purchaseRequest);
        $canReceive = PurchaseWorkflow::receivable($purchaseRequest) && $user->can('receive', $purchaseRequest);

        return Inertia::render('Inventory/PurchaseRequests/Show', [
            'request' => [...PurchaseRequestRow::of($purchaseRequest),
                'ticket' => $ticket = $this->ticketOf($purchaseRequest, $user, $modules), 'replaced_photo_url' => $this->replacedPhotoUrl($purchaseRequest),
                // The customer's approvals of parts to change on the job it is for (Service module).
                'parts_approvals' => $ticket ? app(PartsApprovalsOfTickets::class)->handle([$ticket['id']], $user) : []],
            'receipts' => $receipts->map(fn (PurchaseReceipt $receipt) => PurchaseRequestRow::receipt($receipt, $assets))->values(),
            'events' => $purchaseRequest->events->map(fn (PurchaseRequestEvent $event) => PurchaseRequestRow::event($event))->values(),
            // The issue/loan requests it was asked from and handed out on, with their papers.
            'checkouts' => $checkouts,
            // Bought for another company of the group: handed to its person by name, not on an issue form here.
            'askedBy' => $asked = ($link = app(SharedPurchases::class)->askedFor($purchaseRequest->id))
                ? ['company' => $link->sourceTenant?->name, 'ticket_no' => $link->source_label, 'by' => $link->created_by_name] : null,
            'issueUrl' => $asked ? null : $this->issueUrl($purchaseRequest, $checkouts, $user, $modules),
            // For putting what comes into the system: asset categories, and the parts it may be stock of.
            'register' => $canRegister || $canReceive ? [
                'asset' => $modules->enabled('asset') && $user->can('assets.create'),
                'part' => $user->can('stock-movements.create'),
                'newPart' => $user->can('parts.create'),
                'categories' => $this->categoryOptions($modules),
                'parts' => Part::query()->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name', 'unit', 'track_serial']),
                'canSerials' => $user->can('parts.serials'),
                'partPhotos' => $user->can('parts.update'),
            ] : null,
            // What the receiving form starts with, read from the request; the buyer corrects it.
            'receiveDefaults' => $canReceive ? app(PurchaseReceiptDefaults::class)->handle($purchaseRequest) : null,
            // The project it is for: number and title.
            'contract' => $purchaseRequest->contract_id && $modules->enabled('contract')
                ? app(ContractLabels::class)->handle([$purchaseRequest->contract_id])[$purchaseRequest->contract_id] ?? null
                : null,
            'attachments' => $this->attachmentList($purchaseRequest),
            // Moves the user may make now.
            'actions' => collect(array_keys(PurchaseWorkflow::ACTIONS))->filter(fn (string $action) => PurchaseWorkflow::allows($purchaseRequest, $action) && $user->can('move', [$purchaseRequest, $action]))->values(),
            'needsNote' => PurchaseWorkflow::NEEDS_NOTE,
            // The other items asked for on the same form, and how many of them the user may decide now.
            'batch' => $this->batch($purchaseRequest, $user),
            'can' => [
                'update' => $user->can('update', $purchaseRequest),
                'attach' => $this->canAttach($request, $purchaseRequest),
                'receive' => $canReceive,
                'register' => $canRegister,
            ],
        ]);
    }

    public function edit(PurchaseRequest $purchaseRequest, Modules $modules): Response
    {
        Gate::authorize('update', $purchaseRequest);

        return Inertia::render('Inventory/PurchaseRequests/Form', [
            'request' => [...PurchaseRequestRow::of($purchaseRequest), 'unit_price' => Money::toBaht($purchaseRequest->unit_price)],
            'attachments' => $this->attachmentList($purchaseRequest),
            'item' => '',
            'source' => null,
            'maxLinks' => PurchaseRequest::MAX_LINKS,
            'contracts' => $modules->enabled('contract') ? app(ContractOptions::class)->handle($purchaseRequest->contract_id, request()->user(), 'purchase-requests.create') : [],
            ...$this->purposeProps(request()->user(), $modules, $purchaseRequest),
        ]);
    }

    public function update(PurchaseRequestRequest $request, PurchaseRequest $purchaseRequest, SavePurchaseRequest $save): RedirectResponse
    {
        $save->handle($purchaseRequest, $request->requestData(), $request->user(), $request->attachments());

        return redirect()->route('inventory.purchase-requests.show', $purchaseRequest)->with('success', __('inventory.purchase_requests.updated'));
    }

    public function move(Request $request, PurchaseRequest $purchaseRequest, MovePurchaseRequest $move): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(array_keys(PurchaseWorkflow::ACTIONS))],
            'note' => ['nullable', 'string', 'max:2000'],
        ], attributes: __('inventory.purchase_requests.fields'));
        Gate::authorize('move', [$purchaseRequest, $data['action']]);

        $move->handle($purchaseRequest, $data['action'], $request->user(), $data['note'] ?? null);

        return back()->with('success', __('inventory.purchase_requests.moved.'.$data['action'], ['no' => $purchaseRequest->pr_no]));
    }

    /** Approve or turn down, in one go, the requests of the batch this one belongs to that the user may decide. */
    public function moveBatch(Request $request, PurchaseRequest $purchaseRequest, PurchaseBatchOf $batchOf, MovePurchaseBatch $move): RedirectResponse
    {
        Gate::authorize('view', $purchaseRequest);
        $data = $request->validate([
            'action' => ['required', Rule::in(MovePurchaseBatch::ACTIONS)],
            'note' => ['nullable', 'string', 'max:2000'],
        ], attributes: __('inventory.purchase_requests.fields'));
        $user = $request->user();

        abort_unless($user->can(PurchaseWorkflow::ACTIONS[$data['action']]['permission']), 403);

        // Those of the batch the user may decide now (none left: MovePurchaseBatch says so).
        $mine = $batchOf->handle($purchaseRequest)->filter(fn (PurchaseRequest $pr) => $user->can('move', [$pr, $data['action']]));
        $count = $move->handle($mine, $data['action'], $user, $data['note'] ?? null);

        return back()->with('success', __('inventory.purchase_requests.moved_batch.'.$data['action'], ['count' => $count]));
    }

    /** The request as an A4 page for the browser to print. */
    public function print(PurchaseRequest $purchaseRequest, TenantContext $context): View
    {
        Gate::authorize('view', $purchaseRequest);

        return view('documents.purchase-request', [...$this->sheet($purchaseRequest, $context), 'forBrowser' => true]);
    }

    public function pdf(PurchaseRequest $purchaseRequest, TenantContext $context, RenderPdf $renderPdf): HttpResponse|RedirectResponse
    {
        Gate::authorize('view', $purchaseRequest);

        try {
            return $renderPdf->handle('documents.purchase-request', $this->sheet($purchaseRequest, $context), "{$purchaseRequest->pr_no}.pdf");
        } catch (PdfUnavailable) {
            return redirect()->route('inventory.purchase-requests.print', $purchaseRequest);
        }
    }

    public function storeAttachment(Request $request, PurchaseRequest $purchaseRequest): RedirectResponse
    {
        abort_unless($this->canAttach($request, $purchaseRequest), 403);

        return $this->storeAttachments($request, $purchaseRequest);
    }

    public function attachment(PurchaseRequest $purchaseRequest, int $attachment): StreamedResponse
    {
        Gate::authorize('view', $purchaseRequest);

        return $this->showAttachment($purchaseRequest, $attachment);
    }

    public function removeAttachment(Request $request, PurchaseRequest $purchaseRequest, int $attachment): RedirectResponse
    {
        abort_unless($this->canAttach($request, $purchaseRequest), 403);

        return $this->destroyAttachment($purchaseRequest, $attachment);
    }

    /**
     * @return array{items: list<array<string, mixed>>, decidable: array<string, int>}|null
     */
    private function batch(PurchaseRequest $pr, User $user): ?array
    {
        if ($pr->batch === null) {
            return null;
        }
        $items = app(PurchaseBatchOf::class)->handle($pr);

        return [
            'items' => $items->map(fn (PurchaseRequest $item) => [
                ...$item->only(['ulid', 'pr_no', 'item_name', 'quantity', 'unit', 'status']),
                'current' => $item->is($pr),
            ])->values()->all(),
            'decidable' => collect(MovePurchaseBatch::ACTIONS)->mapWithKeys(fn (string $action) => [$action => $items
                ->filter(fn (PurchaseRequest $item) => PurchaseWorkflow::allows($item, $action) && $user->can('move', [$item, $action]))->count()])->all(),
        ];
    }

    /**
     * What the form needs for what each item is for: the purposes, the customers (Contract module;
     * a customer account only its own) and, on an edit, its ticket and photo.
     *
     * @return array<string, mixed>
     */
    private function purposeProps(User $user, Modules $modules, ?PurchaseRequest $pr): array
    {
        return [
            'purposes' => ItemPurpose::ALL,
            'customers' => $modules->enabled('contract')
                ? collect(app(ListCustomers::class)->handle())
                    ->filter(fn (array $c) => $user->customer_id === null || $c['id'] === $user->customer_id)
                    ->map(fn (array $c) => ['id' => $c['id'], 'name' => $c['name']])->values()->all()
                : [],
            'servicesEnabled' => $modules->enabled('service'),
            'ticket' => $pr ? $this->ticketOf($pr, $user, $modules) : null,
            'replacedPhotoUrl' => $pr ? $this->replacedPhotoUrl($pr) : null,
        ];
    }

    /** @return array<string, mixed>|null the ticket it is for, when the user may see it */
    private function ticketOf(PurchaseRequest $pr, User $user, Modules $modules): ?array
    {
        return $pr->ticket_id && $modules->enabled('service')
            ? (app(TicketsForCheckout::class)->handle($user, [$pr->ticket_id])[$pr->ticket_id] ?? null)
            : null;
    }

    private function replacedPhotoUrl(PurchaseRequest $pr): ?string
    {
        $photo = $pr->getFirstMedia(PurchaseRequest::REPLACED_PHOTO);

        return $photo ? route('inventory.purchase-requests.replaced-photo', [$pr, 'v' => $photo->id]) : null;
    }

    /** @return list<array{id: int, name: string, requires_serial: bool}> asset categories (Asset module), for "goes into the system as" */
    private function categoryOptions(Modules $modules): array
    {
        return $modules->enabled('asset') ? app(CategoryOptions::class)->handle() : [];
    }

    /** @return list<string> the work queues (tabs) the user has a part in */
    private function queuesOf(User $user): array
    {
        $approves = $user->customer_id === null && $user->checkPermissionTo('purchase-requests.approve');
        $buys = $user->customer_id === null && $user->checkPermissionTo('purchase-requests.receive');

        return array_values(array_filter([
            $approves ? 'to_approve' : null,
            $buys ? 'to_order' : null,
            $buys ? 'to_receive' : null,
            $buys ? 'to_register' : null,
            $buys || $user->can('asset-checkouts.create') ? 'to_issue' : null,
        ]));
    }

    /**
     * Where "hand out" leads once something is registered: the draft it was asked from (when the
     * user may still change it) or a new issue/loan request, started with what was bought.
     *
     * @param  list<array<string, mixed>>  $checkouts  from CheckoutsForPurchase
     */
    private function issueUrl(PurchaseRequest $pr, array $checkouts, User $user, Modules $modules): ?string
    {
        // Nothing left, or all of it asked for already and waiting to be handed out.
        if (! $modules->enabled('asset') || $pr->qty_registered <= $pr->qty_issued || app(PurchaseIssueLines::class)->lines($pr) === []) {
            return null;
        }
        $draft = collect($checkouts)->first(fn (array $c) => $c['source'] && $c['status'] === 'draft' && $c['editable']);
        if ($draft !== null) {
            return route('asset.requests.edit', [$draft['ulid'], 'purchase_request' => $pr->ulid]);
        }

        return $user->can('asset-checkouts.create') || $user->can('asset-checkouts.request')
            ? route('asset.requests.create', ['purchase_request' => $pr->ulid])
            : null;
    }

    /** Quotations: by whoever may change it (while it waits), or by approvers and buyers until it is closed. */
    private function canAttach(Request $request, PurchaseRequest $pr): bool
    {
        $user = $request->user();

        return $user->can('update', $pr)
            || (in_array($pr->status, PurchaseRequest::OPEN_STATUSES, true) && app(PurchaseRequestPolicy::class)->handles($user, $pr));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function attachmentList(PurchaseRequest $pr): array
    {
        return Attachments::list($pr, $pr->attachmentCollection(), fn (int $id) => route('inventory.purchase-requests.attachments.show', [$pr, $id]));
    }

    /**
     * @return array<string, mixed>
     */
    private function sheet(PurchaseRequest $pr, TenantContext $context): array
    {
        $tenant = $context->tenant();
        $logo = $tenant?->getFirstMedia(CompanyProfile::LOGO);

        return [
            'company' => $tenant ? CompanyProfile::of($tenant) : null,
            // The PDF service cannot sign in to fetch the logo, so it travels inside the page.
            'logo' => $logo ? 'data:'.$logo->mime_type.';base64,'.base64_encode(stream_get_contents($logo->stream())) : null,
            'request' => $pr,
            'row' => PurchaseRequestRow::of($pr),
        ];
    }
}
