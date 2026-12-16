<?php

use App\Modules\Asset\Models\Asset;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Identity\Support\PermissionCatalog;
use App\Modules\Inventory\Models\Part;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Platform\CrossTenant\ShareGateway;
use App\Modules\Platform\Models\CrossTenantLink;
use App\Modules\Platform\Models\TenantShare;
use App\Modules\Service\Models\Ticket;
use App\Modules\Tenancy\Models\Branch;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->superadmin = createSuperadmin(['name' => 'Super']);
    $this->platform = $this->superadmin->tenant;
    $this->centralTech = userWithRole(PermissionCatalog::CENTRAL_TECHNICIAN, ['name' => 'Central Tech'], $this->platform);

    // Company A (the test's default tenant) wants to see company B's parts.
    $this->a = $this->tenant;
    $this->tech = userWithRole('technician', ['name' => 'Tech A']);
    $this->helpdesk = userWithRole('helpdesk');
    $this->adminA = userWithRole('admin_company');

    $this->b = createTenant('beta');
    $this->adminB = userWithRole('admin_company', ['name' => 'Admin B'], $this->b);
    [$this->bangna, $this->chiangmai] = asTenant($this->b, function () {
        createPart(['name' => 'SFP 10G', 'code' => 'SFP-01'], 7);
        $bangna = Branch::create(['code' => 'BN', 'name' => 'Bangna']);
        $chiangmai = Branch::create(['code' => 'CM', 'name' => 'Chiang Mai']);
        $category = createAssetCategory();
        createAsset($category, ['name' => 'Spare Switch', 'branch_id' => $bangna->id]);
        createAsset($category, ['name' => 'North Switch', 'branch_id' => $chiangmai->id]);

        return [$bangna, $chiangmai];
    });
    $this->c = createTenant('gamma');
    $this->adminC = userWithRole('admin_company', [], $this->c);

    // A share of B to A: here, sending tickets on to B (parts and assets go by the checkout group).
    $this->share = fn (array $data = []) => $this->actingAs($this->superadmin)
        ->put("/platform/tenants/{$this->b->ulid}/shares/{$this->a->ulid}", $data + [
            'abilities' => ['tickets.forward'],
            'roles' => ['technician', 'central_technician'],
            'activate' => false,
        ]);
    // The companies the user may send a ticket of A on to, as the ticket page offers them.
    $this->ticket = openTicket($this->tech);
    $this->forwardTo = fn ($user) => collect($this->actingAs($user)->get("/tickets/{$this->ticket->ulid}")->viewData('page')['props']['forwards']['companies'] ?? [])
        ->pluck('name')->all();
    $this->reach = fn ($user) => app(ShareGateway::class)->targets($user, 'tickets.forward')->pluck('name')->all();

    // The checkout group: A and B issue and lend to each other; C is outside it.
    $this->group = fn (array $tenants) => config(['tenancy.checkout_group' => array_map(fn ($t) => $t->fresh()->company_code, $tenants)]);
});

it('lets a company use another company\'s share once that company\'s admin accepts', function () {
    ($this->share)()->assertSessionHasNoErrors();
    $share = TenantShare::first();
    expect($share->status)->toBe('pending');

    // Pending: nothing yet.
    expect(($this->forwardTo)($this->tech))->toBe([]);

    $this->actingAs($this->adminB)->get('/settings/shares')
        ->assertInertia(fn (Assert $page) => $page->where('incoming.0.company', 'Default')->where('incoming.0.status', 'pending'));
    // Another company cannot accept it.
    $this->actingAs($this->adminC)->post("/settings/shares/{$share->id}", ['decision' => 'accept'])->assertNotFound();
    // Nor can the company that asked.
    $this->actingAs($this->adminA)->post("/settings/shares/{$share->id}", ['decision' => 'accept'])->assertNotFound();

    $this->actingAs($this->adminB)->post("/settings/shares/{$share->id}", ['decision' => 'accept'])->assertSessionHasNoErrors();
    expect($share->fresh()->only(['status', 'accepted_by_name']))->toBe(['status' => 'active', 'accepted_by_name' => 'Admin B'])
        ->and(($this->forwardTo)($this->tech))->toBe(['Beta'])
        // not for roles left out
        ->and(($this->reach)($this->helpdesk))->toBe([]);
});

it('lets the superadmin put a share in force at once, and either company revoke it', function () {
    ($this->share)(['activate' => true])->assertSessionHasNoErrors();
    expect(TenantShare::first()->status)->toBe('active')
        ->and(($this->forwardTo)($this->tech))->toBe(['Beta']);

    $this->actingAs($this->adminA)->post('/settings/shares/'.TenantShare::first()->id, ['decision' => 'revoke'])->assertSessionHasNoErrors();
    expect(($this->forwardTo)($this->tech))->toBe([]);
});

