<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Models\User;
use App\Modules\Platform\CrossTenant\LinkedAccounts;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * A changed password signs out every other session of the account: each session keeps a mark of the
 * password it was used with. The session that changed it goes on. Kept in the session itself, so it
 * works with any session driver.
 */
class EndSessionsOfOldPassword
{
    private const KEY = 'password_mark';

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Auth::guard('web');
        /** @var User|null $user */
        $user = $guard->user();
        if ($user === null) {
            $request->session()->forget(self::KEY);

            return $next($request);
        }

        // One password for all the companies of a person: that of their main account.
        $main = app(LinkedAccounts::class)->mainOf($user);
        $known = $request->session()->get(self::KEY);
        if (is_array($known) && $known['id'] === $main->id && ! hash_equals($known['mark'], self::mark($main))) {
            $guard->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
            Inertia::clearHistory();
            $request->session()->flash('status', __('auth.password_changed_elsewhere'));

            return redirect()->route('login');
        }
        self::keep($request, $main);

        return $next($request);
    }

    /** The session that changed the password of $main itself goes on. */
    public static function keep(Request $request, User $main): void
    {
        $request->session()->put(self::KEY, ['id' => $main->id, 'mark' => self::mark($main)]);
    }

    private static function mark(User $user): string
    {
        return hash_hmac('sha256', $user->id.'|'.$user->getAuthPassword(), (string) config('app.key'));
    }
}
