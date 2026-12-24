<?php

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Hash;

/*
 * users.manage alone is no way to more rights, and a changed password ends the account's other sessions.
 */

$form = fn (User $user, array $data = []) => [
    'name' => $user->name, 'email' => $user->email, 'role' => $user->getRoleNames()->first(), 'is_active' => true, ...$data,
];
$newPassword = ['password' => 'Another#12345', 'password_confirmation' => 'Another#12345'];

it('does not let users.manage alone give or take over the accounts that run the company', function () use ($form, $newPassword) {
    grantTo('helpdesk', ['users.manage', 'users.view']);
    $desk = userWithRole('helpdesk');
    $boss = userWithRole('admin_company');
    $tech = userWithRole('technician');

    $this->actingAs($desk)->put("/users/{$desk->id}", $form($desk, ['role' => 'admin_company']))->assertSessionHasErrors('role');
    $this->actingAs($desk)->put("/users/{$desk->id}", $form($desk, ['role' => 'technician']))->assertSessionHasErrors('role');
    $this->actingAs($desk)->put("/users/{$tech->id}", $form($tech, ['role' => 'admin_company']))->assertSessionHasErrors('role');
    $this->actingAs($desk)->put("/users/{$boss->id}", $form($boss, $newPassword))->assertForbidden();
    $this->actingAs($desk)->post('/users', ['name' => 'X', 'email' => 'x@example.com', 'role' => 'admin_company', ...$newPassword])->assertSessionHasErrors('role');

    expect($desk->fresh()->getRoleNames()->all())->toBe(['helpdesk'])
        ->and($tech->fresh()->getRoleNames()->all())->toBe(['technician'])
        ->and(Hash::check('Another#12345', $boss->fresh()->password))->toBeFalse();

    // What it is for still works: staff of the ordinary roles, and one's own details.
    $this->actingAs($desk)->put("/users/{$tech->id}", $form($tech, ['name' => 'Renamed']))->assertSessionHasNoErrors();
    $this->actingAs($desk)->put("/users/{$desk->id}", $form($desk, ['phone' => '02-1']))->assertSessionHasNoErrors();
    expect($tech->fresh()->name)->toBe('Renamed')->and($desk->fresh()->phone)->toBe('02-1');
    $roles = collect($this->actingAs($desk)->get('/users/create')->viewData('page')['props']['roles'])->pluck('name');
    expect($roles)->toContain('technician', 'helpdesk')->not->toContain('admin_company');
});

it('lets an administrator give every role', function () use ($form) {
    $tech = userWithRole('technician');
    $this->actingAs(userWithRole('admin_company'))->put("/users/{$tech->id}", $form($tech, ['role' => 'admin_company']))->assertSessionHasNoErrors();
    expect($tech->fresh()->getRoleNames()->all())->toBe(['admin_company']);
});

it('signs out the other sessions of an account when its password changes', function () {
    $user = userWithRole('technician');
    $this->actingAs($user)->get('/my-work')->assertOk();
    // Changed elsewhere.
    User::whereKey($user->id)->update(['password' => Hash::make('Another#12345')]);
    $this->app['auth']->guard('web')->setUser($user->fresh());

    $this->get('/my-work')->assertRedirect('/login')->assertSessionHas('status', __('auth.password_changed_elsewhere'));
    $this->assertGuest();
});

it('keeps the session that changed the password', function () use ($newPassword) {
    $user = userWithRole('technician', ['password' => Hash::make('Password#1'), 'remember_token' => 'old']);
    $this->actingAs($user)->put('/settings/password', ['current_password' => 'Password#1', ...$newPassword])->assertSessionHasNoErrors();
    expect(Hash::check('Another#12345', $user->fresh()->password))->toBeTrue()->and($user->fresh()->remember_token)->not->toBe('old');

    $this->app['auth']->guard('web')->setUser($user->fresh());
    $this->get('/my-work')->assertOk();
});

it('limits how many password resets one address asks for', function () {
    foreach (range(1, 10) as $i) {
        $this->post('/forgot-password', ['email' => "nobody{$i}@example.com"])->assertRedirect();
    }
    $this->post('/forgot-password', ['email' => 'nobody11@example.com'])->assertTooManyRequests();
});