it('gives a share only to the people named in it', function () {
    $named = userWithRole('user', ['name' => 'Named User']);
    ($this->share)(['activate' => true, 'roles' => [], 'user_ids' => [$named->id]])->assertSessionHasNoErrors();

    expect(($this->reach)($named))->toBe(['Beta'])
        ->and(($this->reach)($this->tech))->toBe([]);
    // Company C was not given anything.
    expect(asTenant($this->c, fn () => app(ShareGateway::class)->targets(userWithRole('technician', [], $this->c), 'tickets.forward')->all()))->toBe([]);

    // Who must be named somehow.
    ($this->share)(['roles' => [], 'user_ids' => []])->assertSessionHasErrors(['roles', 'user_ids']);
});

it('stops an expired share', function () {
    ($this->share)(['activate' => true]);
    TenantShare::query()->update(['expires_on' => now()->subDay()->toDateString()]);

    expect(($this->forwardTo)($this->tech))->toBe([]);
});

it('lets central technicians use the share of the company they work in', function () {
    ($this->share)(['activate' => true]);

    $this->actingAs($this->centralTech)->post("/platform/impersonation/{$this->a->ulid}");
    expect(($this->forwardTo)($this->centralTech))->toBe(['Beta']);
});

it('lets the superadmin working inside a company use every share of that company', function () {
    ($this->share)(['activate' => true, 'roles' => ['technician']]);

    $this->actingAs($this->superadmin)->post("/platform/impersonation/{$this->a->ulid}");
    expect(($this->forwardTo)($this->superadmin))->toBe(['Beta']);
});

it('keeps sharing settings to the superadmin', function () {
    $this->actingAs($this->adminA)->put("/platform/tenants/{$this->b->ulid}/shares/{$this->a->ulid}", [
        'abilities' => ['tickets.forward'], 'roles' => ['technician'], 'activate' => true,
    ])->assertForbidden();
});

it('no longer shares parts and assets by a share: they go by the checkout group', function () {
    ($this->share)(['activate' => true, 'abilities' => ['parts.view', 'parts.request']])->assertSessionHasErrors('abilities.0');

    $this->actingAs($this->superadmin)->get("/platform/tenants/{$this->b->ulid}/shares")
        ->assertInertia(fn (Assert $page) => $page->where('abilities', ['tickets.forward', 'field-technicians.view']));

    // A share of parts made before does not count.
    TenantShare::create(['from_tenant_id' => $this->a->id, 'to_tenant_id' => $this->b->id, 'abilities' => ['parts.view', 'parts.request'], 'roles' => ['technician'], 'status' => 'active']);
    expect(app(ShareGateway::class)->targets($this->tech, 'parts.request')->all())->toBe([]);
    $this->actingAs($this->tech)->get('/checkout-requests/create')->assertInertia(fn (Assert $page) => $page->where('companies', []));
});

it('offers the other companies of the checkout group on the issue/loan form, with what they have', function () {
    ($this->group)([$this->a, $this->b]);

    $this->actingAs($this->tech)->get('/checkout-requests/create')->assertInertia(fn (Assert $page) => $page
        ->where('companies', [['id' => $this->b->id, 'name' => 'Beta', 'parts' => true, 'assets' => true]]));

    // B's parts and assets (every branch), in the shape of the form's picker; nothing of A's.
    $this->actingAs($this->tech)->getJson("/shared-search/items?company={$this->b->id}&q=sfp")->assertOk()
        ->assertJsonPath('parts.0.code', 'SFP-01')
        ->assertJsonPath('parts.0.available', 7)
        ->assertJsonPath('parts.0.item_type', 'part');
    $this->actingAs($this->tech)->getJson("/shared-search/items?company={$this->b->id}&q=switch")
        ->assertJson(fn ($json) => $json->has('assets', 2)->etc());

    // C is not in the group: not offered, not reached; and C reaches nobody.
    $this->actingAs($this->tech)->getJson("/shared-search/items?company={$this->c->id}&q=sfp")->assertJsonPath('parts', []);
    $techC = userWithRole('technician', [], $this->c);
    $this->actingAs($techC)->get('/checkout-requests/create')->assertInertia(fn (Assert $page) => $page->where('companies', []));

    // Customer accounts never.
    $client = userWithRole('customer_it', ['customer_id' => createCustomer()->id]);
    $this->actingAs($client)->getJson("/shared-search/items?company={$this->b->id}&q=sfp")->assertForbidden();
});

