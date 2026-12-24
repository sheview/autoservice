<?php

namespace App\Modules\Problem\Http\Requests;

use App\Modules\Problem\Support\ProblemWorkflow;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** What each step needs to be told (ProblemWorkflow). */
class MoveProblemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('problem'));
    }

    public function rules(): array
    {
        return [
            'action' => ['required', Rule::in(array_keys(ProblemWorkflow::ACTIONS))],
            ...match ($this->input('action')) {
                'known_error' => ['root_cause' => ['required', 'string', 'max:5000'], 'workaround' => ['nullable', 'string', 'max:5000']],
                'monitor' => ['resolution' => ['required', 'string', 'max:5000'], 'monitor_until' => ['required', 'date_format:Y-m-d', 'after_or_equal:today']],
                'close' => ['confirmed' => ['accepted'], 'note' => ['required', 'string', 'max:5000']],
                'recur', 'cancel' => ['note' => ['required', 'string', 'max:5000']],
                default => ['note' => ['nullable', 'string', 'max:5000']],
            },
        ];
    }

    public function attributes(): array
    {
        return __('problem.fields');
    }
}
