<?php

namespace App\Modules\Problem\Models;

use App\Modules\Problem\Policies\ProblemPolicy;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * The cause behind tickets that keep coming back. Moves along ProblemWorkflow. Tickets, users and
 * changes belong to other modules and are read through their actions.
 */
#[UsePolicy(ProblemPolicy::class)]
class Problem extends Model
{
    use BelongsToTenant, HasUlids, SoftDeletes;

    public const STATUS_OPEN = 'open';

    public const STATUS_INVESTIGATING = 'investigating';

    /** The cause is known, the permanent fix is not made yet: technicians use the workaround. */
    public const STATUS_KNOWN_ERROR = 'known_error';

    /** Waiting for the permanent fix (a change). */
    public const STATUS_PENDING_FIX = 'pending_fix';

    /** Fixed for good: watched for a while to see that it does not come back. */
    public const STATUS_MONITORING = 'monitoring';

    public const STATUS_CLOSED = 'closed';

    public const STATUS_CANCELLED = 'cancelled';

    public const ACTIVE = [self::STATUS_OPEN, self::STATUS_INVESTIGATING, self::STATUS_KNOWN_ERROR, self::STATUS_PENDING_FIX, self::STATUS_MONITORING];

    public const STATUSES = [...self::ACTIVE, self::STATUS_CLOSED, self::STATUS_CANCELLED];

    /** From here a change can be asked for: the cause is known. */
    public const FIXABLE = [self::STATUS_KNOWN_ERROR, self::STATUS_PENDING_FIX];

    public const PRIORITIES = ['critical', 'high', 'medium', 'low'];

    public const METHODS = ['five_whys', 'fishbone'];

    /** The bones of the fishbone diagram. */
    public const BONES = ['people', 'process', 'equipment', 'material', 'environment', 'measurement'];

    protected $fillable = [
        'problem_no', 'title', 'description', 'priority', 'status', 'owner_id', 'created_by', 'created_by_name',
        'analysis_method', 'five_whys', 'fishbone', 'root_cause', 'workaround', 'resolution',
        'known_error_at', 'monitor_until', 'closed_at',
    ];

    protected $attributes = ['status' => self::STATUS_OPEN, 'priority' => 'medium', 'five_whys' => '[]', 'fishbone' => '{}'];

    protected function casts(): array
    {
        return [
            'owner_id' => 'integer',
            'created_by' => 'integer',
            'five_whys' => 'array',
            'fishbone' => 'array',
            'known_error_at' => 'datetime',
            'monitor_until' => 'date',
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
        return $this->hasMany(ProblemEvent::class);
    }

    public function ticketLinks(): HasMany
    {
        return $this->hasMany(ProblemTicket::class);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }
}
