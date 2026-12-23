<?php

namespace App\Modules\Identity\Jobs;

use App\Modules\Identity\Actions\UsersWithPermission;
use App\Modules\Identity\Models\AccountRequest;
use App\Modules\Identity\Notifications\AccountRequestMail;
use App\Modules\Identity\Support\SignupStartLink;
use App\Modules\Platform\Support\PublicUrl;
use App\Modules\Tenancy\Concerns\InteractsWithTenant;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Notification;

/**
 * E-mails about a request for an account, in the tenant the job was dispatched in: "submitted" to
 * those who manage the users, "approved" and "rejected" to the person who asked.
 */
class SendAccountRequestMail implements ShouldQueue
{
    use Dispatchable, InteractsWithTenant, Queueable;

    public const SUBMITTED = 'submitted';

    public const APPROVED = 'approved';

    public const REJECTED = 'rejected';

    public function __construct(public int $requestId, public string $event) {}

    public function handle(UsersWithPermission $usersWithPermission): void
    {
        $request = AccountRequest::with('user')->find($this->requestId);
        $tenant = $this->tenant();
        if ($request === null || $tenant === null) {
            return;
        }

        if ($this->event === self::SUBMITTED) {
            Notification::sendNow($usersWithPermission->handle('users.manage'),
                new AccountRequestMail($request, 'submitted', $tenant->name, PublicUrl::route('identity.account-requests.index')));

            return;
        }

        $mail = match (true) {
            $this->event === self::REJECTED => new AccountRequestMail($request, 'rejected', $tenant->name),
            $request->user === null => null,
            // They sign in with the account they have, then switch company.
            $request->user->login_user_id !== null => new AccountRequestMail($request, 'linked', $tenant->name, PublicUrl::route('login'), $request->user->routeNotificationForMail()),
            default => new AccountRequestMail($request, 'approved', $tenant->name, SignupStartLink::make($tenant, $request, $request->user)),
        };
        if ($mail !== null) {
            Notification::route('mail', $request->email)->notifyNow($mail);
        }
    }
}
