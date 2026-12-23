<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Jobs\SendAccountRequestMail;
use App\Modules\Identity\Models\AccountRequest;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Turns a request for an account down and tells the person why. They may ask again.
 */
class RejectAccountRequest
{
    public function handle(AccountRequest $request, string $reason, User $by): void
    {
        DB::transaction(function () use ($request, $reason, $by) {
            $locked = AccountRequest::whereKey($request->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== AccountRequest::STATUS_PENDING) {
                throw ValidationException::withMessages(['request' => __('identity.account_requests.answered')]);
            }
            $locked->update([
                'status' => AccountRequest::STATUS_REJECTED,
                'reject_reason' => $reason,
                'reviewed_at' => now(),
                'reviewed_by_name' => $by->name,
            ]);
        });

        SendAccountRequestMail::dispatch($request->id, SendAccountRequestMail::REJECTED);
    }
}
