<?php

namespace App\Modules\Problem\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Problem\Models\Problem;
use Illuminate\Support\Facades\DB;

/**
 * Opens a problem (with the tickets it is behind) or changes what it is about and who looks into it.
 */
class SaveProblem
{
    public function __construct(private GenerateProblemNumber $number, private LinkTickets $linkTickets) {}

    /**
     * @param  array{title: string, description: string, priority: string, owner_id?: int|null, tickets?: list<string>, root_cause?: string|null,
     *     workaround?: string|null, analysis_method?: string|null, five_whys?: list<string|null>}  $data  tickets (ulids) and what is known of the cause: only when opening
     */
    public function handle(User $actor, ?Problem $problem, array $data): Problem
    {
        $fields = collect($data)->only(['title', 'description', 'priority', 'owner_id'])->all();

        return DB::transaction(function () use ($actor, $problem, $data, $fields) {
            $by = ['user_id' => $actor->id, 'user_name' => $actor->name];
            if ($problem !== null) {
                $problem->update($fields);
                if ($problem->wasChanged()) {
                    $problem->events()->create(['type' => 'updated', ...$by]);
                }

                return $problem;
            }

            $problem = Problem::create([
                ...$fields,
                ...collect($data)->only(['root_cause', 'workaround', 'analysis_method'])->all(),
                'five_whys' => array_values(array_filter($data['five_whys'] ?? [], filled(...))),
                'problem_no' => $this->number->handle(),
                'created_by' => $actor->id,
                'created_by_name' => $actor->name,
            ]);
            $problem->events()->create(['type' => 'created', 'to_status' => $problem->status, ...$by]);
            if (($data['tickets'] ?? []) !== []) {
                $this->linkTickets->handle($actor, $problem, $data['tickets']);
            }

            return $problem;
        });
    }
}
