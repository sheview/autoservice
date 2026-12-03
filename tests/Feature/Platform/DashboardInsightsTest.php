<?php

use App\Modules\Service\Models\Ticket;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * The breakdowns of the home page (TicketInsights) and the tickets to watch: open tickets by
 * status, priority, customer and person; tickets opened per day; SLA met this month; narrowed to
 * a customer or to the user's own work; one company's tickets only.
 */

beforeEach(function () {
    Notification::fake();
    $this->travelTo('2026-10-15 10:00'); // a Thursday
    $this->admin = userWithRole('admin_company');
    $this->tech = userWithRole('technician', ['name' => 'Somchai']);
    $this->acme = createCustomer(['name' => 'Acme']);
    $this->beta = createCustomer(['name' => 'Beta']);
});

/** A ticket set to exactly these fields (status, assignee, SLA times...). */
function ticketWith(array $fields, array $attributes = []): Ticket
{
    $ticket = openTicket(test()->admin, $attributes);
    $ticket->forceFill($fields + ['assignee_id' => null, 'response_due_at' => null, 'resolve_due_at' => null, 'responded_at' => null])->save();

    return $ticket;
}

it('breaks the open tickets down by status, priority, customer and person, and lists the most urgent first', function () {
    $late = ticketWith(['status' => 'in_progress', 'assignee_id' => $this->tech->id, 'resolve_due_at' => now()->subHour()],
        ['customer_id' => $this->acme->id, 'priority' => 'high', 'title' => 'Late']);
    $soon = ticketWith(['status' => 'assigned', 'assignee_id' => $this->tech->id, 'resolve_due_at' => now()->addHours(2)],
        ['customer_id' => $this->acme->id, 'priority' => 'critical', 'title' => 'Soon']);
    ticketWith(['status' => 'new'], ['customer_id' => $this->beta->id, 'priority' => 'low', 'title' => 'New']);
    ticketWith(['status' => 'on_hold', 'resolve_due_at' => now()->subDay()], ['title' => 'Held']);
    ticketWith(['status' => 'closed', 'closed_at' => now()], ['customer_id' => $this->acme->id, 'title' => 'Done']);

    $this->actingAs($this->admin)->get('/dashboard')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('filters', ['scope' => 'all', 'customer_id' => null])
        ->has('customers', 2)
        ->where('tickets.open', 4)
        ->where('tickets.breached', 1)
        ->where('tickets.due_soon', 1)
        ->where('insights.status', ['pending_review' => 0, 'new' => 1, 'assigned' => 1, 'in_progress' => 1, 'on_hold' => 1])
        ->where('insights.priority', ['critical' => 1, 'high' => 1, 'medium' => 1, 'low' => 1])
        ->where('insights.customers.rows.0', ['name' => 'Acme', 'id' => $this->acme->id, 'total' => 2,
            'status' => ['pending_review' => 0, 'new' => 0, 'assigned' => 1, 'in_progress' => 1, 'on_hold' => 0]])
        ->has('insights.customers.rows', 3) // Acme, Beta and the ticket without a customer
        ->where('insights.customers.others', null)
        ->where('insights.workload', [['id' => $this->tech->id, 'name' => 'Somchai', 'total' => 2, 'breached' => 1]])
        // running clocks by resolve time (passed first), then the rest
        ->where('tickets.recent', fn ($recent) => collect($recent)->pluck('title')->all() === ['Late', 'Soon', 'Held', 'New'])
        ->where('tickets.recent.0.customer', 'Acme')
        ->where('tickets.recent.0.assignee', 'Somchai')
        ->where('tickets.recent.0.sla.resolve', 'breached'));

    expect($late->fresh()->status)->toBe('in_progress')->and($soon->fresh()->status)->toBe('assigned');
});

