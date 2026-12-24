<?php

namespace App\Modules\Problem\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One entry of a problem's timeline. */
class ProblemEvent extends Model
{
    use BelongsToTenant;

    protected $fillable = ['user_id', 'user_name', 'type', 'from_status', 'to_status', 'body'];
}
