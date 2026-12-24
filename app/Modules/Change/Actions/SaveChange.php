<?php

namespace App\Modules\Change\Actions;

use App\Modules\Change\Models\ChangeRequest;
use App\Modules\Identity\Models\User;
use App\Modules\Problem\Actions\ChangeOfProblemMoved;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Writes a change request. Only a draft can be changed: what was approved is what is carried out.
 */
class SaveChange
{
    public function __construct(private GenerateChangeNumber $number, private ChangeOfProblemMoved $problemMoved) {}

    /** @param  array<string, mixed>  $data  the fields of ChangeForm, and problem_id when made for a problem */
    public function handle(User $actor, ?ChangeRequest $change, array $data): ChangeRequest
    {
        return DB::transaction(function () use ($actor, $change, $data) {
            $by = ['user_id' => $actor->id, 'user_name' => $actor->name];
            if ($change !== null) {
                $change = ChangeRequest::query()->lockForUpdate()->findOrFail($change->id);
                if ($change->status !== ChangeRequest::STATUS_DRAFT) {
                    throw ValidationException::withMessages(['title' => __('change.only_draft')]);
                }
                $change->update($data);
                if ($change->wasChanged()) {
                    $change->events()->create(['type' => 'updated', ...$by]);
                }

                return $change;
            }

            $change = ChangeRequest::create([
                ...$data,
                'change_no' => $this->number->handle(),
                'created_by' => $actor->id,
                'created_by_name' => $actor->name,
            ]);
            $change->events()->create(['type' => 'created', 'to_status' => $change->status, ...$by]);
            if ($change->problem_id !== null) {
                $this->problemMoved->handle($actor, $change->problem_id, $change->change_no, 'opened');
            }

            return $change;
        });
    }
}