it('asks another company of the group for parts for a ticket, which that company approves and hands out from its own stock', function () {
    ($this->group)([$this->a, $this->b]);
    $partB = asTenant($this->b, fn () => Part::where('code', 'SFP-01')->first());

    $this->actingAs($this->tech)->post('/shared-search/requests', [
        'company' => $this->b->id,
        'ticket_id' => $this->ticket->id,
        'purpose' => 'Uplink',
        'items' => [['item_type' => 'part', 'id' => $partB->id, 'qty' => 2]],
    ])->assertSessionHasNoErrors()->assertRedirect('/checkout-requests');

    // Made in B, waiting for B's approver; nothing of it in A.
    $request = asTenant($this->b, fn () => CheckoutRequest::with('items')->first());
    expect($request->only(['status', 'requester_id', 'requester_name', 'borrower_name', 'ticket_id']))
        ->toBe(['status' => 'pending', 'requester_id' => null, 'requester_name' => 'Tech A (Default)', 'borrower_name' => 'Tech A (Default)', 'ticket_id' => null])
        ->and($request->purpose)->toContain($this->ticket->ticket_no)
        ->and(CheckoutRequest::count())->toBe(0);

    $this->actingAs($this->adminB)->get("/checkout-requests/{$request->ulid}")
        ->assertInertia(fn (Assert $page) => $page->where('askedBy', ['company' => 'Default', 'ticket_no' => $this->ticket->ticket_no, 'by' => 'Tech A']));
    $this->actingAs($this->adminB)->post("/checkout-requests/{$request->ulid}/approve")->assertSessionHasNoErrors();
    $this->actingAs($this->adminB)->post("/checkout-items/{$request->items->first()->id}/fulfill", ['qty' => 2])->assertSessionHasNoErrors();

    asTenant($this->b, function () {
        expect(Part::where('code', 'SFP-01')->value('qty_on_hand'))->toBe(5)
            ->and(StockMovement::latest('id')->first()->only(['type', 'quantity', 'ticket_id']))->toBe(['type' => 'issue', 'quantity' => -2, 'ticket_id' => null]);
    });
    expect(asTenant($this->a, fn () => Part::count()))->toBe(0);

    // A follows it on its ticket and on its own list of requests.
    $this->actingAs($this->tech)->get("/tickets/{$this->ticket->ulid}")->assertInertia(fn (Assert $page) => $page
        ->where('sharedRequests.0.company', 'Beta')
        ->where('sharedRequests.0.request_no', $request->request_no)
        ->where('sharedRequests.0.status', 'closed')
        ->where('sharedRequests.0.items.0.qty_fulfilled', 2));
    $this->actingAs($this->tech)->get('/checkout-requests')->assertInertia(fn (Assert $page) => $page
        ->where('otherRequests.0.company', 'Beta')->where('otherRequests.0.request_no', $request->request_no));
    expect(CrossTenantLink::first()->only(['source_id', 'target_id']))->toBe(['source_id' => $this->ticket->id, 'target_id' => $request->id]);
});

it('takes a lent asset back into the stock of the company that lent it', function () {
    ($this->group)([$this->a, $this->b]);
    $switch = asTenant($this->b, fn () => Asset::where('name', 'Spare Switch')->first());

    $this->actingAs($this->tech)->post('/shared-search/requests', [
        'company' => $this->b->id,
        'items' => [['item_type' => 'asset', 'id' => $switch->id, 'qty' => 1, 'checkout_type' => 'loan', 'due_return_date' => now()->addWeek()->toDateString()]],
    ])->assertSessionHasNoErrors();
    $request = asTenant($this->b, fn () => CheckoutRequest::with('items')->first());
    $line = $request->items->first();

    $this->actingAs($this->adminB)->post("/checkout-requests/{$request->ulid}/approve")->assertSessionHasNoErrors();
    $this->actingAs($this->adminB)->post("/checkout-items/{$line->id}/fulfill", ['qty' => 1])->assertSessionHasNoErrors();
    expect(asTenant($this->b, fn () => $line->fresh()->qty_fulfilled))->toBe(1);

    $this->actingAs($this->adminB)->post("/checkout-items/{$line->id}/return", ['qty' => 1])->assertSessionHasNoErrors();
    asTenant($this->b, function () use ($line, $switch) {
        expect($line->fresh()->qty_returned)->toBe(1)
            ->and($switch->fresh()->tenant_id)->toBe($this->b->id);
    });
    expect(asTenant($this->a, fn () => Asset::count()))->toBe(0);
});

