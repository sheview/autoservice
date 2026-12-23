<?php

use App\Modules\Asset\Models\Asset;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Inventory\Models\Part;
use App\Modules\Inventory\Models\PurchaseReceipt;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Platform\Models\CrossTenantLink;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * From purchase to job without filling anything in twice: the receiving form starts with what the
 * request says, the technician takes the goods out from the ticket page with one press, and the
 * purchase is completed when that issue request is closed. Also through the central purchaser.
 */

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-10-01 10:00');
    $this->admin = userWithRole('admin_company', ['name' => 'Admin']);
    $this->tech = userWithRole('technician', ['name' => 'Tech A']);
    $this->ticket = openTicket($this->tech);
    $this->payload = [
        'purpose' => 'replace', 'replaced_serial' => 'OLD-1', 'for_internal' => true, 'ticket_id' => $this->ticket->id,
        'item_name' => 'SSD', 'description' => 'ssd blackberry 480 GB', 'quantity' => 1, 'unit' => 'ชิ้น', 'unit_price' => '1900',
        'links' => ['https://shop.example.com/ssd'], 'reason' => 'x', 'needed_by' => '2026-10-10',
    ];
    $this->bought = function (array $data = [], array $receipt = ['item_kind' => 'part']) {
        $this->actingAs($this->tech)->post('/purchase-requests', [...$this->payload, ...$data])->assertSessionHasNoErrors();
        $pr = PurchaseRequest::latest('id')->first();
        $this->actingAs($this->admin)->post("/purchase-requests/{$pr->ulid}/move", ['action' => 'approve'])->assertSessionHasNoErrors();
        if ($receipt !== []) {
            $this->actingAs($this->admin)->post("/purchase-requests/{$pr->ulid}/receipts", ['quantity' => $pr->quantity, ...$receipt])->assertSessionHasNoErrors();
        }

        return $pr->fresh();
    };
    $this->offered = fn ($user = null, $ticket = null) => $this->actingAs($user ?? $this->tech)
        ->get('/tickets/'.($ticket ?? $this->ticket)->ulid)->assertOk()->viewData('page')['props']['purchasesToCollect'];
    $this->defaults = fn (PurchaseRequest $pr) => $this->actingAs($this->admin)
        ->get("/purchase-requests/{$pr->ulid}")->viewData('page')['props']['receiveDefaults'];
});

it('starts the receiving form with the brand and model the request says', function (string $name, ?string $details, ?string $brand, ?string $model) {
    $pr = ($this->bought)(['item_name' => $name, 'description' => $details], []);
    expect(($this->defaults)($pr))->toMatchArray(['brand' => $brand, 'model' => $model, 'item_kind' => null, 'part_id' => null]);
})->with([
    'an unknown brand after the kind of thing' => ['ssd', 'ssd blackberry 480 GB', 'blackberry', '480 GB'],
    'a common brand in the name' => ['Notebook lenovo E14', 'RAM 16GB', 'Lenovo', 'E14'],
    'no brand to be found' => ['สายแลน', 'CAT6 ยาว 3 เมตร', null, 'CAT6 ยาว 3 เมตร'],
    'a word that is no brand' => ['SSD external 1TB', null, null, null],
    'nothing said' => ['สายแลน', null, null, null],
]);

it('suggests the part of the same name, and does not add another brand or model to its stock', function () {
    $ssd = createPart(['code' => 'SSD-1', 'name' => 'SSD 480GB', 'brand' => 'Kingston', 'part_number' => 'A400'], 1);
    $pr = ($this->bought)(['item_name' => 'ssd 480gb', 'description' => null, 'quantity' => 2], []);
    expect(($this->defaults)($pr))->toBe(['brand' => 'Kingston', 'model' => 'A400', 'item_kind' => 'part', 'asset_category_id' => null, 'part_id' => $ssd->id]);

    $receive = fn (array $data) => $this->actingAs($this->admin)->post("/purchase-requests/{$pr->ulid}/receipts", ['quantity' => 1, 'item_kind' => 'part', ...$data])->assertSessionHasNoErrors();
    $receive(['brand' => 'kingston', 'model' => 'a400']);
    expect((int) $ssd->fresh()->qty_on_hand)->toBe(2);
    $receive(['brand' => 'WD', 'model' => 'Green']);
    expect((int) $ssd->fresh()->qty_on_hand)->toBe(2)
        ->and(Part::where('brand', 'WD')->sole()->only(['part_number', 'qty_on_hand']))->toBe(['part_number' => 'Green', 'qty_on_hand' => 1]);
});

