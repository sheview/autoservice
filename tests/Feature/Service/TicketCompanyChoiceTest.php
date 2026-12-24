<?php

use App\Modules\Service\Models\Ticket;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->other = createTenant('other');
    allowAllBranches('helpdesk');
    $this->main = userWithRole('helpdesk', ['email' => 'main@example.com']);
    $this->linked = userWithRole('helpdesk', ['email' => 'linked@example.com', 'login_user_id' => $this->main->id], $this->other);
    $this->tech = userWithRole('technician');
    $this->customer = createCustomer();
    $this->here = $this->main->tenant;
    $this->group = fn (array $tenants) => config(['tenancy.checkout_group' => array_map(fn ($t) => $t->fresh()->company_code, $tenants)]);
    ($this->group)([$this->here, $this->other]);
});

/** A job outside any contract, for a device not in the system. */
function companyTicketPayload(array $overrides = []): array
{
    return $overrides + [
        'customer_id' => test()->customer->id, 'outside_contract' => 'other', 'contract_ref' => 'PO-1',
        'title' => 'เครื่องเปิดไม่ติด', 'description' => 'เปิดไม่ติด', 'source' => 'phone',
        'contact_name' => 'คุณสมศรี', 'contact_phone' => '0812345678', 'assignee_id' => test()->tech->id,
        'device_name' => 'PC', 'device_brand' => 'Dell', 'device_model' => 'X', 'device_serial_unknown' => true,
    ];
}

it('asks people of several companies which one the ticket is for, every time', function () {
    foreach ([1, 2] as $visit) {
        $this->actingAs($this->main)->get('/tickets/create')->assertInertia(fn (Assert $page) => $page
            ->where('chosenCompany', null)
            ->has('ticketCompanies', 2)
            ->where('ticketCompanies', fn ($companies) => collect($companies)->firstWhere('current', true)['ulid'] === $this->here->ulid
                && collect($companies)->every('can_open', true)));
    }
});

it('opens a ticket only for the company chosen and open now', function () {
    $this->actingAs($this->main)->post('/tickets', companyTicketPayload())
        ->assertSessionHasErrors(['company' => __('ui.tickets.company_required')]);
    // The form was opened in the other company, then the company was changed in another tab.
    $this->actingAs($this->main)->post('/tickets', companyTicketPayload(['company' => $this->other->ulid]))
        ->assertSessionHasErrors(['company' => __('ui.tickets.company_changed', ['company' => $this->here->name])]);
    expect(Ticket::count())->toBe(0);

    $this->actingAs($this->main)->post('/tickets', companyTicketPayload(['company' => $this->here->ulid]))->assertSessionHasNoErrors();
    expect(Ticket::sole()->tenant_id)->toBe($this->here->id)
        ->and(asTenant($this->other, fn () => Ticket::count()))->toBe(0);
});

it('moves to the company chosen and on to its ticket form, which does not ask again', function () {
    $this->actingAs($this->main)->post("/switch-company/{$this->other->ulid}", ['then' => 'ticket'])
        ->assertRedirect(route('service.tickets.create'));
    $this->assertAuthenticatedAs($this->linked);

    $this->get('/tickets/create')->assertInertia(fn (Assert $page) => $page
        ->where('tenant.name', $this->other->name)
        ->where('chosenCompany', $this->other->ulid));
    $this->get('/tickets/create')->assertInertia(fn (Assert $page) => $page->where('chosenCompany', null));
});

it('does not lead to the form of a company where the person may not open tickets', function () {
    asTenant($this->other, fn () => $this->linked->syncRoles(['purchasing']));
    expect(asTenant($this->other, fn () => $this->linked->fresh()->can('tickets.create')))->toBeFalse();

    $this->actingAs($this->main)->get('/tickets/create')->assertInertia(fn (Assert $page) => $page
        ->where('ticketCompanies', fn ($companies) => collect($companies)->firstWhere('ulid', $this->other->ulid)['can_open'] === false));
    $this->actingAs($this->main)->post("/switch-company/{$this->other->ulid}", ['then' => 'ticket'])->assertRedirect(route('dashboard'));
});

it('does not ask people with one company', function () {
    $alone = userWithRole('helpdesk');

    $this->actingAs($alone)->get('/tickets/create')->assertInertia(fn (Assert $page) => $page->where('ticketCompanies', []));
    $this->actingAs($alone)->post('/tickets', companyTicketPayload())->assertSessionHasNoErrors();
    expect(Ticket::count())->toBe(1);
});

it('asks only between the companies of the group', function () {
    $outside = createTenant('outside');
    $there = userWithRole('helpdesk', ['email' => 'outside@example.com', 'login_user_id' => $this->main->id], $outside);

    $this->actingAs($this->main)->get('/tickets/create')->assertInertia(fn (Assert $page) => $page
        ->where('ticketCompanies', fn ($companies) => collect($companies)->pluck('ulid')->sort()->values()->all()
            === collect([$this->here->ulid, $this->other->ulid])->sort()->values()->all()));

    // Working in a company outside the group: not asked.
    $this->actingAs($this->main)->post("/switch-company/{$outside->ulid}");
    $this->assertAuthenticatedAs($there);
    $this->get('/tickets/create')->assertInertia(fn (Assert $page) => $page->where('ticketCompanies', []));

    // Only one company of the group: not asked.
    ($this->group)([$this->here, createTenant('third')]);
    $this->actingAs($this->main)->get('/tickets/create')->assertInertia(fn (Assert $page) => $page->where('ticketCompanies', []));
});

it('asks a superadmin viewing as a company of the group too, and moves them', function () {
    $superadmin = createSuperadmin();
    $outside = createTenant('outside');

    $this->actingAs($superadmin)->post("/platform/impersonation/{$this->here->ulid}")->assertRedirect(route('dashboard'));
    $this->get('/tickets/create')->assertInertia(fn (Assert $page) => $page
        ->where('chosenCompany', null)
        ->has('ticketCompanies', 2)
        ->where('ticketCompanies', fn ($companies) => collect($companies)->every('can_open', true)
            && collect($companies)->firstWhere('current', true)['ulid'] === $this->here->ulid));
    $this->post('/tickets', companyTicketPayload())->assertSessionHasErrors('company');

    $this->post("/platform/impersonation/{$this->other->ulid}", ['then' => 'ticket'])->assertRedirect(route('service.tickets.create'));
    $this->get('/tickets/create')->assertInertia(fn (Assert $page) => $page
        ->where('tenant.name', $this->other->name)
        ->where('chosenCompany', $this->other->ulid));

    $this->post("/platform/impersonation/{$outside->ulid}");
    $this->get('/tickets/create')->assertInertia(fn (Assert $page) => $page->where('ticketCompanies', []));
});
