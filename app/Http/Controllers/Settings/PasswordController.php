<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Http\Middleware\EndSessionsOfOldPassword;
use App\Modules\Platform\CrossTenant\IdentityLookup;
use App\Modules\Platform\CrossTenant\LinkedAccounts;
use Closure;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;

class PasswordController extends Controller
{
    /**
     * Show the user's password settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Password', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * Update the user's password.
     */
    public function update(Request $request): RedirectResponse
    {
        // A person working in several companies has one password: that of their main account.
        $account = app(LinkedAccounts::class)->mainOf($request->user());

        $validated = $request->validate([
            'current_password' => ['required', 'string', function (string $attribute, mixed $value, Closure $fail) use ($account) {
                if (! Hash::check((string) $value, $account->password)) {
                    $fail('validation.current_password')->translate();
                }
            }],
            'password' => ['required', Password::defaults(), 'confirmed'],
        ]);

        IdentityLookup::run(fn () => $account->forceFill([
            'password' => Hash::make($validated['password']),
            'remember_token' => Str::random(60),
        ])->save());
        // The other sessions of the account end (EndSessionsOfOldPassword); this one goes on.
        EndSessionsOfOldPassword::keep($request, $account);

        return back();
    }
}
