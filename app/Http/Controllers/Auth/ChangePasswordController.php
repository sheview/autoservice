<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\ChangePasswordWithCurrent;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Change the password from the sign-in page (not signed in): the email, the password in use and
 * the new one. Back to sign-in with the new one; "forgot password" is on this page for those who
 * no longer know the one in use.
 */
class ChangePasswordController extends Controller
{
    public function create(): Response
    {
        return Inertia::render('auth/ChangePassword', [
            'canResetPassword' => Route::has('password.request'),
        ]);
    }

    public function store(Request $request, ChangePasswordWithCurrent $change, TenantContext $context): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email'],
            'current_password' => ['required', 'string'],
            // The company rule (Password::defaults: 8+, upper and lower case, a symbol) and a digit, as the page lists.
            'password' => ['required', 'confirmed', Password::defaults(), Password::min(8)->numbers()],
        ], [], ['email' => __('ui.auth.username'), 'current_password' => __('ui.auth.current_password'), 'password' => __('ui.auth.new_password')]);

        $change->handle($data['email'], $data['current_password'], $data['password'], $context->id(), (string) $request->ip());

        return redirect()->route('login')->with('status', __('auth.password_changed'));
    }
}
