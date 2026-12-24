<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Problem\Models\Problem;
use Illuminate\Support\Facades\DB;

/**
 * What was found so far: the 5 whys or the fishbone, the root cause and the workaround.
 */
class SaveAnalysis
{
    /**
     * @param  array{analysis_method: string|null, five_whys: list<string|null>, fishbone: array<string, string|null>, root_cause: string|null, workaround: string|null}  $data
     */
    public function handle(User $actor, Problem $problem, array $data): void
    {
        DB::transaction(function () use ($actor, $problem, $data) {
            $problem->fill([
                ...$data,
                'five_whys' => array_values(array_filter($data['five_whys'], filled(...))),
                'fishbone' => array_filter(array_intersect_key($data['fishbone'], array_flip(Problem::BONES)), filled(...)),
            ]);
            $workaround = $problem->isDirty('workaround') && filled($problem->workaround);
            $problem->save();
            if ($problem->wasChanged()) {
                $problem->events()->create([
                    'type' => $workaround ? 'workaround' : 'analysis', 'user_id' => $actor->id, 'user_name' => $actor->name,
                    'body' => $workaround ? $problem->workaround : null,
                ]);
            }
        });
    }
}
