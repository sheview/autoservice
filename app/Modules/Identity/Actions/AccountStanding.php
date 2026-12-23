<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\AccountRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\CrossTenant\LinkedAccounts;
use App\Modules\Tenancy\Support\TenantContext;

/**
 * How an e-mail stands with the current company, for somebody asking for an account:
 *
 *   active         they have an account here: sign in with it ("main" = the account they sign in with)
 *   blocked        there is an account, but it cannot be used here and only an administrator can help
 *                  (switched off, deleted, or of the platform)
 *   pending        they asked already and wait for an answer ("request")
 *   other_company  they have an account in another company, which can be let into this one ("main")
 *   none           no account: they may ask for one
 *
 * Tell it only to somebody who proved the e-mail is theirs, or who manages the users here.
 */
class AccountStanding
{
    public const ACTIVE = 'active';

    public const BLOCKED = 'blocked';

    public const PENDING = 'pending';

    public const OTHER_COMPANY = 'other_company';

    public const NONE = 'none';

    public function __construct(private LinkedAccounts $accounts, private TenantContext $context) {}

    /** @return array{state: string, main: User|null, request: AccountRequest|null} */
    public function handle(string $email): array
    {
        $standing = $this->ofAccount($email);

        if (in_array($standing['state'], [self::NONE, self::OTHER_COMPANY], true)) {
            $request = AccountRequest::where('email', $email)->where('status', AccountRequest::STATUS_PENDING)->first();
            if ($request !== null) {
                return ['state' => self::PENDING, 'main' => null, 'request' => $request];
            }
        }

        return $standing;
    }

    /**
     * The same, without looking at requests.
     *
     * @return array{state: string, main: User|null, request: null}
     */
    public function ofAccount(string $email): array
    {
        $answer = fn (string $state, ?User $main = null) => ['state' => $state, 'main' => $main, 'request' => null];

        $user = $this->accounts->findByEmail($email);
        if ($user === null) {
            return $answer(self::NONE);
        }
        if ($user->trashed()) {
            return $answer(self::BLOCKED);
        }

        $tenantId = (int) $this->context->id();
        $main = $this->accounts->mainOf($user);
        $here = $this->accounts->accountsOf($user)->first(fn (User $account) => $account->tenant_id === $tenantId);

        return match (true) {
            ! $main->is_active => $answer(self::BLOCKED),
            $here !== null => $here->is_active ? $answer(self::ACTIVE, $main) : $answer(self::BLOCKED),
            $this->accounts->linkableMain($main->email, $tenantId) !== null => $answer(self::OTHER_COMPANY, $main),
            default => $answer(self::BLOCKED),
        };
    }
}