it('starts the next delivery with what the last one was', function () {
    $pr = ($this->bought)(['quantity' => 2], []);
    $this->actingAs($this->admin)->post("/purchase-requests/{$pr->ulid}/receipts", ['quantity' => 1, 'item_kind' => 'part', 'brand' => 'WD', 'model' => 'Green'])->assertSessionHasNoErrors();
    expect(($this->defaults)($pr))->toMatchArray(['brand' => 'WD', 'model' => 'Green', 'item_kind' => 'part', 'part_id' => PurchaseReceipt::sole()->part_id]);
});

it('takes a bought part out from the ticket with one press, and completes the purchase when the request closes', function () {
    $pr = ($this->bought)([], []);
    expect(($this->offered)())->toBe([]);
    $this->actingAs($this->admin)->post("/purchase-requests/{$pr->ulid}/receipts", ['quantity' => 1, 'item_kind' => 'part'])->assertSessionHasNoErrors();
    expect(($this->offered)())->toHaveCount(1)
        ->and(($this->offered)()[0])->toMatchArray(['purchase' => $pr->id, 'link' => null, 'pr_no' => $pr->pr_no, 'qty' => 1, 'for_ticket' => true]);

    $press = fn () => $this->actingAs($this->tech)->post("/tickets/{$this->ticket->ulid}/purchases", ['purchase' => $pr->id]);
    $press()->assertSessionHasNoErrors()->assertRedirect();
    $checkout = CheckoutRequest::sole();
    $item = $checkout->items()->sole();
    expect($checkout->only(['status', 'auto_approved', 'ticket_id', 'borrower_user_id']))
        ->toBe(['status' => 'approved', 'auto_approved' => true, 'ticket_id' => $this->ticket->id, 'borrower_user_id' => $this->tech->id])
        ->and($item->only(['purchase_request_id', 'replaced_serial', 'purpose']))->toBe(['purchase_request_id' => $pr->id, 'replaced_serial' => 'OLD-1', 'purpose' => 'replace']);

    // Pressed again: nothing left to take, nothing made; nor offered on the purchase's page.
    expect(($this->offered)())->toBe([]);
    $press()->assertSessionHasErrors('purchase');
    expect(CheckoutRequest::count())->toBe(1);
    $this->actingAs($this->tech)->get("/purchase-requests/{$pr->ulid}")->assertInertia(fn (Assert $page) => $page->where('issueUrl', null));

    $this->actingAs($this->admin)->post("/checkout-items/{$item->id}/fulfill", ['qty' => 1])->assertSessionHasNoErrors();
    expect($pr->fresh()->status)->toBe('issued');
    $this->actingAs($this->tech)->post("/checkout-requests/{$checkout->ulid}/confirm-receipt")->assertSessionHasNoErrors();
    expect($checkout->fresh()->status)->toBe('closed')
        ->and($pr->fresh()->status)->toBe('completed')
        ->and($pr->events()->pluck('action')->last())->toBe('complete');
});

it('takes a bought asset out the same way', function () {
    $category = createAssetCategory(['name' => 'SSD', 'requires_serial' => true]);
    $pr = ($this->bought)(['quantity' => 2], ['item_kind' => 'asset', 'asset_category_id' => $category->id, 'serials' => "S1\nS2"]);
    $this->actingAs($this->tech)->post("/tickets/{$this->ticket->ulid}/purchases", ['purchase' => $pr->id])->assertSessionHasNoErrors();
    expect(CheckoutRequest::sole()->status)->toBe('approved')
        ->and(CheckoutRequest::sole()->items()->pluck('asset_id')->sort()->values()->all())->toBe(Asset::where('category_id', $category->id)->orderBy('id')->pluck('id')->all());
});

it('waits for every request that takes the purchase out before completing it', function () {
    $pr = ($this->bought)(['quantity' => 2], []);
    $requests = [];
    foreach ([1, 2] as $delivery) {
        $this->actingAs($this->admin)->post("/purchase-requests/{$pr->ulid}/receipts", ['quantity' => 1, 'item_kind' => 'part'])->assertSessionHasNoErrors();
        $this->actingAs($this->tech)->post("/tickets/{$this->ticket->ulid}/purchases", ['purchase' => $pr->id])->assertSessionHasNoErrors();
        $requests[] = $checkout = CheckoutRequest::latest('id')->first();
        $this->actingAs($this->admin)->post('/checkout-items/'.$checkout->items()->sole()->id.'/fulfill', ['qty' => 1])->assertSessionHasNoErrors();
    }
    $confirm = fn ($checkout) => $this->actingAs($this->tech)->post("/checkout-requests/{$checkout->ulid}/confirm-receipt")->assertSessionHasNoErrors();
    $confirm($requests[0]);
    expect($pr->fresh()->status)->toBe('issued');
    $confirm($requests[1]);
    expect($pr->fresh()->status)->toBe('completed');
});

