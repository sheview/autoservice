<?php

namespace App\Modules\Service\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Asset\Actions\AssetDetails;
use App\Modules\Asset\Actions\AssetDevices;
use App\Modules\Asset\Actions\AssetSummaries;
use App\Modules\Asset\Actions\CheckoutRequestsOfTicket;
use App\Modules\Asset\Actions\IpChoices;
use App\Modules\Asset\Actions\IpLabels;
use App\Modules\Asset\Actions\IpOfAsset;
use App\Modules\Asset\Actions\TicketCheckoutState;
use App\Modules\Contract\Actions\ContractLabels;
use App\Modules\Contract\Actions\CoveringContracts;
use App\Modules\Contract\Actions\ListCustomers;
use App\Modules\Contract\Actions\ListSites;
use App\Modules\Document\Actions\AddAttachments;
use App\Modules\Document\Support\Attachments;
use App\Modules\Identity\Actions\ContactPeople;
use App\Modules\Identity\Actions\DepartmentsWithPermission;
use App\Modules\Identity\Actions\RolesWithPermission;
use App\Modules\Identity\Actions\UserNames;
use App\Modules\Identity\Actions\UsersWithPermission;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\DataScope;
use App\Modules\Identity\Support\PermissionCatalog;
use App\Modules\Inventory\Actions\PurchasesOfTicket;
use App\Modules\Inventory\Actions\TicketParts;
use App\Modules\Labeling\Actions\QrSvg;
use App\Modules\Platform\Actions\TicketCompanies;
use App\Modules\Platform\CrossTenant\ForwardedTickets;
use App\Modules\Platform\CrossTenant\SharedRequests;
use App\Modules\Platform\CrossTenant\ShareGateway;
use App\Modules\Platform\Support\Modules;
use App\Modules\Platform\Support\Money;
use App\Modules\Platform\Support\OpenAi;
use App\Modules\Platform\Support\PublicUrl;
use App\Modules\Problem\Actions\ProblemsOfTicket;
use App\Modules\Service\Actions\DeviceSuggestions;
use App\Modules\Service\Actions\GoodsToCollect;
use App\Modules\Service\Actions\OpenTicket;
use App\Modules\Service\Actions\PartsApprovalsOfTickets;
use App\Modules\Service\Actions\QuickCloseTicket;
use App\Modules\Service\Actions\SearchTickets;
use App\Modules\Service\Actions\TicketClosingBox;
use App\Modules\Service\Actions\TicketPendingGoods;
use App\Modules\Service\Actions\UpdateTicket;
use App\Modules\Service\Http\Requests\OpenTicketRequest;
use App\Modules\Service\Http\Requests\UpdateTicketRequest;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Models\TicketEvent;
use App\Modules\Service\Models\TicketFieldLink;
use App\Modules\Service\Models\TicketRemovedPart;
use App\Modules\Service\Support\SlaCalendar;
use App\Modules\Service\Support\TicketSlaState;
use App\Modules\Service\Support\TicketWorkflow;
use App\Modules\Service\Support\TitlePriority;
use App\Modules\Survey\Actions\SurveyOfTicket;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class TicketController extends Controller
{
    /** Users who can be given tickets: whoever may work on them. */
    public const ASSIGNABLE_PERMISSION = 'tickets.update';

    public function __construct(
        private Modules $modules,
        private ListCustomers $listCustomers,
        private UserNames $userNames,
    ) {}

    public function index(Request $request, SearchTickets $search): Response
    {
        Gate::authorize('viewAny', Ticket::class);

        $filters = SearchTickets::filtersFrom($request);
        $user = $request->user();

        $tickets = $search->handle($user, $filters)->paginate(20)->withQueryString();
        $customerNames = collect($this->customers(withTrashed: true))->pluck('name', 'id');
        $assigneeNames = $this->userNames->handle($tickets->pluck('assignee_id')->all());
        $roleLabels = app(RolesWithPermission::class)->labels($tickets->pluck('assignee_role')->all());
        $departmentNames = app(DepartmentsWithPermission::class)->names($tickets->pluck('assignee_department_id')->all());
        // Running ones whose issue/loan requests are all done: "ready to close".
        $ready = app(TicketCheckoutState::class)->ready($tickets->getCollection()
            ->filter(fn (Ticket $ticket) => in_array($ticket->status, QuickCloseTicket::CLOSABLE, true))
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all());

        return Inertia::render('Service/Tickets/Index', [
            'tickets' => $tickets->through(fn (Ticket $ticket) => [
                ...$ticket->only(['ulid', 'ticket_no', 'title', 'status', 'priority']),
                'customer' => $customerNames[$ticket->customer_id] ?? null,
                'assignee' => $this->assigneeLabel($ticket, $assigneeNames, $roleLabels, $departmentNames),
                'out_of_contract' => $ticket->contract_id === null,
                'resolve_due_at' => $ticket->resolve_due_at?->toIso8601String(),
                'sla' => TicketSlaState::of($ticket),
                // For a datetime-local input, in the app's time zone.
                'appointment_at' => $ticket->appointment_at?->timezone(config('app.timezone'))->format('Y-m-d\TH:i'),
                'created_at' => $ticket->created_at->toIso8601String(),
                // A "close" button on the row: opens the closing box ("closing") while the job can still be closed.
                'can_close' => in_array($ticket->status, QuickCloseTicket::CLOSABLE, true) && $user->can('resolve', $ticket),
                'ready' => in_array($ticket->id, $ready, true),
            ]),
            'filters' => $filters,
            'statuses' => Ticket::STATUSES,
            'priorities' => Ticket::PRIORITIES,
            // Scope "own" / "project": only the customers of the tickets the user sees in the filter.
            'customers' => in_array(DataScope::of($user, 'tickets.view'), [PermissionCatalog::SCOPE_OWN, PermissionCatalog::SCOPE_PROJECT], true)
                ? $this->customersOf($this->visibleCustomerIds($user))
                : $this->customers(),
            'dueSoonHours' => SearchTickets::DUE_SOON_HOURS,
            // The closing box of the row pressed (?close=ulid), asked for by a partial reload.
            'closing' => Inertia::optional(function () use ($request, $user) {
                $ticket = SearchTickets::visibleTo(Ticket::query(), $user)->where('ulid', $request->string('close')->value())->first();

                return $ticket ? app(TicketClosingBox::class)->handle($ticket, $user) : null;
            }),
            'can' => [
                'create' => $user->can('create', Ticket::class),
                // The empty sheet to fill in by hand: staff only.
                'blankForm' => $user->customer_id === null,
            ],
        ]);
    }

    /**
     * ?asset=ulid opens the form for that asset. Partial reloads fill "assetOptions" (customer_id,
     * asset_search) and "contracts" (customer_id, asset_id) while the form is being filled in.
     */
    public function create(
        Request $request,
        AssetDetails $assetDetails,
        AssetSummaries $assetSummaries,
        CoveringContracts $coveringContracts,
        UsersWithPermission $usersWithPermission,
        ContactPeople $contactPeople,
        ListSites $listSites,
    ): Response {
        Gate::authorize('create', Ticket::class);

        $user = $request->user();
        $asset = null;
        if ($request->filled('asset')) {
            $found = array_values($assetDetails->handle([$request->string('asset')->value()], byUlid: true))[0] ?? null;
            $asset = $found ? ($assetSummaries->handle($user, ['ids' => [$found['id']]])[0] ?? null) : null;
        }

        // A customer account always opens tickets for its own customer.
        $customerId = $user->customer_id ?? ($request->integer('customer_id') ?: $asset['customer_id'] ?? null);
        $assetId = $request->integer('asset_id') ?: $asset['id'] ?? null;
        $assetSearch = $request->string('asset_search')->trim()->value();

        return Inertia::render('Service/Tickets/Create', [
            'preset' => ['asset' => $asset, 'customer_id' => $customerId],
            // Someone who works in several companies of our group says which one the ticket is for before anything
            // else (OpenTicketRequest checks it); chosen = they just did, and were moved here for it.
            'ticketCompanies' => fn () => app(TicketCompanies::class)->handle($user),
            'chosenCompany' => fn () => $request->session()->get('ticket_company'),
            // Customer accounts do not pick customer, contract, source or assignee.
            'customerAccount' => $user->customer_id !== null,
            'customers' => $this->customers(),
            'assetOptions' => fn () => $assetSearch === '' ? [] : $assetSummaries->handle($user, array_filter([
                'customer_id' => $customerId,
                'search' => $assetSearch,
                'limit' => 20,
                'photos' => true,
            ], fn ($value) => $value !== null)),
            // A customer account does not choose the contract (OpenTicket picks the covering one).
            'contracts' => fn () => $this->modules->enabled('contract') && $user->customer_id === null
                ? $coveringContracts->handle($customerId, $assetId)
                : [],
            // The customer's running projects when a device is picked: it may be in none of them, which is
            // no reason to add another project.
            'customerContracts' => fn () => $this->modules->enabled('contract') && $user->customer_id === null && $customerId && $assetId
                ? array_map(fn (array $c) => $c['contract_no'].' — '.$c['title'], $coveringContracts->handle($customerId))
                : [],
            // Adding what is missing on the spot: the same permissions as on their own pages.
            'can' => [
                'aiDraft' => app(OpenAi::class)->offeredTo($user),
                'createCustomer' => $this->modules->enabled('contract') && $user->customer_id === null && $user->can('customers.create'),
                'createContract' => $this->modules->enabled('contract') && $user->customer_id === null && $user->can('contracts.create'),
            ],
            'serviceWindows' => [...array_keys(SlaCalendar::WINDOWS), '24x7'],
            'assignees' => $user->can('tickets.assign')
                ? $usersWithPermission->handle(self::ASSIGNABLE_PERMISSION)->map(fn (User $u) => $u->only(['id', 'name']))->values()
                : [],
            // Or a department: everyone in it sees the job; whoever starts it takes it.
            'assigneeDepartments' => $user->can('tickets.assign') ? app(DepartmentsWithPermission::class)->handle(self::ASSIGNABLE_PERMISSION) : [],
            // Or a role: everyone with it sees the job in their work; whoever starts it takes it.
            'assigneeRoles' => $user->can('tickets.assign') ? app(RolesWithPermission::class)->handle(self::ASSIGNABLE_PERMISSION) : [],
            // Who may be reporting: the customer's accounts, or the tenant's own staff without a customer.
            'contactPeople' => fn () => $contactPeople->handle($customerId),
            // Where a device not in the system may be: the customer's sites (or typed by hand).
            'sites' => fn () => $customerId !== null && $this->modules->enabled('contract')
                ? array_column($listSites->handle($customerId), 'name')
                : [],
            'outsideTypes' => Ticket::OUTSIDE_CONTRACT,
            // Buttons under a device not in the system: tap instead of typing its name, brand, model.
            'devicePicks' => fn () => app(DeviceSuggestions::class)->handle(),
            // The priority each title gets (the form shows it; nobody picks it).
            'titlePriorities' => TitlePriority::map(),
            'defaultPriority' => TitlePriority::default(),
            'sources' => Ticket::SOURCES,
        ]);
    }

    public function store(OpenTicketRequest $request, OpenTicket $openTicket): RedirectResponse
    {
        $ticket = $openTicket->handle($request->user(), $request->ticketData(), assignOpener: true, attachments: $request->attachments());

        return redirect()->route('service.tickets.show', $ticket)->with('success', __('service.tickets.created', ['no' => $ticket->ticket_no]));
    }

    public function show(
        Request $request,
        Ticket $ticket,
        AssetDetails $assetDetails,
        AssetDevices $assetDevices,
        ContractLabels $contractLabels,
        UsersWithPermission $usersWithPermission,
        TicketParts $ticketParts,
        CheckoutRequestsOfTicket $checkoutRequests,
        SurveyOfTicket $surveyOfTicket,
        QrSvg $qrSvg,
        IpLabels $ipLabels,
        IpOfAsset $ipOfAsset,
        IpChoices $ipChoices,
        SharedRequests $sharedRequests,
        ShareGateway $gateway,
        ForwardedTickets $forwardedTickets,
        CoveringContracts $coveringContracts,
    ): Response {
        Gate::authorize('view', $ticket);

        $user = $request->user();
        // Parts are asked for on an issue request for the job (approved, then handed out from stock).
        $canRequestParts = TicketCloseController::canRequestParts($user) && in_array($ticket->status, TicketPartController::STATUSES, true);
        $names = $this->userNames->handle([$ticket->assignee_id, $ticket->reported_by]);
        $asset = $ticket->asset_id ? ($assetDetails->handle([$ticket->asset_id])[$ticket->asset_id] ?? null) : null;
        $device = $asset ? ($assetDevices->handle([$asset['id']])[$asset['id']] ?? null) : null;
        $contract = $ticket->contract_id ? ($contractLabels->handle([$ticket->contract_id])[$ticket->contract_id] ?? null) : null;
        $canAssign = $user->can('assign', $ticket);

        return Inertia::render('Service/Tickets/Show', [
            'ticket' => [
                ...$ticket->only([
                    'ulid', 'ticket_no', 'title', 'description', 'status', 'priority', 'source',
                    'contact_name', 'contact_phone', 'service_window', 'response_minutes', 'resolve_minutes', 'hold_minutes',
                ]),
                'customer' => collect($this->customers(withTrashed: true))->firstWhere('id', $ticket->customer_id)['name'] ?? null,
                'asset' => $asset ? [...$asset, 'can_view' => $user->can('assets.view')] : null,
                'device' => [
                    ...$ticket->only(['device_name', 'device_brand', 'device_model', 'device_serial', 'device_serial_unknown', 'device_location', 'device_ip']),
                    'property_no' => $device['property_no'] ?? null,
                ],
                // The repair report is for staff; extra_cost in baht.
                'report' => $user->customer_id === null ? [
                    'cause' => $ticket->cause,
                    'extra_cost' => Money::toBaht($ticket->extra_cost),
                    'approver_name' => $ticket->approver_name,
                ] : null,
                'warranty' => [
                    'status' => $ticket->warranty_status,
                    'expires_on' => $ticket->warranty_expires_on?->toDateString(),
                    'checked_by' => $ticket->warranty_checked_by_name,
                    'checked_at' => $ticket->warranty_checked_at?->toIso8601String(),
                    // A registered asset: what its warranty date says today, for staff to confirm.
                    'asset_expires_on' => $device['warranty_expires_at'] ?? null,
                ],
                'contract' => $contract ? [...$contract, 'can_view' => $user->can('contracts.view')] : null,
                // A job outside any contract: why, and the reference typed with it (older tickets:
                // a contract typed by hand, with no type).
                'contract_ref' => $ticket->contract_ref,
                'outside_contract' => $ticket->outside_contract,
                'branch' => $ticket->branch?->name,
                'assignee_id' => $ticket->assignee_id,
                'assignee_role' => $ticket->assignee_role,
                'assignee_department_id' => $ticket->assignee_department_id,
                'assignee' => $this->assigneeLabel($ticket, $names, app(RolesWithPermission::class)->labels([$ticket->assignee_role]),
                    app(DepartmentsWithPermission::class)->names([$ticket->assignee_department_id])),
                'reporter' => $names[$ticket->reported_by] ?? null,
                'sla' => TicketSlaState::of($ticket),
                // For a datetime-local input, in the app's time zone.
                'appointment_at' => $ticket->appointment_at?->timezone(config('app.timezone'))->format('Y-m-d\TH:i'),
                ...collect(['response_due_at', 'resolve_due_at', 'responded_at', 'on_hold_since', 'resolved_at', 'closed_at', 'cancelled_at', 'created_at'])
                    ->mapWithKeys(fn ($field) => [$field => $ticket->{$field}?->toIso8601String()]),
            ],
            // Internal notes are for staff only.
            'events' => $ticket->events()
                ->when($user->customer_id !== null, fn ($q) => $q->where('is_internal', false))
                ->orderBy('id')->get()->map(fn (TicketEvent $event) => [
                    ...$event->only(['id', 'type', 'from_status', 'to_status', 'body', 'is_internal', 'user_name']),
                    'at' => $event->created_at->toIso8601String(),
                ]),
            // Workflow buttons the user may press now.
            'actions' => collect(TicketWorkflow::ACTIONS)
                ->filter(fn (array $action, string $name) => TicketWorkflow::allows($ticket, $name) && $user->can($action['ability'], $ticket))
                ->keys()
                ->values(),
            'needsComment' => TicketWorkflow::NEEDS_COMMENT,
            // The box that closes the job from this page.
            'closing' => app(TicketClosingBox::class)->handle($ticket, $user),
            // A customer's QR report waiting for the helpdesk: what decides it (MA contract, warranty).
            'review' => $ticket->status === Ticket::STATUS_PENDING_REVIEW && $canAssign ? [
                'contracts' => array_map(fn (array $c) => ['contract_no' => $c['contract_no'], 'title' => $c['title'], 'service_window' => $c['service_window']],
                    $this->modules->enabled('contract') ? $coveringContracts->handle($ticket->customer_id, $ticket->asset_id) : []),
                'warranty_expires_on' => $device['warranty_expires_at'] ?? null,
                'contact_email' => $ticket->contact_email,
            ] : null,
            // The problem behind the job and its workaround, or that the device keeps coming back (staff).
            'problems' => app(ProblemsOfTicket::class)->handle($user, $ticket->id),
            // Photos taken on the job (reported, before, after) and the customer's signature.
            'photos' => $ticket->getMedia(Ticket::PHOTOS)->map(fn ($m) => [
                'url' => route('service.tickets.media', [$ticket, $m->id]),
                'stage' => $m->getCustomProperty('stage'),
            ])->values(),
            'signature' => ($sig = $ticket->getFirstMedia(Ticket::SIGNATURE)) ? [
                'url' => route('service.tickets.media', [$ticket, $sig->id]),
                'signer' => $sig->getCustomProperty('signer'),
            ] : null,
            'techSignature' => ($tech = $ticket->getFirstMedia(Ticket::TECH_SIGNATURE)) ? [
                'url' => route('service.tickets.media', [$ticket, $tech->id]),
                'signer' => $tech->getCustomProperty('signer'),
            ] : null,
            // The customer's approvals of parts to change, signed on site before the repair.
            'partsApprovals' => app(PartsApprovalsOfTickets::class)->handle([$ticket->id], $user),
            // The customer's tracking link (no sign-in), for staff to send; customer accounts see their tickets signed in.
            'tracking' => $user->customer_id === null && $ticket->tracking_token ? [
                'url' => PublicUrl::forTenant($ticket->tenant, '/track/'.$ticket->tracking_token),
                'can_renew' => $user->can('update', $ticket),
            ] : null,
            // The IP address the job is about (IP management, staff only); "choices" fill the picker (ip_search).
            'ip' => $user->customer_id === null && $this->modules->enabled('asset') && $user->can('ip-check.view') ? [
                'current' => $ticket->ip_address_id ? ($ipLabels->handle([$ticket->ip_address_id])[$ticket->ip_address_id] ?? null) : null,
                'suggested' => ! $ticket->ip_address_id && $ticket->asset_id ? $ipOfAsset->handle($ticket->asset_id) : null,
                'can_change' => $user->can('update', $ticket),
            ] : null,
            // Parts and assets asked of other companies for this job (Platform\CrossTenant); staff only.
            'sharedRequests' => $user->customer_id === null ? $sharedRequests->forTicket($ticket->id) : [],
            // The job sent on to other companies, and where it came from if another company sent it to us.
            'forwards' => $user->customer_id === null ? [
                'tickets' => $forwardedTickets->forTicket($ticket->id),
                'companies' => $user->can('update', $ticket) ? $gateway->targets($user, 'tickets.forward')->map(fn ($c) => $c->only(['id', 'name']))->values() : [],
                'from' => $forwardedTickets->forwardedFrom($ticket->id),
            ] : null,
            // Where to ask other companies of the checkout group for parts for this job: the issue/loan
            // form, which picks the company (only when the company is in the group).
            'askOthersUrl' => $user->customer_id === null && ($user->can('asset-checkouts.request') || $user->can('asset-checkouts.create'))
                && ($gateway->targets($user, 'parts.request')->isNotEmpty() || $gateway->targets($user, 'assets.request')->isNotEmpty())
                ? route('asset.requests.create', ['ticket' => $ticket->id]) : null,
            'ipChoices' => Inertia::optional(fn () => $ipChoices->handle(
                $request->string('ip_search')->value(),
                $ticket->customer_id ?? 0,
            )),
            'assignees' => $canAssign && in_array($ticket->status, Ticket::OPEN_STATUSES, true)
                ? $usersWithPermission->handle(self::ASSIGNABLE_PERMISSION)->map(fn (User $u) => $u->only(['id', 'name']))->values()
                : null,
            'assigneeDepartments' => $canAssign && in_array($ticket->status, Ticket::OPEN_STATUSES, true)
                ? app(DepartmentsWithPermission::class)->handle(self::ASSIGNABLE_PERMISSION)
                : [],
            'assigneeRoles' => $canAssign && in_array($ticket->status, Ticket::OPEN_STATUSES, true)
                ? app(RolesWithPermission::class)->handle(self::ASSIGNABLE_PERMISSION)
                : [],
            // Bought for the job (or by the user, for no ticket) and in stock: taken out with one press.
            'purchasesToCollect' => $canRequestParts ? app(GoodsToCollect::class)->handle($ticket->id, $user) : [],
            // What was asked to be bought for the job, and where it stands.
            'purchases' => $user->customer_id === null && $this->modules->enabled('inventory') ? app(PurchasesOfTicket::class)->handle($ticket->id, $user) : [],
            // To buy what is not in stock, for this job.
            'purchaseUrl' => $canRequestParts && $user->can('purchase-requests.create') ? route('inventory.purchase-requests.create', ['ticket' => $ticket->id]) : null,
            // What the job still waits for: said before closing it, and the reason to put it on hold.
            'pendingGoods' => $user->customer_id === null && in_array($ticket->status, Ticket::OPEN_STATUSES, true) ? app(TicketPendingGoods::class)->handle($ticket->id, $user) : [],
            // Spare parts used on the job (Inventory module); null = the user does not see stock.
            // The issue/loan request for the job, filled in from the ticket (the button at the top).
            'checkoutUrl' => $canRequestParts ? route('asset.requests.create', ['ticket' => $ticket->id]) : null,
            'parts' => $this->modules->enabled('inventory') && $user->can('parts.view') ? [
                'items' => $ticketParts->handle($ticket->id),
                'requests' => $user->customer_id === null ? $checkoutRequests->handle($ticket->id, $user) : [],
                // Loans and spares may come back after the job is closed.
                'canReturn' => TicketPartController::allows($user, $ticket),
            ] : null,
            // Links for working on the job without an account (outside technicians, the customer's sign-off).
            'fieldLinks' => $user->can('update', $ticket) ? TicketFieldLink::query()->where('ticket_id', $ticket->id)->latest('id')->get()
                ->map(fn (TicketFieldLink $link) => [
                    ...$link->only(['id', 'mode', 'holder_name', 'holder_company', 'holder_phone', 'parts_request', 'created_by_name', 'revoked_by_name', 'reviewed_by_name']),
                    'url' => PublicUrl::forTenant($ticket->tenant, '/job/'.$link->token),
                    'usable' => $link->setRelation('ticket', $ticket)->usable(),
                    'expires_at' => $link->expires_at->toIso8601String(),
                    'revoked_at' => $link->revoked_at?->toIso8601String(),
                    'submitted_at' => $link->submitted_at?->toIso8601String(),
                    'reviewed_at' => $link->reviewed_at?->toIso8601String(),
                ])->values() : null,
            // Pieces taken out of the customer's device on this job (a note, not stock).
            'removedParts' => $user->customer_id === null ? TicketRemovedPart::query()->where('ticket_id', $ticket->id)->orderBy('id')->get()
                ->map(fn (TicketRemovedPart $piece) => $piece->only(['id', 'item_name', 'serial_number', 'problem', 'disposition', 'user_name'])) : [],
            'survey' => $this->survey($ticket, $user, $surveyOfTicket, $qrSvg),
            'attachments' => $this->attachments($ticket),
            'can' => [
                'update' => $user->can('update', $ticket) && in_array($ticket->status, Ticket::OPEN_STATUSES, true),
                // Our own staff open the on-site form (work, parts approval, sign-off) in their name.
                'fieldForm' => $user->customer_id === null && $user->can('update', $ticket) && in_array($ticket->status, Ticket::OPEN_STATUSES, true),
                'comment' => $user->can('comment', $ticket),
                'deleteAttachments' => $user->can('update', $ticket),
                'internalNotes' => $user->customer_id === null,
                'checkWarranty' => TicketActionController::canCheckWarranty($user, $ticket),
                'report' => TicketActionController::canReport($user, $ticket),
                // The one-page close (warranty, report, parts, photos, signature, resolve at once).
                'quickClose' => $user->can('resolve', $ticket) && in_array($ticket->status, QuickCloseTicket::CLOSABLE, true),
                // Closing the job asks this customer for a score first.
                'rateOnClose' => TicketSurveyController::ratesOnClose($user, $ticket),
            ],
        ]);
    }

    /**
     * The satisfaction survey of a closed ticket (Survey module). Staff with surveys.view see the
     * answer, and while there is none the public link (with its QR code) to send to the customer;
     * whoever may answer gets the form. Null = nothing to show to this user.
     *
     * @return array<string, mixed>|null
     */
    private function survey(Ticket $ticket, User $user, SurveyOfTicket $surveyOfTicket, QrSvg $qrSvg): ?array
    {
        $canView = TicketSurveyController::allowsView($user, $ticket);
        $canAnswer = TicketSurveyController::allows($user, $ticket);
        $canPaper = TicketSurveyController::allowsPaper($user, $ticket);

        if (! $this->modules->enabled('survey') || ! ($canView || $canAnswer || $canPaper)) {
            return null;
        }

        $survey = $surveyOfTicket->handle($ticket->id);
        if ($survey === null) {
            return null;
        }

        // Staff send the link; a customer account answers on the page instead, and the technician
        // who did the job never gets the link to rate their own work.
        $shareLink = $canView && ! $survey['answered'] && $user->customer_id === null
            && (int) $ticket->assignee_id !== (int) $user->id;

        return [
            ...collect($survey)->except('url')->all(),
            'canAnswer' => $canAnswer && ! $survey['answered'],
            // The score ticked on the printed job sheet, keyed in by staff.
            'canPaper' => $canPaper && ! $survey['answered'],
            'url' => $shareLink ? $survey['url'] : null,
            'qr' => $shareLink ? $qrSvg->handle($survey['url']) : null,
        ];
    }

    public function edit(Ticket $ticket): Response
    {
        Gate::authorize('update', $ticket);
        abort_unless(in_array($ticket->status, Ticket::OPEN_STATUSES, true), 403);

        return Inertia::render('Service/Tickets/Edit', [
            'ticket' => $ticket->only(['ulid', 'ticket_no', 'title', 'description', 'priority', 'source', 'contact_name', 'contact_phone']),
            // A device not in the system is corrected here; a registered one on its asset.
            'device' => $ticket->asset_id === null ? $ticket->only(UpdateTicket::DEVICE_FIELDS) : null,
            'devicePicks' => $ticket->asset_id === null ? app(DeviceSuggestions::class)->handle() : null,
            'attachments' => $this->attachments($ticket),
            'outOfContract' => $ticket->contract_id === null,
            'titlePriorities' => TitlePriority::map(),
            'defaultPriority' => TitlePriority::default(),
            'sources' => Ticket::SOURCES,
        ]);
    }

    public function update(UpdateTicketRequest $request, Ticket $ticket, UpdateTicket $updateTicket, AddAttachments $addAttachments): RedirectResponse
    {
        $updateTicket->handle($ticket, $request->ticketData(), $request->user());
        $addAttachments->handle($ticket, $request->attachments());

        return redirect()->route('service.tickets.show', $ticket)->with('success', __('service.tickets.updated'));
    }

    /**
     * Who has the job: the person, or "everyone in department / with role X" until one of them takes it.
     *
     * @param  array<int, string>  $names  user id => name
     * @param  array<string, string>  $roleLabels  role name => label
     * @param  array<int, string>  $departments  department id => name
     */
    private function assigneeLabel(Ticket $ticket, array $names, array $roleLabels, array $departments): ?string
    {
        if ($ticket->assignee_id !== null) {
            return $names[$ticket->assignee_id] ?? null;
        }

        if ($ticket->assignee_department_id !== null) {
            return __('service.tickets.assigned_department', ['department' => $departments[$ticket->assignee_department_id] ?? '']);
        }

        return $ticket->assignee_role !== null
            ? __('service.tickets.assigned_role', ['role' => $roleLabels[$ticket->assignee_role] ?? $ticket->assignee_role])
            : null;
    }

    /**
     * @return list<array{id: int, name: string, size: int, uploaded_at: string|null, url: string}>
     */
    private function attachments(Ticket $ticket): array
    {
        return Attachments::list($ticket, $ticket->attachmentCollection(), fn (int $id) => route('service.tickets.attachments.show', [$ticket, $id]));
    }

    /**
     * @return list<array{id: int, code: string, name: string}>
     */
    private function customers(bool $withTrashed = false): array
    {
        $customers = $this->modules->enabled('contract') ? $this->listCustomers->handle($withTrashed) : [];

        // A customer account only ever learns about its own customer.
        $own = request()->user()?->customer_id;

        return $own === null ? $customers : array_values(array_filter($customers, fn (array $c) => $c['id'] === $own));
    }

    /**
     * @param  list<int>  $ids
     */
    private function customersOf(array $ids): array
    {
        return array_values(array_filter($this->customers(), fn (array $c) => in_array($c['id'], $ids, true)));
    }

    /**
     * @return list<int> the customers of the tickets the user sees
     */
    private function visibleCustomerIds(User $user): array
    {
        return SearchTickets::visibleTo(Ticket::query(), $user)->whereNotNull('customer_id')->distinct()
            ->pluck('customer_id')->map(fn ($id) => (int) $id)->all();
    }
}
