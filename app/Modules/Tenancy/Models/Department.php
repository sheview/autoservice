<?php

namespace App\Modules\Tenancy\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A department of the company. A job can be given to one: everyone in it sees the job.
 */
class Department extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = ['name', 'description'];
}
