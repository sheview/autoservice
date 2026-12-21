<?php

use App\Modules\Asset\Actions\TicketCheckoutState;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Inventory\Models\Part;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Platform\Models\CrossTenantLink;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Central purchasing of the checkout group: the other companies' purchase requests are made in the
 * purchaser company, which buys into its own stock and hands what came to whoever asked.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-10-01 10:00');
    // A (the test's default tenant) buys through B.
    $this->a = $this->tenant;
    $this->tech = userWithRole('technician', ['name' => 'Tech A']);
    $this->adminA = userWithRole('admin_company', ['name' => 'Admin A']);
    $this->ticket = openTicket($this->tech);

    $this->b = createTenant('beta');
    $this->adminB = userWithRole('admin_company', ['name' => 'Admin B'], $this->b);
    $this->c = createTenant('gamma');

    $this->group = fn (array $tenants, $purchaser) => config([
        'tenancy.checkout_group' => array_map(fn ($t) => $t->fresh()->company_code, $tenants),
        'tenancy.checkout_group_purchaser' => $purchaser?->fresh()->company_code ?? '',
    ]);
    $this->payload = [
        'purpose' => 'replace', 'replaced_serial' => 'OLD-1', 'for_internal' => true, 'ticket_id' => $this->ticket->id,
        'item_name' => 'SFP 10G LR', 'quantity' => 2, 'unit' => 'ชิ้น', 'unit_price' => '1500', 'links' => ['https://shop.example.com/sfp'], 'reason' => 'Uplink down', 'needed_by' => '2026-10-10',
    ];
    $this->todo = fn ($user) => collect($this->actingAs($user)->get('/my-work?month=2026-10')->viewData('page')['props']['todo'])
        ->filter(fn (array $item) => in_array($item['kind'], ['shared', 'loan', 'purchase'], true))
        ->map(fn (array $item) => [$item['kind'], $item['when']])->values()->all();
});

