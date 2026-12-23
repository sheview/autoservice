<?php

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Models\AccountRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\PublicUrl;
use App\Modules\Tenancy\Models\Tenant;
use Illuminate\Support\Facades\URL;

/**
 * The link in the approval e-mail, to set the first password. Signed, and good for a week or until
 * the password is changed, whichever is first: it carries a mark of the password the account has now.
 */
class SignupStartLink
{
    public const DAYS = 7;

    public static function make(Tenant $tenant, AccountRequest $request, User $user): string
    {
        $path = '/signup/start/'.$request->ulid;
        $onHost = config('tenancy.public_links') === 'subdomain';
        $parameters = ['request' => $request->ulid, 'mark' => self::mark($user), ...($onHost ? [] : ['code' => $tenant->company_code])];
        // Signed without the host: a proxy in front may show the app another one.
        $signed = URL::temporarySignedRoute($onHost ? 'identity.signup.start' : 'identity.signup.path.start', now()->addDays(self::DAYS), $parameters, absolute: false);

        return PublicUrl::forTenant($tenant, $path).'?'.parse_url($signed, PHP_URL_QUERY);
    }

    public static function matches(User $user, string $mark): bool
    {
        return hash_equals(self::mark($user), $mark);
    }

    private static function mark(User $user): string
    {
        return substr(hash_hmac('sha256', $user->id.'|'.$user->password, (string) config('app.key')), 0, 32);
    }
}
