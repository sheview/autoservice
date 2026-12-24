<?php

use App\Modules\Service\Actions\AssignTicket;
use App\Modules\Service\Models\Ticket;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/* Closing a job from the ticket page, in one box (FinishTicket). */

beforeEach(function () {
    Storage::fake('public');
    $this->helpdesk = userWithRole('helpdesk');
    $this->tech = userWithRole('technician');
    $this->ticket = openTicket($this->helpdesk, ['customer_id' => createCustomer()->id], warrantyChecked: false, reportFilled: false);
    app(AssignTicket::class)->handle($this->ticket, $this->tech->id, $this->helpdesk);
    $this->finish = fn (array $data = [], $user = null) => $this->actingAs($user ?? $this->tech)
        ->post("/tickets/{$this->ticket->ulid}/finish", $data + ['cause' => 'เปลี่ยนหมึก', 'approver_name' => 'Khun A', 'warranty_status' => 'out_of_warranty']);
});

it('closes a job not started yet in one go, with the signed sheet', function () {
    $this->actingAs($this->tech)->get("/tickets/{$this->ticket->ulid}")
        ->assertInertia(fn (Assert $page) => $page->where('closing.asks_warranty', true)->has('closing.solutions.0'));

    ($this->finish)(['signed_sheet' => UploadedFile::fake()->image('s.jpg')])->assertSessionHasNoErrors();

    $ticket = $this->ticket->fresh();
    expect($ticket->only(['status', 'cause', 'approver_name', 'warranty_status']))->toBe([
        'status' => Ticket::STATUS_CLOSED, 'cause' => 'เปลี่ยนหมึก', 'approver_name' => 'Khun A', 'warranty_status' => 'out_of_warranty',
    ])->and($ticket->responded_at)->not->toBeNull()->and($ticket->closed_at)->not->toBeNull()
        ->and($ticket->getMedia(Ticket::PHOTOS)->sole()->getCustomProperty('stage'))->toBe('signed_sheet');

    $this->get("/tickets/{$ticket->ulid}")->assertInertia(fn (Assert $page) => $page->where('closing', null));
    ($this->finish)()->assertSessionHasErrors('ticket');
});

it('opens the box on the ticket list too, for the row pressed', function () {
    $box = fn ($user, string $ulid) => $this->actingAs($user)->get("/tickets?close={$ulid}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->missing('closing')->reloadOnly('closing', fn (Assert $reload) => $this->box = $reload->toArray()['props']['closing']));

    $box($this->tech, $this->ticket->ulid);
    expect($this->box)->toMatchArray(['ulid' => $this->ticket->ulid, 'asks_warranty' => true, 'pending_goods' => []]);
    $box(userWithRole('technician'), $this->ticket->ulid);
    expect($this->box)->toBeNull();
    $theirs = asTenant(createTenant('third'), fn () => openTicket(userWithRole('helpdesk'), ['customer_id' => createCustomer()->id]));
    $box($this->helpdesk, $theirs->ulid);
    expect($this->box)->toBeNull();
});

it('changes nothing while something is missing', function () {
    ($this->finish)(['warranty_status' => null])->assertSessionHasErrors('warranty_status');
    ($this->finish)(['cause' => '', 'approver_name' => ''])->assertSessionHasErrors(['cause', 'approver_name']);
    expect($this->ticket->fresh()->only(['status', 'cause']))->toBe(['status' => Ticket::STATUS_ASSIGNED, 'cause' => null]);
});

it('is only for who may finish the job, of its own company', function () {
    ($this->finish)([], userWithRole('technician'))->assertForbidden();
    ($this->finish)([], userWithRole('customer_it', ['customer_id' => $this->ticket->customer_id]))->assertForbidden();

    $other = createTenant('other');
    $theirs = asTenant($other, fn () => openTicket(userWithRole('helpdesk'), ['customer_id' => createCustomer()->id]));
    $this->actingAs($this->helpdesk)->post("/tickets/{$theirs->ulid}/finish", ['cause' => 'x', 'approver_name' => 'x', 'warranty_status' => 'in_warranty'])->assertNotFound();
});