it('sends the purchase requests of the group to the central purchaser, which buys and hands over to whoever asked', function () {
    ($this->group)([$this->a, $this->b], $this->b);

    $this->actingAs($this->tech)->get('/purchase-requests/create')->assertInertia(fn (Assert $page) => $page->where('central', 'Beta'));
    $this->actingAs($this->tech)->post('/purchase-requests', $this->payload)
        ->assertSessionHasNoErrors()->assertRedirect('/purchase-requests');

    // Made in B, by name; nothing in A.
    expect(PurchaseRequest::count())->toBe(0);
    $pr = asTenant($this->b, fn () => PurchaseRequest::sole());
    expect($pr->only(['requested_by', 'requested_by_name', 'ticket_id', 'quantity', 'status']))
        ->toBe(['requested_by' => null, 'requested_by_name' => 'Tech A (Default)', 'ticket_id' => null, 'quantity' => 2, 'status' => 'pending'])
        ->and($pr->reason)->toContain('ขอซื้อให้ Default')
        ->and($pr->description)->toContain($this->ticket->ticket_no);
    expect(CrossTenantLink::sole()->only(['source_id', 'target_type', 'target_id']))
        ->toBe(['source_id' => $this->ticket->id, 'target_type' => 'purchase_request', 'target_id' => $pr->id]);

    // B decides and buys; A's asker follows it in "my work".
    expect(($this->todo)($this->tech))->toBe([['shared', 'shared_purchase_pending']])
        ->and(collect(($this->todo)($this->adminB))->pluck(0)->all())->toContain('purchase');
    $this->actingAs($this->adminB)->get("/purchase-requests/{$pr->ulid}")->assertInertia(fn (Assert $page) => $page
        ->where('askedBy', ['company' => 'Default', 'ticket_no' => $this->ticket->ticket_no, 'by' => 'Tech A'])
        ->where('issueUrl', null));

    $move = fn (string $action, ?string $note = null) => $this->actingAs($this->adminB)->post("/purchase-requests/{$pr->ulid}/move", ['action' => $action, 'note' => $note])->assertSessionHasNoErrors();
    $move('approve');
    $move('order', 'PO-1');
    expect(($this->todo)($this->tech))->toBe([['shared', 'shared_purchase_ordered']]);

    // Received into B's stock (a new part of B), partly then all: then the purchase is done with.
    $this->actingAs($this->adminB)->post("/purchase-requests/{$pr->ulid}/receipts", ['quantity' => 1, 'item_kind' => 'part'])->assertSessionHasNoErrors();
    expect(($this->todo)($this->tech))->toBe([['shared', 'shared_purchase_arrived']]);
    $this->actingAs($this->adminB)->post("/purchase-requests/{$pr->ulid}/receipts", ['quantity' => 1])->assertSessionHasNoErrors();
    $partB = asTenant($this->b, fn () => Part::sole());
    expect((int) $partB->qty_on_hand)->toBe(2)
        ->and(Part::count())->toBe(0)
        ->and(($this->todo)($this->tech))->toBe([]);
    $this->actingAs($this->adminB)->post("/purchase-requests/{$pr->ulid}/hand-out")->assertNotFound();

    // A's technician asks B for it for the job, like for any of B's stock; B approves and hands it out.
    $this->actingAs($this->tech)->post('/shared-search/requests', [
        'company' => $this->b->id, 'ticket_id' => $this->ticket->id, 'items' => [['item_type' => 'part', 'id' => $partB->id, 'qty' => 2]],
    ])->assertSessionHasNoErrors();
    $checkout = asTenant($this->b, fn () => CheckoutRequest::sole());
    expect($checkout->only(['borrower_name', 'ticket_id']))->toBe(['borrower_name' => 'Tech A (Default)', 'ticket_id' => null]);
    $this->actingAs($this->adminB)->post("/checkout-requests/{$checkout->ulid}/approve")->assertSessionHasNoErrors();
    $this->actingAs($this->adminB)->post('/checkout-items/'.asTenant($this->b, fn () => $checkout->items()->sole()->id).'/fulfill', ['qty' => 2])->assertSessionHasNoErrors();
    expect(asTenant($this->b, fn () => (int) $partB->fresh()->qty_on_hand))->toBe(0);
    $this->actingAs($this->tech)->get("/tickets/{$this->ticket->ulid}")->assertInertia(fn (Assert $page) => $page
        ->where('sharedRequests', fn ($rows) => collect($rows)->pluck('type')->sort()->values()->all() === ['checkout', 'purchase']));
});

it('keeps a ticket from ready to close while its purchase is not handed over', function () {
    ($this->group)([$this->a, $this->b], $this->b);
    $this->actingAs($this->tech)->post('/purchase-requests', $this->payload)->assertSessionHasNoErrors();
    $pr = asTenant($this->b, fn () => PurchaseRequest::sole());

    // Its own request in A, done with.
    $ram = createPart(['code' => 'RAM8'], 5);
    $this->actingAs($this->adminA)->post('/checkout-requests', [
        'borrower_user_id' => $this->tech->id, 'ticket_id' => $this->ticket->id, 'submit' => true,
        'items' => [['purpose' => 'replace', 'replaced_serial' => 'OLD-1', 'for_internal' => true, 'item_type' => 'part', 'part_id' => $ram->id, 'qty' => 1]],
    ])->assertSessionHasNoErrors();
    $own = CheckoutRequest::latest('id')->first();
    $this->actingAs($this->adminA)->post("/checkout-requests/{$own->ulid}/approve")->assertSessionHasNoErrors();
    $this->actingAs($this->adminA)->post('/checkout-items/'.$own->items()->sole()->id.'/fulfill', ['qty' => 1])->assertSessionHasNoErrors();
    $this->actingAs($this->tech)->post("/checkout-requests/{$own->ulid}/confirm-receipt")->assertSessionHasNoErrors();

    $ready = fn () => app(TicketCheckoutState::class)->ready([$this->ticket->id]);
    expect($ready())->toBe([]);

    $this->actingAs($this->adminB)->post("/purchase-requests/{$pr->ulid}/move", ['action' => 'reject', 'note' => 'ไม่อนุมัติ'])->assertSessionHasNoErrors();
    expect($ready())->toBe([$this->ticket->id]);
});

