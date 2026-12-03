<?php

use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Service\Actions\AssignTicket;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->travelTo('2026-06-10 10:00');
    $this->helpdesk = userWithRole('helpdesk');
    $this->tech = userWithRole('technician', ['name' => 'Tech One']);
    // Deferred: not on the page itself, loaded right after it.
    $this->counts = function (User $user) {
        $counts = null;
        $this->actingAs($user)->get('/dashboard')->assertOk()->assertInertia(function (Assert $page) use (&$counts) {
            $page->missing('navCounts')->loadDeferredProps(function (Assert $reload) use (&$counts) {
                $counts = $reload->toArray()['props']['navCounts'];
            });
        });

        return $counts;
    };
});

it('numbers the open tickets, requests and my work of the user after the sidebar items', function () {
    expect(($this->counts)($this->tech))->toBe([]);

    foreach (['One', 'Two'] as $title) {
        app(AssignTicket::class)->handle(openTicket($this->helpdesk, ['title' => $title]), $this->tech->id, $this->helpdesk);
    }
    // Their own request: a draft, and one sent for approval; someone else's draft is not theirs.
    CheckoutRequest::create(['request_no' => 'RQ-1', 'status' => CheckoutRequest::STATUS_DRAFT, 'requester_id' => $this->tech->id, 'borrower_name' => 'Tech One']);
    CheckoutRequest::create(['request_no' => 'RQ-2', 'status' => CheckoutRequest::STATUS_PENDING, 'requester_id' => $this->helpdesk->id, 'borrower_user_id' => $this->tech->id, 'borrower_name' => 'Tech One', 'submitted_at' => now()]);
    CheckoutRequest::create(['request_no' => 'RQ-3', 'status' => CheckoutRequest::STATUS_DRAFT, 'requester_id' => $this->helpdesk->id, 'borrower_user_id' => $this->tech->id, 'borrower_name' => 'Tech One']);
    // Finished: not counted.
    CheckoutRequest::create(['request_no' => 'RQ-4', 'status' => CheckoutRequest::STATUS_CLOSED, 'requester_id' => $this->tech->id, 'borrower_name' => 'Tech One']);

    expect(($this->counts)($this->tech))->toBe(['/my-work' => 2, '/tickets' => 2, '/checkout-requests' => 2]);

    // The request waiting for approval is on a purchaser's list once, however it is reached.
    $buyer = userWithRole('purchasing');
    expect(($this->counts)($buyer)['/checkout-requests'] ?? 0)->toBe(1)
        ->and(($this->counts)($buyer)['/my-work'] ?? 0)->toBe(1);
});

it('never counts another company\'s work', function () {
    $buyer = userWithRole('purchasing');
    asTenant(createTenant('other'), function () {
        $tech = userWithRole('technician');
        CheckoutRequest::create(['request_no' => 'RQ-THEIRS', 'status' => CheckoutRequest::STATUS_PENDING, 'requester_id' => $tech->id, 'borrower_user_id' => $tech->id, 'borrower_name' => 'Them', 'submitted_at' => now()]);
    });

    expect(($this->counts)($buyer))->toBe([]);
});
