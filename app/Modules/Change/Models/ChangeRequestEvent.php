<?php

namespace App\Modules\Change\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One entry of a change's timeline. */
class ChangeRequestEvent extends Model
{
    use BelongsToTenant;

    protected $fillable = ['user_id', 'user_name', 'type', 'from_status', 'to_status', 'body'];
}