it('lets the purchaser and the companies without one buy for themselves', function () {
    // The purchaser's own requests stay there.
    ($this->group)([$this->a, $this->b], $this->a);
    $this->actingAs($this->tech)->get('/purchase-requests/create')->assertInertia(fn (Assert $page) => $page->where('central', null));
    $this->actingAs($this->tech)->post('/purchase-requests', $this->payload)->assertSessionHasNoErrors();
    expect(PurchaseRequest::count())->toBe(1)->and(CrossTenantLink::count())->toBe(0);

    // No purchaser set: each buys for itself.
    ($this->group)([$this->a, $this->b], null);
    $this->actingAs($this->tech)->post('/purchase-requests', $this->payload)->assertSessionHasNoErrors();
    expect(PurchaseRequest::count())->toBe(2);

    // A company outside the group does not buy through the purchaser.
    ($this->group)([$this->b, $this->c], $this->b);
    $this->actingAs($this->tech)->post('/purchase-requests', $this->payload)->assertSessionHasNoErrors();
    expect(PurchaseRequest::count())->toBe(3)->and(asTenant($this->b, fn () => PurchaseRequest::count()))->toBe(0);
});

it('sums up on the issue/loan page what was asked of the group, for the asker and for the approvers', function () {
    ($this->group)([$this->a, $this->b], $this->b);
    $part = asTenant($this->b, fn () => createPart(['code' => 'SFP-01', 'name' => 'SFP 10G'], 3));
    $this->actingAs($this->tech)->post('/shared-search/requests', ['company' => $this->b->id, 'ticket_id' => $this->ticket->id, 'items' => [['item_type' => 'part', 'id' => $part->id, 'qty' => 1]]])
        ->assertSessionHasNoErrors();
    $this->actingAs($this->tech)->post('/purchase-requests', $this->payload)->assertSessionHasNoErrors();
    $other = userWithRole('technician', ['name' => 'Tech Two']);

    $this->actingAs($this->tech)->get('/checkout-requests?tab=shared')->assertInertia(fn (Assert $page) => $page
        ->where('filters.tab', 'shared')
        ->where('requests', null)
        ->where('counts.shared', ['open' => 2, 'pending' => 2, 'coming' => 0, 'return' => 0])
        ->has('otherRequests', 2));
    // Another technician sees none of it; the approver sees everyone's.
    $this->actingAs($other)->get('/checkout-requests')->assertInertia(fn (Assert $page) => $page->where('counts.shared', null)->where('otherRequests', []));
    $this->actingAs($this->adminA)->get('/checkout-requests')->assertInertia(fn (Assert $page) => $page->where('counts.shared.open', 2));
});

it('tells where else in the group a thing is free when it is not here', function () {
    ($this->group)([$this->a, $this->b], $this->b);
    asTenant($this->b, fn () => createPart(['code' => 'SFP-01', 'name' => 'SFP 10G'], 3));
    asTenant($this->c, fn () => createPart(['code' => 'SFP-09', 'name' => 'SFP 10G'], 3));
    createPart(['code' => 'SFP-A', 'name' => 'SFP 10G'], 0);

    $this->actingAs($this->tech)->getJson('/shared-search/elsewhere?q=sfp')->assertOk()
        ->assertExactJson([['id' => $this->b->id, 'name' => 'Beta', 'count' => 1]]);
    $client = userWithRole('customer_it', ['customer_id' => createCustomer()->id]);
    $this->actingAs($client)->getJson('/shared-search/elsewhere?q=sfp')->assertForbidden();
});