it('offers a purchase without a ticket to whoever asked for it only', function () {
    $pr = ($this->bought)(['ticket_id' => null]);
    expect(($this->offered)()[0])->toMatchArray(['purchase' => $pr->id, 'for_ticket' => false])
        ->and(($this->offered)($this->admin))->toBe([]);
    $this->actingAs($this->admin)->post("/tickets/{$this->ticket->ulid}/purchases", ['purchase' => $pr->id])->assertSessionHasErrors('purchase');

    // Bought for another ticket: not taken out for this one.
    $other = ($this->bought)(['ticket_id' => openTicket($this->tech)->id]);
    $this->actingAs($this->tech)->post("/tickets/{$this->ticket->ulid}/purchases", ['purchase' => $other->id])->assertSessionHasErrors('purchase');
    expect(CheckoutRequest::count())->toBe(0);
});

it('keeps the purchases of another company out of reach', function () {
    $pr = ($this->bought)();
    $b = createTenant('beta');
    $techB = userWithRole('technician', ['name' => 'Tech B'], $b);
    $ticketB = asTenant($b, fn () => openTicket($techB));

    $this->actingAs($techB)->post("/tickets/{$this->ticket->ulid}/purchases", ['purchase' => $pr->id])->assertNotFound();
    $this->actingAs($techB)->post("/tickets/{$ticketB->ulid}/purchases", ['purchase' => $pr->id])->assertSessionHasErrors('purchase');
    expect(asTenant($b, fn () => CheckoutRequest::count()))->toBe(0)
        ->and(asTenant($this->tenant, fn () => CheckoutRequest::count()))->toBe(0);
});

it('takes out what the central purchaser bought, with no second approval, and completes it there', function (bool $named) {
    $b = createTenant('beta');
    $adminB = userWithRole('admin_company', ['name' => 'Admin B'], $b);
    config(['tenancy.checkout_group' => [$this->tenant->fresh()->company_code, $b->fresh()->company_code], 'tenancy.checkout_group_purchaser' => $b->fresh()->company_code]);

    $this->actingAs($this->tech)->post('/purchase-requests', [...$this->payload, 'ticket_id' => $named ? $this->ticket->id : null])->assertSessionHasNoErrors();
    $pr = asTenant($b, fn () => PurchaseRequest::sole());
    $link = CrossTenantLink::sole();
    $this->actingAs($adminB)->post("/purchase-requests/{$pr->ulid}/move", ['action' => 'approve'])->assertSessionHasNoErrors();
    // The line about the asking company's ticket is not taken for the goods.
    expect($this->actingAs($adminB)->get("/purchase-requests/{$pr->ulid}")->viewData('page')['props']['receiveDefaults'])
        ->toMatchArray(['brand' => 'blackberry', 'model' => '480 GB']);
    $this->actingAs($adminB)->post("/purchase-requests/{$pr->ulid}/receipts", ['quantity' => 1, 'item_kind' => 'part'])->assertSessionHasNoErrors();

    expect(($this->offered)()[0])->toMatchArray(['purchase' => null, 'link' => $link->id, 'company' => 'Beta', 'qty' => 1, 'for_ticket' => $named]);
    if (! $named) {
        // Someone else's, for no ticket: neither shown nor given.
        $other = userWithRole('admin_company', ['name' => 'Other']);
        expect(($this->offered)($other))->toBe([]);
        $this->actingAs($other)->post("/tickets/{$this->ticket->ulid}/purchases", ['link' => $link->id])->assertNotFound();
    }

    $this->actingAs($this->tech)->post("/tickets/{$this->ticket->ulid}/purchases", ['link' => $link->id])->assertSessionHasNoErrors();
    $checkout = asTenant($b, fn () => CheckoutRequest::with('items')->sole());
    expect($checkout->only(['status', 'auto_approved', 'ticket_id', 'borrower_name']))
        ->toBe(['status' => 'approved', 'auto_approved' => true, 'ticket_id' => null, 'borrower_name' => 'Tech A (Default)'])
        ->and(($this->offered)())->toBe([]);
    $this->actingAs($this->tech)->post("/tickets/{$this->ticket->ulid}/purchases", ['link' => $link->id])->assertSessionHasErrors('purchase');

    // Nobody confirms receipt in the purchaser company: handed out in full, it closes.
    $this->actingAs($adminB)->post("/checkout-items/{$checkout->items->sole()->id}/fulfill", ['qty' => 1])->assertSessionHasNoErrors();
    expect(asTenant($b, fn () => [$checkout->fresh()->status, $pr->fresh()->status]))->toBe(['closed', 'completed']);
})->with(['for a ticket' => true, 'for no ticket' => false]);
