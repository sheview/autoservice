<?php

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Activity;
use App\Modules\Platform\Support\Impersonation;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->superadmin = createSuperadmin(['name' => 'Real Superadmin', 'email' => 'root@platform.test']);
    $this->customer = createTenant('customer');
});

function customerActivities($test)
{
    return asTenant($test->customer, fn () => Activity::orderBy('id')->get());
}

it('logs every action of an impersonating superadmin with their real name', function () {
    $this->actingAs($this->superadmin)
        ->post("/platform/impersonation/{$this->customer->ulid}")
        ->assertRedirect(route('dashboard'));

    $this->actingAs($this->superadmin)->get('/users')->assertOk();
    $this->actingAs($this->superadmin)->post('/users', [
        'name' => 'Made By Superadmin', 'email' => 'made@customer.test',
        'password' => 'Password-123', 'password_confirmation' => 'Password-123', 'role' => 'user',
    ])->assertSessionHasNoErrors();

    // the user was created inside the customer tenant
    $created = asTenant($this->customer, fn () => User::where('email', 'made@customer.test')->first());
    expect($created)->not->toBeNull()->and($created->tenant_id)->toBe($this->customer->id);

    $logs = customerActivities($this);
    expect($logs->pluck('description')->all())->toContain('เริ่มเข้าดูในนามบริษัท', 'GET /users', 'POST /users', 'created');

    // every entry names the real person and is marked as impersonation
    foreach ($logs as $log) {
        expect($log->properties['actor']['name'])->toBe('Real Superadmin')
            ->and($log->properties['actor']['email'])->toBe('root@platform.test')
            ->and($log->causer_id)->toBe($this->superadmin->id);
    }
    expect($logs->where('description', '!=', 'เริ่มเข้าดูในนามบริษัท')->every(fn ($log) => $log->properties['impersonating'] === true))->toBeTrue();
});

it('shows the impersonation banner data on every page', function () {
    $this->actingAs($this->superadmin)->post("/platform/impersonation/{$this->customer->ulid}");

    $this->actingAs($this->superadmin)->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page
            ->where('impersonation.tenant.name', 'Customer')
            ->where('tenant.name', 'Customer'));
});

it('ends impersonation and logs it', function () {
    $this->actingAs($this->superadmin)->post("/platform/impersonation/{$this->customer->ulid}");

    $this->actingAs($this->superadmin)->delete('/platform/impersonation')
        ->assertRedirect(route('platform.impersonation.index'));

    $this->actingAs($this->superadmin)->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page->where('impersonation', null)->where('tenant.name', 'Platform'));

    expect(customerActivities($this)->pluck('event')->all())->toContain('started', 'stopped');
});

it('does not let a customer admin impersonate', function () {
    $admin = userWithRole('admin_company');

    $this->actingAs($admin)->post("/platform/impersonation/{$this->customer->ulid}")->assertForbidden();
    $this->actingAs($admin)->get('/platform/impersonation')->assertForbidden();
});

it('stops impersonating when the superadmin loses the permission', function () {
    $this->actingAs($this->superadmin)->post("/platform/impersonation/{$this->customer->ulid}");

    $platform = $this->superadmin->tenant;
    asTenant($platform, fn () => Role::findByName('superadmin')->revokePermissionTo(Impersonation::PERMISSION));

    $this->actingAs($this->superadmin)->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page->where('impersonation', null)->where('tenant.name', 'Platform'));
});

it('lists customer tenants for the superadmin', function () {
    $this->actingAs($this->superadmin)->get('/platform/impersonation')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Platform/Impersonation/Index')
            ->where('tenants.data', fn ($tenants) => collect($tenants)->pluck('name')->sort()->values()->all() === ['Customer', 'Default']));
});

it('lists the companies in use in the user menu of a platform user, also while viewing as one', function () {
    createTenant('ended')->update(['subscription_ends_on' => today()->subYear()]);
    $companies = fn ($list) => collect($list)->pluck('current', 'name')->all();

    $this->actingAs($this->superadmin)->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page->where('companies', fn ($list) => $companies($list) === ['Customer' => false, 'Default' => false]));

    $this->post("/platform/impersonation/{$this->customer->ulid}");
    $this->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page->where('companies', fn ($list) => $companies($list) === ['Customer' => true, 'Default' => false]));

    // staff of a company never see the other companies
    $this->actingAs(userWithRole('admin_company'))->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page->where('companies', []));
});

it('does not list companies to a platform user who may not view as a company', function () {
    asTenant($this->superadmin->tenant, fn () => Role::findByName('superadmin')->revokePermissionTo(Impersonation::PERMISSION));

    $this->actingAs($this->superadmin)->get('/dashboard')
        ->assertInertia(fn (Assert $page) => $page->where('companies', []));
});

it('moves straight from one company to another, logged in both', function () {
    $other = createTenant('other');
    $this->actingAs($this->superadmin)->post("/platform/impersonation/{$this->customer->ulid}");

    $this->post("/platform/impersonation/{$other->ulid}")->assertRedirect(route('dashboard'));
    $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('tenant.name', 'Other'));

    expect(customerActivities($this)->pluck('event')->all())->toContain('started', 'stopped')
        ->and(asTenant($other, fn () => Activity::pluck('event')->all()))->toContain('started');
});

it('lets central staff leave a read-only company for another one', function () {
    $other = createTenant('other');
    // central staff: may view as a company, without full access
    asTenant($this->superadmin->tenant, fn () => Role::findByName('superadmin')->revokePermissionTo(Impersonation::FULL_ACCESS));
    $this->customer->update(['subscription_starts_on' => today()->addMonth()]);
    $this->actingAs($this->superadmin)->post("/platform/impersonation/{$this->customer->ulid}");

    $this->post("/platform/impersonation/{$other->ulid}")->assertRedirect(route('dashboard'));
    $this->get('/dashboard')->assertInertia(fn (Assert $page) => $page->where('tenant.name', 'Other'));
});
