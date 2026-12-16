<?php

use App\Modules\Platform\Actions\SaveAlertSettings;
use App\Modules\Platform\Jobs\DeliverAlert;
use App\Modules\Service\Actions\AssignTicket;
use App\Modules\Service\Actions\MoveTicket;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Support\TicketViewLink;
use App\Modules\Tenancy\Support\CompanyCodes;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The link in the company's alerts (LINE, Telegram, e-mail): the ticket on a phone without signing
 * in, read only, while the job is open and for a week after it was closed.
 */

beforeEach(function () {
    CompanyCodes::forget();
    config(['app.url' => 'http://localhost', 'tenancy.public_links' => 'path']);
    $this->helpdesk = userWithRole('helpdesk', ['name' => 'Desk One']);
    $this->tech = userWithRole('technician', ['name' => 'Tech One']);
    $this->ticket = openTicket($this->helpdesk, ['title' => 'Printer jam', 'contact_name' => 'Khun Customer', 'description' => 'Paper stuck']);
    app(AssignTicket::class)->handle($this->ticket, $this->tech->id, $this->helpdesk);
    $this->path = fn (Ticket $ticket) => parse_url(TicketViewLink::url($ticket), PHP_URL_PATH);
});

it('shows the ticket without signing in, read only', function () {
    $path = ($this->path)($this->ticket);
    expect($path)->toBe("/t/{$this->tenant->company_code}/view/{$this->ticket->ulid}/".TicketViewLink::signature($this->ticket));

    auth()->logout();
    $this->get($path)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('Service/TicketView')
        ->where('page.ticket.ticket_no', $this->ticket->ticket_no)
        ->where('page.ticket.title', 'Printer jam')
        ->where('page.ticket.contact_name', 'Khun Customer')
        ->where('page.ticket.assignee', 'Tech One')
        ->where('page.ticket.status', Ticket::STATUS_ASSIGNED));

    // nothing to post to: the link only shows
    $this->post($path)->assertMethodNotAllowed();
});

it('refuses a wrong signature, another ticket\'s, or another company\'s', function () {
    $other = openTicket($this->helpdesk, ['title' => 'Other job']);
    $wrong = "/t/{$this->tenant->company_code}/view/{$this->ticket->ulid}/".TicketViewLink::signature($other);
    $this->get($wrong)->assertInertia(fn (Assert $page) => $page->where('page', null));
    $this->get("/t/{$this->tenant->company_code}/view/{$this->ticket->ulid}/".str_repeat('a', 40))->assertInertia(fn (Assert $page) => $page->where('page', null));

    // the right link under another company's code finds nothing
    $theirs = createTenant('other');
    $this->get("/t/{$theirs->company_code}/view/{$this->ticket->ulid}/".TicketViewLink::signature($this->ticket))
        ->assertInertia(fn (Assert $page) => $page->where('page', null));
});

it('works for a week after the job is closed, then no longer', function () {
    $this->travelTo('2026-06-10 10:00');
    app(MoveTicket::class)->handle($this->ticket, 'start', $this->tech);
    app(MoveTicket::class)->handle($this->ticket, 'resolve', $this->tech);
    $path = ($this->path)($this->ticket->fresh());

    $this->travelTo('2026-06-16 10:00');
    $this->get($path)->assertInertia(fn (Assert $page) => $page->where('page.ticket.status', Ticket::STATUS_CLOSED));
    $this->travelTo('2026-06-18 10:00');
    $this->get($path)->assertInertia(fn (Assert $page) => $page->where('page', null));
});

it('puts the link in the company\'s alerts', function () {
    Queue::fake();
    app(SaveAlertSettings::class)->handle($this->tenant, [
        'events' => ['ticket_resolved'],
        'line' => ['enabled' => true, 'to' => 'Cgroup', 'token' => 'line-token'],
        'telegram' => ['enabled' => false, 'chat_id' => '', 'token' => ''],
        'mail' => ['enabled' => false, 'recipients' => []],
    ]);
    app(MoveTicket::class)->handle($this->ticket, 'start', $this->tech);
    app(MoveTicket::class)->handle($this->ticket, 'resolve', $this->tech);

    Queue::assertPushed(DeliverAlert::class, fn (DeliverAlert $job) => $job->event === 'ticket_resolved'
        && $job->url === TicketViewLink::url($this->ticket));
});
