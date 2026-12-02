<?php

use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Changing the password from the sign-in page, not signed in: the email and the password in use
 * prove who it is (as signing in does, as often), the new one follows the company rule and a
 * digit, then back to sign-in. "Forgot password" moved onto this page.
 */

beforeEach(function () {
    auth()->logout();
    $this->user = userWithRole('technician', ['email' => 'somchai@example.com', 'password' => Hash::make('Old-pass1')]);
    $this->change = fn (array $data = []) => $this->post('/change-password', $data + [
        'email' => 'somchai@example.com', 'current_password' => 'Old-pass1', 'password' => 'New-pass2!', 'password_confirmation' => 'New-pass2!',
    ]);
});

it('links to the change page from sign-in, with forgot password on it', function () {
    $this->get('/login')->assertOk();
    $this->get('/change-password')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/ChangePassword')->where('canResetPassword', true));
});

it('changes the password with the one in use, then the new one signs in', function () {
    ($this->change)()->assertSessionHasNoErrors()->assertRedirect(route('login'))->assertSessionHas('status', __('auth.password_changed'));

    $this->assertGuest();
    expect(Hash::check('New-pass2!', $this->user->fresh()->password))->toBeTrue();
    $this->post('/login', ['email' => 'somchai@example.com', 'password' => 'New-pass2!']);
    $this->assertAuthenticated();
});

it('refuses a wrong password in use as sign-in does, and weak, unmatched or unchanged new ones', function () {
    ($this->change)(['current_password' => 'wrong'])->assertSessionHasErrors(['email' => __('auth.failed')]);
    ($this->change)(['email' => 'nobody@example.com'])->assertSessionHasErrors(['email' => __('auth.failed')]);
    ($this->change)(['password' => 'newpass2!', 'password_confirmation' => 'newpass2!'])->assertSessionHasErrors('password');
    ($this->change)(['password' => 'New-pass!!', 'password_confirmation' => 'New-pass!!'])->assertSessionHasErrors('password');
    ($this->change)(['password_confirmation' => 'Other-pass2!'])->assertSessionHasErrors('password');
    ($this->change)(['password' => 'Old-pass1!x', 'password_confirmation' => 'Old-pass1!x', 'current_password' => 'Old-pass1'])->assertSessionHasNoErrors();
    ($this->change)(['current_password' => 'Old-pass1!x', 'password' => 'Old-pass1!x', 'password_confirmation' => 'Old-pass1!x'])
        ->assertSessionHasErrors(['password' => __('auth.same_password')]);

    expect(Hash::check('Old-pass1!x', $this->user->fresh()->password))->toBeTrue();
});

it('stops after five wrong tries, and never for an account that may not sign in with a password', function () {
    foreach (range(1, 5) as $_) {
        ($this->change)(['current_password' => 'wrong']);
    }
    ($this->change)()->assertSessionHasErrors('email');
    expect(Hash::check('Old-pass1', $this->user->fresh()->password))->toBeTrue();

    $this->user->update(['is_active' => false]);
    $other = userWithRole('technician', ['email' => 'sso@example.com', 'password' => Hash::make('Old-pass1')]);
    $this->tenant->update(['auth_mode' => Tenant::AUTH_SSO_ONLY]);
    ($this->change)(['email' => 'sso@example.com'])->assertSessionHasErrors(['email' => __('auth.failed')]);
    expect(Hash::check('Old-pass1', $other->fresh()->password))->toBeTrue();
});
