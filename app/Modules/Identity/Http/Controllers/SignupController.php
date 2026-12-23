<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\AccountStanding;
use App\Modules\Identity\Actions\SendSignupCode;
use App\Modules\Identity\Actions\SubmitAccountRequest;
use App\Modules\Identity\Models\AccountRequest;
use App\Modules\Identity\Support\Signup;
use App\Modules\Identity\Support\SignupStartLink;
use App\Modules\Identity\Support\SignupVerification;
use App\Modules\Platform\Support\Turnstile;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\CompanyCodes;
use App\Modules\Tenancy\Support\PublicTenant;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Asking for an account of a company, without being signed in: /signup on the company's host, or
 * /t/{code}/signup on the shared one (/signup there asks for the company code). First the e-mail,
 * proven with a code sent to it; only then does the page say whether there is an account already
 * (AccountStanding), and shows the form only to somebody who has none here. An administrator
 * approves (AccountRequestController). A company that has not switched it on reads "not found".
 */
class SignupController extends Controller
{
    public function __construct(
        private PublicTenant $publicTenant,
        private TenantContext $context,
        private SignupVerification $verification,
        private AccountStanding $standing,
    ) {}

    public function show(Request $request): Response
    {
        $tenant = $this->company($request);
        $usable = Signup::enabled($tenant);
        $verified = $usable ? $this->verification->verifiedEmail($tenant) : null;
        $sentTo = $usable ? $this->verification->email($tenant) : null;

        return Inertia::render('Identity/Signup', [
            'company' => $usable ? $tenant->name : null,
            'step' => match (true) {
                $verified !== null => 'account',
                $sentTo !== null => 'code',
                $usable => 'email',
                $request->route('code') === null && ! $this->publicTenant->known() => 'company',
                default => 'not_found',
            },
            'email' => $sentTo,
            'account' => $verified !== null ? $this->context->run($tenant, fn () => $this->account($verified)) : null,
            'captcha' => $usable ? Turnstile::siteKey() : null,
        ]);
    }

    public function sendCode(Request $request, SendSignupCode $send): RedirectResponse
    {
        $tenant = $this->usableCompany($request);
        $data = $request->validate(['email' => ['required', 'string', 'email', 'max:255']]);

        if (! Turnstile::passes($request->string('cf-turnstile-response')->value(), $request->ip())) {
            throw ValidationException::withMessages(['captcha' => __('identity.signup.captcha_failed')]);
        }
        $send->handle($tenant, mb_strtolower(trim($data['email'])));

        return $this->toPage($request);
    }

    public function verify(Request $request): RedirectResponse
    {
        $tenant = $this->usableCompany($request);
        $data = $request->validate(['pin' => ['required', 'string', 'max:20']]);

        if (! $this->verification->verify($tenant, preg_replace('/\D/', '', $data['pin']))) {
            throw ValidationException::withMessages(['pin' => __('identity.signup.wrong_code')]);
        }

        return $this->toPage($request);
    }

    public function store(Request $request, SubmitAccountRequest $submit): RedirectResponse
    {
        $tenant = $this->usableCompany($request);
        $email = $this->verification->verifiedEmail($tenant);
        if ($email === null) {
            return $this->toPage($request); // took too long: from the e-mail again
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:50'],
            'position' => ['nullable', 'string', 'max:255'],
            'consent' => ['accepted'],
        ], attributes: __('identity.signup.fields'));
        unset($data['consent']);
        $submit->handle($tenant, $email, $data);

        return $this->toPage($request);
    }

    /** Another e-mail, or a new code. */
    public function restart(Request $request): RedirectResponse
    {
        $this->verification->forget();

        return $this->toPage($request);
    }

    /** The link in the approval e-mail: on to setting the first password. */
    public function start(Request $request): RedirectResponse
    {
        $tenant = $this->company($request);
        $user = $tenant === null || ! $request->hasValidRelativeSignature() ? null : $this->context->run($tenant,
            fn () => AccountRequest::where('ulid', $request->route('request'))->first()?->user);

        if ($user === null || ! $user->is_active || ! SignupStartLink::matches($user, $request->string('mark')->value())) {
            return redirect()->route('password.request')->with('status', __('identity.signup.start_expired'));
        }

        return redirect()->route('password.reset', ['token' => Password::broker()->createToken($user), 'email' => $user->email]);
    }

    /** @return array{state: string, login_email: string|null, name: string|null, requested_at: string|null} */
    private function account(string $email): array
    {
        ['state' => $state, 'main' => $main, 'request' => $pending] = $this->standing->handle($email);

        return [
            'state' => $state,
            'login_email' => $main?->email,
            'name' => $main?->name,
            'requested_at' => $pending?->created_at?->toIso8601String(),
        ];
    }

    private function company(Request $request): ?Tenant
    {
        $code = $request->route('code');

        return $code !== null ? CompanyCodes::tenant((string) $code) : $this->publicTenant->resolve();
    }

    private function usableCompany(Request $request): Tenant
    {
        $tenant = $this->company($request);
        abort_unless(Signup::enabled($tenant), 404);

        return $tenant;
    }

    private function toPage(Request $request): RedirectResponse
    {
        $code = $request->route('code');

        return $code !== null
            ? redirect()->route('identity.signup.path.show', ['code' => $code])
            : redirect()->route('identity.signup.show');
    }
}
