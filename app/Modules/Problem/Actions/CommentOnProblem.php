<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Problem\Models\Problem;

class CommentOnProblem
{
    public function handle(User $actor, Problem $problem, string $body): void
    {
        $problem->events()->create(['type' => 'comment', 'user_id' => $actor->id, 'user_name' => $actor->name, 'body' => $body]);
    }
}