it('narrows the figures to one customer, or to the user\'s own work', function () {
    ticketWith(['status' => 'new'], ['customer_id' => $this->beta->id]);
    ticketWith(['status' => 'assigned', 'assignee_id' => $this->admin->id], ['customer_id' => $this->acme->id]);
    ticketWith(['status' => 'assigned', 'assignee_id' => $this->tech->id], ['customer_id' => $this->acme->id]);

    $this->actingAs($this->admin)->get("/dashboard?customer_id={$this->beta->id}")->assertInertia(fn (Assert $page) => $page
        ->where('filters.customer_id', $this->beta->id)
        ->where('tickets.open', 1)
        ->where('insights.status.new', 1)
        ->where('insights.customers', null));

    $this->actingAs($this->admin)->get('/dashboard?scope=mine')->assertInertia(fn (Assert $page) => $page
        ->where('filters.scope', 'mine')
        ->where('tickets.open', 1)
        ->where('tickets.unassigned', 1) // nobody's tickets are not narrowed to "mine"
        ->where('insights.status.assigned', 1)
        ->where('insights.workload', null));

    // a customer that is not in the list is ignored
    $this->actingAs($this->admin)->get('/dashboard?customer_id=999999')->assertInertia(fn (Assert $page) => $page
        ->where('filters.customer_id', null)->where('tickets.open', 3));

    // a customer account has no filters to pick and no comparisons across customers or people
    $client = userWithRole('customer_it', ['customer_id' => $this->acme->id]);
    $this->actingAs($client)->get("/dashboard?scope=mine&customer_id={$this->beta->id}")->assertInertia(fn (Assert $page) => $page
        ->where('filters', ['scope' => 'all', 'customer_id' => null])
        ->where('customers', null)
        ->where('can.scope', false)
        ->where('tickets.open', 2)
        ->where('insights.customers', null)
        ->where('insights.workload', null));
});

it('counts the tickets opened per day, and the SLA met this month and last month', function () {
    ticketWith(['status' => 'new', 'created_at' => '2026-10-14 09:00']);
    ticketWith(['status' => 'new', 'created_at' => '2026-10-14 15:00']);
    ticketWith(['status' => 'new']); // today
    ticketWith(['status' => 'new', 'created_at' => '2026-09-14 08:00']); // the first day shown
    ticketWith(['status' => 'new', 'created_at' => '2026-09-13 08:00']); // before it
    // this month: resolved in time, resolved late, responded in time
    ticketWith(['status' => 'resolved', 'created_at' => '2026-10-02 09:00', 'resolved_at' => '2026-10-05 09:00', 'resolve_due_at' => '2026-10-06 09:00',
        'responded_at' => '2026-10-02 10:00', 'response_due_at' => '2026-10-02 11:00']);
    ticketWith(['status' => 'closed', 'created_at' => '2026-10-03 09:00', 'resolved_at' => '2026-10-10 09:00', 'resolve_due_at' => '2026-10-09 09:00']);
    // last month: resolved in time
    ticketWith(['status' => 'closed', 'created_at' => '2026-09-20 09:00', 'resolved_at' => '2026-09-20 12:00', 'resolve_due_at' => '2026-09-21 09:00']);

    $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->where('insights.daily.from', '2026-09-14')
        ->has('insights.daily.counts', 32) // 14 Sep (a Monday) to 15 Oct
        ->where('insights.daily.counts.0', 1)
        ->where('insights.daily.counts.30', 2)
        ->where('insights.daily.counts.31', 1)
        ->where('insights.sla.this', ['response' => ['on_time' => 1, 'total' => 1], 'resolve' => ['on_time' => 1, 'total' => 2]])
        ->where('insights.sla.last', ['response' => ['on_time' => 0, 'total' => 0], 'resolve' => ['on_time' => 1, 'total' => 1]])
        ->where('insights.opened', ['this' => 5, 'last' => 3]));
});

it('counts only the tickets of the current company', function () {
    ticketWith(['status' => 'assigned', 'assignee_id' => $this->tech->id], ['customer_id' => $this->acme->id]);

    $other = createTenant('other');
    asTenant($other, function () use ($other) {
        $theirAdmin = userWithRole('admin_company', [], $other);
        $theirTech = userWithRole('technician', ['name' => 'Elsewhere'], $other);
        $customer = createCustomer(['name' => 'Their customer']);
        foreach (range(1, 3) as $i) {
            $ticket = openTicket($theirAdmin, ['customer_id' => $customer->id]);
            $ticket->forceFill(['status' => 'assigned', 'assignee_id' => $theirTech->id])->save();
        }
    });

    $this->actingAs($this->admin)->get('/dashboard')->assertInertia(fn (Assert $page) => $page
        ->where('tickets.open', 1)
        ->where('insights.status.assigned', 1)
        ->where('insights.opened.this', 1)
        ->where('insights.daily.counts.31', 1)
        ->where('insights.customers.rows', fn ($rows) => collect($rows)->pluck('name')->all() === ['Acme'])
        ->where('insights.workload', fn ($people) => collect($people)->pluck('name')->all() === ['Somchai'])
        ->where('customers', fn ($customers) => collect($customers)->pluck('name')->sort()->values()->all() === ['Acme', 'Beta']));
});
