<?php

use App\Modules\Asset\Models\CheckoutFulfillment;
use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Inventory\Actions\CollectablePurchases;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Platform\Models\CrossTenantLink;
use App\Modules\Service\Actions\AssignTicket;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Notifications\GoodsArrived;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The goods of a job, from its ticket to its close: asked to be bought from the ticket, the people
 * told when they are in stock, taken out with one press, handed out by the store, and received when
 * the technician closes the job. The job may be put on hold meanwhile. Also through the central purchaser.
 */

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
    $this->travelTo('2026-10-01 10:00');
    $this->admin = userWithRole('admin_company', ['name' => 'Admin']);
    $this->desk = userWithRole('helpdesk', ['name' => 'Desk']);
    $this->tech = userWithRole('technician', ['name' => 'Tech A']);
    // Assigned to the technician, being worked on.
    $this->newJob = function (): Ticket {
        $ticket = openTicket($this->desk, ['device_serial' => 'DEV-9']);
        app(AssignTicket::class)->handle($ticket, $this->tech->id, $this->desk);
        $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/move", ['action' => 'start'])->assertSessionHasNoErrors();

        return $ticket->fresh();
    };
    $this->ticket = ($this->newJob)();
    $this->ask = function ($user, array $data = []) {
        return $this->actingAs($user)->post('/purchase-requests', [
            'purpose' => 'replace', 'replaced_serial' => 'DEV-9', 'for_internal' => true, 'ticket_id' => $this->ticket->id,
            'item_name' => 'SSD 480GB', 'quantity' => 1, 'unit' => 'ชิ้น', 'links' => ['https://shop.example.com/ssd'], 'needed_by' => '2026-10-10', ...$data,
        ])->assertSessionHasNoErrors();
    };
    $this->arrive = function (PurchaseRequest $pr, $buyer = null, int $qty = 1) {
        $buyer ??= $this->admin;
        if ($pr->fresh()?->status === 'pending' || $pr->status === 'pending') {
            $this->actingAs($buyer)->post("/purchase-requests/{$pr->ulid}/move", ['action' => 'approve']);
        }
        $this->actingAs($buyer)->post("/purchase-requests/{$pr->ulid}/receipts", ['quantity' => $qty, 'item_kind' => 'part'])->assertSessionHasNoErrors();
    };
    $this->collect = function (PurchaseRequest $pr): CheckoutRequest {
        $this->actingAs($this->tech)->post("/tickets/{$this->ticket->ulid}/purchases", ['purchase' => $pr->id])->assertSessionHasNoErrors();

        return CheckoutRequest::latest('id')->first();
    };
    $this->handOut = fn (CheckoutRequest $request) => $request->items()->get()->each(fn ($item) => $this->actingAs($this->admin)
        ->post("/checkout-items/{$item->id}/fulfill", ['qty' => $item->qty_requested])->assertSessionHasNoErrors());
    $this->close = fn (?Ticket $ticket = null) => $this->actingAs($this->tech)
        ->post('/tickets/'.($ticket ?? $this->ticket)->ulid.'/move', ['action' => 'resolve'])->assertSessionHasNoErrors();
    $this->pending = fn () => collect($this->actingAs($this->tech)->get("/tickets/{$this->ticket->ulid}")
        ->viewData('page')['props']['pendingGoods'])->pluck('step')->all();
    $this->toCollect = fn ($user = null) => collect($this->actingAs($user ?? $this->tech)->get('/my-work')->assertOk()
        ->viewData('page')['props']['todo'])->where('kind', 'collect')->values();
});

it('goes from the ticket to the purchase, the stock, the technician and the close, typing it once', function () {
    // Asked from the ticket: its form knows the job, and leads back to it.
    $this->actingAs($this->tech)->get("/purchase-requests/create?ticket={$this->ticket->id}&item=SSD")->assertInertia(fn (Assert $page) => $page
        ->where('item', 'SSD')->where('ticket.id', $this->ticket->id)->where('ticket.device_serial', 'DEV-9'));
    ($this->ask)($this->tech, ['from_ticket' => true])->assertRedirect("/tickets/{$this->ticket->ulid}");
    $pr = PurchaseRequest::sole();
    expect(($this->pending)())->toBe(['purchasing'])->and(($this->toCollect)())->toHaveCount(0);
    $this->actingAs($this->tech)->get("/tickets/{$this->ticket->ulid}")->assertInertia(fn (Assert $page) => $page
        ->where('purchases.0.pr_no', $pr->pr_no)->where('purchases.0.status', 'pending')
        ->where('purchaseUrl', route('inventory.purchase-requests.create', ['ticket' => $this->ticket->id])));

    // In stock: the technician is told, with the way to the ticket.
    ($this->arrive)($pr);
    Notification::assertSentToTimes($this->tech, GoodsArrived::class, 1); // asked for it and has the job: once
    Notification::assertSentTo($this->tech, GoodsArrived::class, fn (GoodsArrived $mail) => $mail->toMail($this->tech)->actionUrl === route('service.tickets.show', $this->ticket)
        && str_contains($mail->toMail($this->tech)->subject, 'SSD 480GB × 1'));
    Notification::assertNotSentTo($this->admin, GoodsArrived::class);
    expect($this->ticket->events()->latest('id')->first()->body)->toContain($pr->pr_no)
        ->and(($this->toCollect)())->toHaveCount(1)
        ->and(($this->toCollect)()[0]['href'])->toBe(route('service.tickets.show', $this->ticket).'#collect')
        ->and(($this->pending)())->toBe(['collect']);

    // One press; the store still hands it out.
    $checkout = ($this->collect)($pr);
    expect(($this->toCollect)())->toHaveCount(0)->and(($this->pending)())->toBe(['hand_out']);
    ($this->handOut)($checkout);
    expect(($this->pending)())->toBe([])
        ->and($checkout->fresh()->status)->toBe('fulfilled')
        ->and($pr->fresh()->status)->toBe('issued');

    // The job closed: received, and every paper of it is done.
    ($this->close)();
    expect($this->ticket->fresh()->status)->toBe('closed')
        ->and($checkout->fresh()->status)->toBe('closed')
        ->and(CheckoutFulfillment::sole()->received_by_name)->toBe('Tech A')
        ->and($pr->fresh()->status)->toBe('completed');
});

