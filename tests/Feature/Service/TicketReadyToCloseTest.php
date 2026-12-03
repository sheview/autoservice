<?php

use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Service\Actions\AssignTicket;
use App\Modules\Service\Models\Ticket;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * A ticket whose issue/loan requests are all done: marked done by itself when everything was
 * taken out to deliver work (no repair), else shown "ready to close" and closed in bulk.
 */

beforeEach(function () {
    $this->travelTo('2026-10-01 10:00');
    $this->admin = userWithRole('admin_company', ['name' => 'Admin Boss']);
    $this->desk = userWithRole('helpdesk', ['name' => 'Desk One']);
    $this->tech = userWithRole('technician', ['name' => 'Tech One']);
    $this->ram = createPart(['code' => 'RAM8', 'name' => 'RAM 8GB', 'unit' => 'แผง'], stock: 20);

    // Assigned to the technician; the warranty not checked (nothing to repair on a delivery).
    $this->ticketFor = function (): Ticket {
        $ticket = openTicket($this->desk, [], warrantyChecked: false, reportFilled: false);
        app(AssignTicket::class)->handle($ticket, $this->tech->id, $this->desk);

        return $ticket->fresh();
    };
    // Asked for the ticket, approved and handed out to the technician; not received yet.
    $this->handedOut = function (Ticket $ticket, string $purpose = 'delivery'): CheckoutRequest {
        $item = ['purpose' => $purpose, 'for_internal' => true, 'item_type' => 'part', 'part_id' => $this->ram->id, 'qty' => 1];
        if ($purpose === 'replace') {
            $item['replaced_serial'] = 'OLD-SN-1';
        }
        $this->actingAs($this->desk)->post('/checkout-requests', [
            'borrower_user_id' => $this->tech->id, 'ticket_id' => $ticket->id, 'submit' => true, 'items' => [$item],
        ])->assertSessionHasNoErrors();
        $request = CheckoutRequest::latest('id')->first();
        $this->actingAs($this->admin)->post("/checkout-requests/{$request->ulid}/approve")->assertSessionHasNoErrors();
        $this->actingAs($this->desk)->post('/checkout-items/'.$request->items()->sole()->id.'/fulfill', ['qty' => 1])->assertSessionHasNoErrors();

        return $request->fresh();
    };
    $this->receive = fn (CheckoutRequest $request) => $this->actingAs($this->tech)
        ->post("/checkout-requests/{$request->ulid}/confirm-receipt")->assertSessionHasNoErrors();
});

it('marks a ticket of deliveries done by itself once what was handed out has been received', function () {
    $ticket = ($this->ticketFor)();
    $request = ($this->handedOut)($ticket);
    // handed out, not received yet: still running
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_ASSIGNED);

    ($this->receive)($request);

    $ticket = $ticket->fresh();
    expect($request->fresh()->status)->toBe(CheckoutRequest::STATUS_CLOSED)
        ->and($ticket->status)->toBe(Ticket::STATUS_RESOLVED)
        ->and($ticket->cause)->toContain("ส่งมอบตามใบเบิก {$request->request_no}")->toContain('Tech One')
        ->and($ticket->approver_name)->toBe('Tech One')
        // no device: no warranty was made up
        ->and($ticket->warranty_status)->toBeNull();
});

it('waits for every request of the ticket', function () {
    $ticket = ($this->ticketFor)();
    $first = ($this->handedOut)($ticket);
    $second = ($this->handedOut)($ticket);

    ($this->receive)($first);
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_ASSIGNED);

    ($this->receive)($second);
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_RESOLVED)
        ->and($ticket->fresh()->cause)->toContain($first->request_no)->toContain($second->request_no);
});

it('leaves a repair to the technician, shown ready to close, and closes ticked ones in bulk', function () {
    $repair = ($this->handedOut)($ticket = ($this->ticketFor)(), 'replace');
    ($this->receive)($repair);
    $other = ($this->ticketFor)();

    // not done by itself: something was replaced
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_ASSIGNED);

    $rows = fn (string $url = '/tickets') => collect($this->actingAs($this->tech)->get($url)->assertOk()->viewData('page')['props']['tickets']['data']);
    expect($rows()->firstWhere('ulid', $ticket->ulid)['ready'])->toBeTrue()
        ->and($rows()->firstWhere('ulid', $other->ulid)['ready'])->toBeFalse()
        ->and($rows('/tickets?ready=1')->pluck('ulid')->all())->toBe([$ticket->ulid]);
    $this->actingAs($this->tech)->get('/my-work')->assertInertia(fn (Assert $page) => $page
        ->where('todo', fn ($todo) => collect($todo)->firstWhere('key', "ticket-{$ticket->id}")['ready'] === true));

    // A repair still needs its warranty checked to start: checked, then both ticked.
    $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/warranty", ['warranty_status' => 'out_of_warranty'])->assertSessionHasNoErrors();
    $this->actingAs($this->tech)->post('/tickets/resolve-ready', ['tickets' => [$ticket->ulid, $other->ulid]])
        ->assertSessionHas('success')->assertSessionHas('warning', fn ($message) => str_contains($message, $other->ticket_no));

    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_RESOLVED)
        ->and($ticket->fresh()->cause)->toContain("ใช้ของตามใบเบิก {$repair->request_no}")
        ->and($other->fresh()->status)->toBe(Ticket::STATUS_ASSIGNED);
});

it('closes in bulk only what the user may finish and see', function () {
    $ticket = ($this->ticketFor)();
    $repair = ($this->handedOut)($ticket, 'replace');
    ($this->receive)($repair);
    $this->actingAs($this->tech)->post("/tickets/{$ticket->ulid}/warranty", ['warranty_status' => 'out_of_warranty'])->assertSessionHasNoErrors();

    $this->actingAs(userWithRole('user'))->post('/tickets/resolve-ready', ['tickets' => [$ticket->ulid]]);
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_ASSIGNED);

    asTenant(createTenant('other'), function () use ($ticket) {
        $this->actingAs(userWithRole('admin_company'))->post('/tickets/resolve-ready', ['tickets' => [$ticket->ulid]]);
    });
    expect($ticket->fresh()->status)->toBe(Ticket::STATUS_ASSIGNED);
});
