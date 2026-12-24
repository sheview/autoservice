<?php

namespace App\Modules\Problem\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A ticket (Service module) the problem is behind. */
class ProblemTicket extends Model
{
    use BelongsToTenant;

    protected $fillable = ['ticket_id'];

    protected function casts(): array
    {
        return ['ticket_id' => 'integer'];
    }

    public function problem(): BelongsTo
    {
        return $this->belongsTo(Problem::class);
    }
}
