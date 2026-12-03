<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\CheckoutRequest;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;

/**
 * The issue/loan requests a person decided on that are finished — handed out in full, closed,
 * rejected or cancelled — in the last DAYS days: the "done" card of their "my work", to look back on.
 */
class CheckoutsHandled
{
    public const DAYS = 30;

    public const LIMIT = 50;

    public const DONE_STATUSES = [
        CheckoutRequest::STATUS_FULFILLED, CheckoutRequest::STATUS_CLOSED,
        CheckoutRequest::STATUS_REJECTED, CheckoutRequest::STATUS_CANCELLED,
    ];

    /**
     * Each with date = the day it was finished (last changed).
     *
     * @return list<array{id: int, ulid: string, request_no: string, borrower: string|null, status: string, date: string}>
     */
    public function handle(User $user): array
    {
        if (! $user->can('asset-checkouts.approve') && ! $user->can('asset-checkouts.fulfill')) {
            return [];
        }
        $tz = config('app.timezone');

        return CheckoutRequest::query()
            ->where('approved_by', $user->id)
            ->whereIn('status', self::DONE_STATUSES)
            ->where('updated_at', '>=', CarbonImmutable::now($tz)->subDays(self::DAYS)->startOfDay())
            ->orderByDesc('updated_at')
            ->limit(self::LIMIT)
            ->get()
            ->map(fn (CheckoutRequest $request) => [
                'id' => $request->id,
                'ulid' => $request->ulid,
                'request_no' => $request->request_no,
                'borrower' => $request->borrower_name,
                'status' => $request->status,
                'date' => ($request->closed_at ?? $request->updated_at)->timezone($tz)->toDateString(),
            ])
            ->values()
            ->all();
    }
}
