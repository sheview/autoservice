<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Jobs\SendAccountRequestMail;
use App\Modules\Identity\Models\AccountRequest;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Somebody with a proven e-mail asks for an account of the company; those who manage its users are
 * told. Nothing happens (null) when there is an account or a waiting request already: the page then
 * says which.
 */
class SubmitAccountRequest
{
    public function __construct(private TenantContext $context, private AccountStanding $standing) {}

    /** @param  array{name: string, phone: string, position?: string|null}  $data */
    public function handle(Tenant $tenant, string $email, array $data): ?AccountRequest
    {
        return $this->context->run($tenant, function () use ($email, $data): ?AccountRequest {
            if (! in_array($this->standing->handle($email)['state'], [AccountStanding::NONE, AccountStanding::OTHER_COMPANY], true)) {
                return null;
            }

            try {
                $request = AccountRequest::create([...$data, 'email' => $email, 'consented_at' => now()]);
            } catch (UniqueConstraintViolationException) {
                return null; // sent twice at the same moment: the first one counts
            }

            SendAccountRequestMail::dispatch($request->id, SendAccountRequestMail::SUBMITTED);

            return $request;
        });
    }
}
