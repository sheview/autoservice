<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Identity\Models\User;

/**
 * The issue/loan requests a person asked for, or that are made out to them, that are not finished:
 * a draft of theirs, or one waiting for approval or to be handed out. As links to the requests.
 */
class OwnOpenCheckouts
{
    public const LIMIT = 200;

    /** @return list<string> the requests' pages */
    public function handle(User $user): array
    {
        return CheckoutRequest::query()
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q
                    ->whereIn('status', CheckoutRequest::OPEN_STATUSES)
                    ->where(fn ($q) => $q->where('requester_id', $user->id)->orWhere('borrower_user_id', $user->id)))
                // A draft is only its writer's.
                ->orWhere(fn ($q) => $q->where('status', CheckoutRequest::STATUS_DRAFT)->where('requester_id', $user->id)))
            ->limit(self::LIMIT)
            ->pluck('ulid')
            ->map(fn (string $ulid) => route('asset.requests.show', $ulid))
            ->all();
    }
}
