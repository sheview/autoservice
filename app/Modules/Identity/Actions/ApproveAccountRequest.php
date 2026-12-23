<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Jobs\SendAccountRequestMail;
use App\Modules\Identity\Models\AccountRequest;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Makes the account somebody asked for, with the role and branch the administrator chose, and tells
 * them. A person with an account in another company gets a row here linked to it (LinkedAccounts) and
 * keeps signing in with that one; anybody else gets a link to set their password. Whether there is
 * an account is looked up again now: one may have been made while the request waited.
 */
class ApproveAccountRequest
{
    public function __construct(private AccountStanding $standing, private SaveUser $saveUser) {}

    /** @param  array{role: string, branch_id?: int|null, company_email?: string|null}  $data */
    public function handle(AccountRequest $request, array $data, User $by): User
    {
        $user = DB::transaction(function () use ($request, $data, $by) {
            $locked = AccountRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== AccountRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['request' => __('identity.account_requests.answered')]);
            }

            ['state' => $state, 'main' => $main] = $this->standing->ofAccount($locked->email);
            if (! in_array($state, [AccountStanding::NONE, AccountStanding::OTHER_COMPANY], true)) {
                throw ValidationException::withMessages(['request' => __('identity.account_requests.has_account')]);
            }
            $linked = $state === AccountStanding::OTHER_COMPANY;
            if ($linked && blank($data['company_email'] ?? null)) {
                throw ValidationException::withMessages(['company_email' => __('identity.account_requests.company_email_required')]);
            }

            $user = $this->saveUser->handle(null, [
                'name' => $locked->name,
                // One e-mail is one account: the row here needs one of its own (mail still goes to the main account's).
                'email' => $linked ? $data['company_email'] : $locked->email,
                'phone' => $locked->phone,
                'position' => $locked->position,
                'branch_id' => $data['branch_id'] ?? null,
                'role' => $data['role'],
                'login_user_id' => $linked ? $main->id : null,
            ]);
            if (! $linked) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            $locked->update([
                'status' => AccountRequest::STATUS_APPROVED,
                'reviewed_at' => now(),
                'reviewed_by_name' => $by->name,
                'user_id' => $user->id,
            ]);

            return $user;
        });

        SendAccountRequestMail::dispatch($request->id, SendAccountRequestMail::APPROVED);

        return $user;
    }
}