it('asks only companies of the group', function () {
    ($this->group)([$this->a, $this->b]);
    $partC = asTenant($this->c, fn () => createPart(['code' => 'C-01'], 3));

    $this->actingAs($this->tech)->post('/shared-search/requests', ['company' => $this->c->id, 'items' => [['item_type' => 'part', 'id' => $partC->id, 'qty' => 1]]])
        ->assertForbidden();
    expect(asTenant($this->c, fn () => CheckoutRequest::count()))->toBe(0);

    // Outside the group altogether, A reaches nobody.
    ($this->group)([$this->b, $this->c]);
    $partB = asTenant($this->b, fn () => Part::first());
    $this->actingAs($this->tech)->post('/shared-search/requests', ['company' => $this->b->id, 'items' => [['item_type' => 'part', 'id' => $partB->id, 'qty' => 1]]])
        ->assertForbidden();
});

it('shows the superadmin, for one company, every other company to share with', function () {
    ($this->share)(['activate' => true]);

    $this->actingAs($this->superadmin)->get("/platform/tenants/{$this->b->ulid}/shares")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Tenants/Shares')
            ->where('tenant.name', 'Beta')
            ->where('companies', fn ($companies) => collect($companies)->pluck('name')->sort()->values()->all() === ['Default', 'Gamma'])
            ->where('companies', fn ($companies) => collect($companies)->firstWhere('name', 'Default')['share']['status'] === 'active'
                && collect($companies)->firstWhere('name', 'Gamma')['share'] === null
                && collect(collect($companies)->firstWhere('name', 'Default')['people'])->pluck('name')->contains('Tech A'))
            ->where('branches', fn ($branches) => collect($branches)->pluck('name')->sort()->values()->all() === ['Bangna', 'Chiang Mai']));
});

it('forwards a ticket to another company and follows it there', function () {
    ($this->share)(['activate' => true, 'abilities' => ['tickets.forward']]);
    $ticket = openTicket($this->tech, ['title' => 'Core switch down', 'contact_name' => 'Somsri', 'priority' => 'high', 'device_name' => 'Core SW']);

    $this->actingAs($this->tech)->get("/tickets/{$ticket->ulid}")
        ->assertInertia(fn (Assert $page) => $page->where('forwards.companies.0.name', 'Beta')->where('forwards.tickets', []));

    $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/forward", ['company' => $this->b->id, 'note' => 'Please check on site'])
        ->assertSessionHasNoErrors();

    // B has its own ticket, nobody of B linked as the opener.
    $theirs = asTenant($this->b, fn () => Ticket::first());
    expect($theirs->only(['title', 'priority', 'contact_name', 'device_name', 'source', 'reported_by', 'status']))
        ->toBe(['title' => 'Core switch down', 'priority' => 'high', 'contact_name' => 'Somsri', 'device_name' => 'Core SW', 'source' => 'partner', 'reported_by' => null, 'status' => 'new'])
        ->and($theirs->description)->toStartWith('Please check on site')
        ->and($theirs->ticket_no)->not->toBeNull();

    $this->actingAs($this->adminB)->get("/tickets/{$theirs->ulid}")
        ->assertInertia(fn (Assert $page) => $page->where('forwards.from', ['company' => 'Default', 'ticket_no' => $ticket->ticket_no, 'by' => 'Tech A']));

    // B works on it; A sees each move on its own ticket.
    $techB = userWithRole('technician', ['name' => 'Tech B'], $this->b);
    $this->actingAs($this->adminB)->post("/tickets/{$theirs->ulid}/assign", ['assignee_id' => $techB->id])->assertSessionHasNoErrors();
    asTenant($this->b, fn () => checkWarranty($theirs->fresh(), $techB));
    $this->actingAs($techB)->post("/tickets/{$theirs->ulid}/move", ['action' => 'start'])->assertSessionHasNoErrors();

    $this->actingAs($this->tech)->get("/tickets/{$ticket->ulid}")->assertInertia(fn (Assert $page) => $page
        ->where('forwards.tickets.0.company', 'Beta')
        ->where('forwards.tickets.0.ticket_no', $theirs->ticket_no)
        ->where('forwards.tickets.0.status', 'in_progress')
        ->where('forwards.tickets.0.assignee', 'Tech B'));
    expect($ticket->events()->where('type', 'comment')->where('is_internal', true)->pluck('body')->all())
        ->toHaveCount(2)
        ->sequence(fn ($body) => $body->toContain($theirs->ticket_no), fn ($body) => $body->toContain('Tech B'));
});

it('forwards only to companies that take tickets from us', function () {
    ($this->share)(['activate' => true, 'abilities' => ['parts.view']]);
    $ticket = openTicket($this->tech);

    $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/forward", ['company' => $this->b->id])->assertForbidden();
    $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/forward", ['company' => $this->c->id])->assertForbidden();
    expect(asTenant($this->b, fn () => Ticket::count()))->toBe(0);
});
