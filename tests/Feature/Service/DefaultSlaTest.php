<?php

use App\Modules\Contract\Actions\SaveContract;
use App\Modules\Service\Models\Ticket;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo('2026-06-10 09:00'); // a Wednesday
    $this->helpdesk = userWithRole('helpdesk');
    $this->customer = createCustomer(['name' => 'Acme']);
    // Only "critical" entered on the contract.
    $this->contract = createContract($this->customer, [
        'service_window' => '24x7',
        'slas' => ['critical' => ['response_minutes' => 15, 'resolve_minutes' => 120]],
    ]);
});

it('gives the default SLA to a priority the contract has none for, and to a job out of contract', function () {
    $onContract = openTicket($this->helpdesk, ['customer_id' => $this->customer->id, 'contract_id' => $this->contract->id, 'priority' => 'high']);
    $outside = openTicket($this->helpdesk, ['customer_id' => createCustomer()->id, 'priority' => 'medium']);
    $critical = openTicket($this->helpdesk, ['customer_id' => $this->customer->id, 'contract_id' => $this->contract->id, 'priority' => 'critical']);

    expect($onContract->only(['service_window', 'response_minutes', 'resolve_minutes']))
        ->toBe(['service_window' => '24x7', 'response_minutes' => 60, 'resolve_minutes' => 480])
        ->and($onContract->resolve_due_at->toDateTimeString())->toBe('2026-06-10 17:00:00')
        // no contract: business hours (8x5)
        ->and($outside->only(['contract_id', 'service_window', 'response_minutes', 'resolve_minutes']))
        ->toBe(['contract_id' => null, 'service_window' => '8x5', 'response_minutes' => 240, 'resolve_minutes' => 1440])
        ->and($outside->response_due_at)->not->toBeNull()
        // what the contract has is kept
        ->and($critical->only(['response_minutes', 'resolve_minutes']))->toBe(['response_minutes' => 15, 'resolve_minutes' => 120]);
});

it('shows the default SLA in the empty boxes of the contract form', function () {
    $this->actingAs(userWithRole('admin_company'))->get("/contracts/{$this->contract->id}/edit")
        ->assertInertia(fn (Assert $page) => $page
            ->where('defaultSlas.critical', ['response_hours' => 0.5, 'resolve_hours' => 4])
            ->where('defaultSlas.low', ['response_hours' => 8, 'resolve_hours' => 72]));
});

it('moves the SLA of the contract\'s open tickets when the contract\'s SLA changes, not of closed ones', function () {
    $open = openTicket($this->helpdesk, ['customer_id' => $this->customer->id, 'contract_id' => $this->contract->id, 'priority' => 'high']);
    $closed = openTicket($this->helpdesk, ['customer_id' => $this->customer->id, 'contract_id' => $this->contract->id, 'priority' => 'high']);
    $closed->forceFill(['status' => Ticket::STATUS_CLOSED])->save();

    app(SaveContract::class)->handle($this->contract->fresh(), ['slas' => [
        'critical' => ['response_minutes' => 15, 'resolve_minutes' => 120],
        'high' => ['response_minutes' => 30, 'resolve_minutes' => 180],
    ]]);

    expect($open->fresh()->only(['response_minutes', 'resolve_minutes']))->toBe(['response_minutes' => 30, 'resolve_minutes' => 180])
        ->and($open->fresh()->resolve_due_at->toDateTimeString())->toBe('2026-06-10 12:00:00')
        ->and($closed->fresh()->only(['response_minutes', 'resolve_minutes']))->toBe(['response_minutes' => 60, 'resolve_minutes' => 480]);
});

it('gives open tickets without SLA one, without e-mailing breaches already passed (data migration)', function () {
    $old = openTicket($this->helpdesk, ['customer_id' => $this->customer->id, 'contract_id' => $this->contract->id, 'priority' => 'high']);
    $old->forceFill(['service_window' => null, 'response_minutes' => null, 'resolve_minutes' => null, 'response_due_at' => null, 'resolve_due_at' => null])->save();
    $closed = openTicket($this->helpdesk, ['customer_id' => $this->customer->id, 'priority' => 'low']);
    $closed->forceFill(['status' => Ticket::STATUS_CLOSED, 'response_minutes' => null, 'resolve_minutes' => null, 'resolve_due_at' => null])->save();

    $this->travelTo('2026-06-12 09:00'); // two days on: the 8 hours have passed
    (require base_path('app/Modules/Service/database/migrations/2026_12_11_100001_give_open_tickets_their_sla.php'))->up();

    $old = $old->fresh();
    expect($old->only(['service_window', 'response_minutes', 'resolve_minutes']))->toBe(['service_window' => '24x7', 'response_minutes' => 60, 'resolve_minutes' => 480])
        // counted from when it was opened
        ->and($old->resolve_due_at->toDateTimeString())->toBe('2026-06-10 17:00:00')
        ->and($old->resolve_breach_notified_at)->not->toBeNull()
        ->and($closed->fresh()->resolve_minutes)->toBeNull();
});