it('tells both whoever asked and the technician, and leads to the purchase when there is no ticket', function () {
    ($this->ask)($this->desk);
    ($this->arrive)(PurchaseRequest::latest('id')->first());
    Notification::assertSentToTimes($this->desk, GoodsArrived::class, 1);
    Notification::assertSentToTimes($this->tech, GoodsArrived::class, 1);

    ($this->ask)($this->desk, ['ticket_id' => null, 'item_name' => 'Mouse']);
    $pr = PurchaseRequest::latest('id')->first();
    ($this->arrive)($pr);
    Notification::assertSentToTimes($this->tech, GoodsArrived::class, 1);
    Notification::assertSentTo($this->desk, GoodsArrived::class, fn (GoodsArrived $mail) => $mail->toMail($this->desk)->actionUrl === route('inventory.purchase-requests.show', $pr));
});

it('receives on closing only what was handed out for that job and not reported as wrong', function () {
    $other = ($this->newJob)();
    $ram = createPart(['code' => 'RAM8', 'name' => 'RAM 8GB'], stock: 20);
    $request = function (array $tickets) use ($ram): CheckoutRequest {
        $this->actingAs($this->desk)->post('/checkout-requests', [
            'borrower_user_id' => $this->tech->id, 'submit' => true,
            'items' => array_map(fn (Ticket $ticket) => ['item_type' => 'part', 'part_id' => $ram->id, 'qty' => 1, 'ticket_id' => $ticket->id,
                'purpose' => 'replace', 'for_internal' => true, 'replaced_serial' => 'X'], $tickets),
        ])->assertSessionHasNoErrors();
        $made = CheckoutRequest::latest('id')->first();
        $this->actingAs($this->admin)->post("/checkout-requests/{$made->ulid}/approve")->assertSessionHasNoErrors();

        return $made;
    };
    $shared = $request([$this->ticket, $other]);
    ($this->handOut)($shared);
    $reported = $request([$this->ticket]);
    ($this->handOut)($reported);
    $this->actingAs($this->tech)->post("/checkout-requests/{$reported->ulid}/confirm-receipt", ['report' => true, 'receipt_issue' => 'Short'])->assertSessionHasNoErrors();
    $waiting = $request([$this->ticket]); // approved, not handed out

    ($this->close)();
    $received = fn (CheckoutRequest $r) => $r->items()->with('fulfillments')->get()->map(fn ($item) => $item->fulfillments->first()?->received_at !== null)->all();
    expect($received($shared))->toBe([true, false])->and($shared->fresh()->status)->toBe('fulfilled')
        ->and($received($reported))->toBe([false])->and($reported->fresh()->status)->toBe('fulfilled')
        ->and($waiting->fresh()->status)->toBe('approved');

    // The other job closed too: nothing is left on the shared request.
    ($this->close)($other);
    expect($shared->fresh()->status)->toBe('closed');
});

it('puts the job on hold with what it waits for, and drops the reminder of a job closed without the goods', function () {
    ($this->ask)($this->tech);
    $this->actingAs($this->tech)->post("/tickets/{$this->ticket->ulid}/move", ['action' => 'hold', 'comment' => 'รออะไหล่: SSD'])->assertSessionHasNoErrors();
    expect($this->ticket->fresh()->on_hold_since)->not->toBeNull();

    // Still offered on a job on hold.
    $pr = PurchaseRequest::sole();
    ($this->arrive)($pr);
    expect(($this->toCollect)())->toHaveCount(1);
    $this->actingAs($this->tech)->get("/tickets/{$this->ticket->ulid}/close")->assertInertia(fn (Assert $page) => $page->where('pendingGoods.0.step', 'collect'));

    $this->actingAs($this->tech)->post("/tickets/{$this->ticket->ulid}/move", ['action' => 'start'])->assertSessionHasNoErrors();
    ($this->close)();
    expect(($this->toCollect)())->toHaveCount(0)
        ->and($pr->fresh()->status)->toBe('registered');
});

