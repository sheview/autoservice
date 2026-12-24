<?php

namespace App\Modules\Change\Support;

use App\Modules\Change\Models\ChangeRequest;
use App\Modules\Identity\Models\User;

/**
 * draft → pending → approved → in_progress → review → closed. Every type is approved, a standard
 * change too. "ability" is the policy's.
 */
class ChangeWorkflow
{
    /** @var array<string, array{from: list<string>, to: string, ability: string}> */
    public const ACTIONS = [
        'submit' => ['from' => [ChangeRequest::STATUS_DRAFT], 'to' => ChangeRequest::STATUS_PENDING, 'ability' => 'update'],
        'approve' => ['from' => [ChangeRequest::STATUS_PENDING], 'to' => ChangeRequest::STATUS_APPROVED, 'ability' => 'approve'],
        // Back to its author, to change and send again.
        'reject' => ['from' => [ChangeRequest::STATUS_PENDING], 'to' => ChangeRequest::STATUS_DRAFT, 'ability' => 'approve'],
        'start' => ['from' => [ChangeRequest::STATUS_APPROVED], 'to' => ChangeRequest::STATUS_IN_PROGRESS, 'ability' => 'update'],
        'finish' => ['from' => [ChangeRequest::STATUS_IN_PROGRESS], 'to' => ChangeRequest::STATUS_REVIEW, 'ability' => 'update'],
        'close' => ['from' => [ChangeRequest::STATUS_REVIEW], 'to' => ChangeRequest::STATUS_CLOSED, 'ability' => 'approve'],
        'cancel' => ['from' => [ChangeRequest::STATUS_DRAFT, ChangeRequest::STATUS_PENDING, ChangeRequest::STATUS_APPROVED], 'to' => ChangeRequest::STATUS_CANCELLED, 'ability' => 'update'],
    ];

    /** Nobody decides on what they asked for themself. */
    public static function isOwnDecision(ChangeRequest $change, User $user, string $action): bool
    {
        return in_array($action, ['approve', 'reject'], true) && $change->created_by === $user->id;
    }

    public static function allows(ChangeRequest $change, string $action): bool
    {
        return in_array($change->status, self::ACTIONS[$action]['from'] ?? [], true);
    }

    /** @return list<string> */
    public static function actionsOf(ChangeRequest $change, User $user): array
    {
        return array_values(array_filter(array_keys(self::ACTIONS), fn (string $action) => self::allows($change, $action)
            && $user->can(self::ACTIONS[$action]['ability'], $change) && ! self::isOwnDecision($change, $user, $action)));
    }
}
