<?php

namespace App\Modules\Change\Actions;

use App\Modules\Change\Models\ChangeRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Support\Modules;

/** How many changes wait for this person to approve or to check the result (the number on the menu). */
class PendingChangeApprovals
{
    public function __construct(private Modules $modules) {}

    public function handle(User $user): int
    {
        if (! $this->modules->enabled('change') || $user->customer_id !== null || ! $user->can('changes.approve')) {
            return 0;
        }

        return SearchChanges::visibleTo(ChangeRequest::query(), $user, 'changes.approve')
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', ChangeRequest::STATUS_PENDING)
                    ->where(fn ($q) => $q->whereNull('created_by')->orWhere('created_by', '!=', $user->id)))
                ->orWhere('status', ChangeRequest::STATUS_REVIEW))
            ->count();
    }
}