it('is not ready to close while something is still to be bought', function () {
    $ram = createPart(['code' => 'RAM8', 'name' => 'RAM 8GB'], stock: 5);
    ($this->ask)($this->tech);
    $this->actingAs($this->desk)->post('/checkout-requests', [
        'borrower_user_id' => $this->tech->id, 'submit' => true,
        'items' => [['item_type' => 'part', 'part_id' => $ram->id, 'qty' => 1, 'ticket_id' => $this->ticket->id, 'purpose' => 'delivery', 'for_internal' => true]],
    ])->assertSessionHasNoErrors();
    $checkout = CheckoutRequest::sole();
    $this->actingAs($this->admin)->post("/checkout-requests/{$checkout->ulid}/approve")->assertSessionHasNoErrors();
    ($this->handOut)($checkout);
    $this->actingAs($this->tech)->post("/checkout-requests/{$checkout->ulid}/confirm-receipt")->assertSessionHasNoErrors();

    // A delivery received, but the purchase is not here: the job is not closed on its own.
    expect($checkout->fresh()->status)->toBe('closed')
        ->and($this->ticket->fresh()->status)->toBe('in_progress');
});

it('tells the people of the asking company when the central purchaser has it, and nobody else', function () {
    $b = createTenant('beta');
    $adminB = userWithRole('admin_company', ['name' => 'Admin B'], $b);
    $c = createTenant('gamma');
    $techC = userWithRole('technician', ['name' => 'Tech C'], $c);
    config(['tenancy.checkout_group' => array_map(fn ($t) => $t->fresh()->company_code, [$this->tenant, $b, $c]), 'tenancy.checkout_group_purchaser' => $b->fresh()->company_code]);

    ($this->ask)($this->desk, ['from_ticket' => true])->assertRedirect("/tickets/{$this->ticket->ulid}");
    expect(($this->pending)())->toBe(['purchasing']);
    $pr = asTenant($b, fn () => PurchaseRequest::sole());
    ($this->arrive)($pr, $adminB);

    foreach ([$this->desk, $this->tech] as $user) {
        Notification::assertSentTo($user, GoodsArrived::class, fn (GoodsArrived $mail) => $mail->goods['company'] === 'Beta'
            && $mail->toMail($user)->actionUrl === route('service.tickets.show', $this->ticket));
        expect(($this->toCollect)($user))->toHaveCount(1);
    }
    Notification::assertNotSentTo([$adminB, $techC], GoodsArrived::class);
    expect(($this->toCollect)($techC))->toHaveCount(0)
        ->and(($this->pending)())->toContain('collect');
});

it('shows and does nothing for a ticket of another company', function () {
    ($this->ask)($this->tech);
    ($this->arrive)(PurchaseRequest::sole());
    $other = userWithRole('admin_company', ['name' => 'Other'], createTenant('other'));

    expect(($this->toCollect)($other))->toHaveCount(0);
    $this->actingAs($other)->get("/purchase-requests/create?ticket={$this->ticket->id}")->assertInertia(fn (Assert $page) => $page->where('ticket', null));
    $this->actingAs($other)->get("/tickets/{$this->ticket->ulid}")->assertNotFound();
    $this->actingAs($other)->post("/tickets/{$this->ticket->ulid}/move", ['action' => 'resolve'])->assertNotFound();
});

it('counts goods of the central purchaser once, and never drops old ones behind newer purchases', function () {
    $b = createTenant('beta');
    $adminB = userWithRole('admin_company', ['name' => 'Admin B'], $b);
    config(['tenancy.checkout_group' => array_map(fn ($t) => $t->fresh()->company_code, [$this->tenant, $b]), 'tenancy.checkout_group_purchaser' => $b->fresh()->company_code]);
    ($this->ask)($this->desk, ['quantity' => 2]);
    ($this->arrive)(asTenant($b, fn () => PurchaseRequest::sole()), $adminB, 1);

    // One of two came: one to take out, one still to come.
    $pending = collect($this->actingAs($this->tech)->get("/tickets/{$this->ticket->ulid}")->viewData('page')['props']['pendingGoods']);
    expect($pending->map(fn (array $row) => $row['step'].' '.$row['item'])->sort()->values()->all())
        ->toBe(['collect SSD 480GB × 1 ชิ้น', 'purchasing SSD 480GB × 1 ชิ้น']);

    $link = CrossTenantLink::where('target_type', CrossTenantLink::TARGET_PURCHASE)->sole();
    foreach (range(1, CollectablePurchases::LIMIT) as $i) {
        $link->replicate()->fill(['target_id' => 900000 + $i])->save();
    }
    expect(($this->toCollect)($this->desk))->toHaveCount(1);
});
