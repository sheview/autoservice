<?php

namespace App\Modules\Change\Models;

use App\Modules\Change\Policies\ChangeRequestPolicy;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A planned change to a system or equipment, approved by someone other than who asked for it.
 * Moves along ChangeWorkflow. The problem it fixes belongs to the Problem module.
 */
#[UsePolicy(ChangeRequestPolicy::class)]
class ChangeRequest extends Model
{
    use BelongsToTenant, HasUlids, SoftDeletes;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_IN_PROGRESS = 'in_progress';

    /** Carried out: the approver checks the result. */
    public const STATUS_REVIEW = 'review';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_CANCELLED = 'cancelled';

    public const ACTIVE = [self::STATUS_DRAFT, self::STATUS_PENDING, self::STATUS_APPROVED, self::STATUS_IN_PROGRESS, self::STATUS_REVIEW];

    public const STATUSES = [...self::ACTIVE, self::STATUS_CLOSED, self::STATUS_CANCELLED];

    public const TYPES = ['standard', 'normal', 'emergency'];

    public const RISKS = ['low', 'medium', 'high'];

    public const RESULTS = ['success', 'failed', 'rolled_back'];

    protected $fillable = [
        'change_no', 'problem_id', 'title', 'type', 'risk', 'status', 'reason', 'impact', 'plan', 'rollback_plan',
        'planned_start_at', 'planned_end_at', 'implementer_id', 'created_by', 'created_by_name',
        'approved_by_name', 'approved_at', 'started_at', 'finished_at', 'result', 'result_note', 'closed_at',
    ];

    protected $attributes = ['status' => self::STATUS_DRAFT, 'type' => 'normal', 'risk' => 'medium'];

    protected function casts(): array
    {
        return [
            'problem_id' => 'integer',
            'implementer_id' => 'integer',
            'created_by' => 'integer',
            'planned_start_at' => 'datetime',
            'planned_end_at' => 'datetime',
            'approved_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }

    public function events(): HasMany
    {
        return $this->hasMany(ChangeRequestEvent::class);
    }
}
