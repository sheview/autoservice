<?php

namespace App\Http\Middleware;

use App\Modules\Platform\CrossTenant\LinkedAccounts;
use App\Modules\Platform\Support\Impersonation;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Actions\MyOpenWorkCounts;
use App\Modules\Tenancy\Support\Subscription;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $impersonation = app(Impersonation::class);
        $tenant = app(TenantContext::class)->tenant();
        $user = $request->user();
        $permissions = fn () => match (true) {
            $user === null => [],
            $impersonation->active() => $impersonation->permissions(),
            default => $user->getAllPermissions()->pluck('name')->values()->all(),
        };

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            // Sent back with every Inertia request as X-CSRF-TOKEN (resources/js/lib/csrfHeader.ts), so a
            // stale XSRF-TOKEN cookie left in the browser cannot make forms fail as "page expired".
            'csrf_token' => fn () => $request->hasSession() ? $request->session()->token() : null,
            'auth' => [
                'user' => $user,
                // The UI uses these only to show or hide things; the server always checks again.
                'permissions' => $permissions,
            ],
            // Sidebar from config/modules.php, filtered by permission and the tenant's modules.
            'navigation' => fn () => $user ? app(Modules::class)->navigation($permissions(), $user->customer_id !== null, $user) : [],
            // Open work of their own after some sidebar items: href => count (MyOpenWorkCounts). Deferred: the
            // page shows first and the numbers follow in a request of their own, so no page waits on them.
            'navCounts' => Inertia::defer(fn () => $user ? collect(app(MyOpenWorkCounts::class)->handle($user))
                ->mapWithKeys(fn (int $count, string $route) => [route($route, absolute: false) => $count])
                ->all() : []),
            'tenant' => $tenant ? ['name' => $tenant->name, 'is_platform' => $tenant->is_platform, 'is_sample' => $tenant->is_sample] : null,
            'impersonation' => $impersonation->active() ? ['tenant' => ['name' => $impersonation->tenant()->name]] : null,
            // Companies this person also works in (one account each, LinkedAccounts); empty for most people.
            'companies' => fn () => $user && ! $impersonation->active() ? app(LinkedAccounts::class)->companiesOf($user) : [],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
                'warning' => fn () => $request->session()->get('warning'),
                // A customer's report from a QR code: made (its number), or a job already running.
                'reported' => fn () => $request->session()->get('reported'),
                'already' => fn () => $request->session()->get('already'),
                // A customer's PM report link just made: the only time it is shown (its token is stored hashed).
                'share_url' => fn () => $request->session()->get('share_url'),
                // A link for the customer to sign a PM work order on their phone, just made: {url, expires_at}.
                'sign_link' => fn () => $request->session()->get('sign_link'),
            ],
            // The company's subscription, for the warning popup and banner. Customer accounts are
            // not told about their MA company's contract with the platform.
            'subscription' => fn () => $tenant && ! $tenant->is_platform && $user && $user->customer_id === null
                ? Subscription::of($tenant)
                : null,
            'locale' => app()->getLocale(),
            'translations' => fn () => trans('ui'),
        ];
    }
}
