<?php

namespace App\Modules\Change\Http\Requests;

use App\Modules\Change\Models\ChangeRequest;
use App\Modules\Identity\Actions\UsersWithPermission;
use App\Modules\Problem\Actions\ProblemBrief;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ChangeForm extends FormRequest
{
    public function authorize(): bool
    {
        $change = $this->route('change');

        return $change instanceof ChangeRequest ? $this->user()->can('update', $change) : $this->user()->can('create', ChangeRequest::class);
    }

    public function rules(): array
    {
        $people = app(UsersWithPermission::class)->handle('changes.update')->modelKeys();
        $text = ['required', 'string', 'max:10000'];

        return [
            'title' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in(ChangeRequest::TYPES)],
            'risk' => ['required', Rule::in(ChangeRequest::RISKS)],
            'reason' => $text,
            'impact' => $text,
            'plan' => $text,
            'rollback_plan' => $text,
            'planned_start_at' => ['required', 'date_format:Y-m-d\TH:i'],
            'planned_end_at' => ['required', 'date_format:Y-m-d\TH:i', 'after:planned_start_at'],
            // Whoever has it already may keep it (their role may have changed since).
            'implementer_id' => ['required', 'integer', Rule::in([...$people, $this->route('change')?->implementer_id])],
            // Only when the change is made; it stays with its problem afterwards.
            'problem' => ['nullable', 'string', 'size:26', function (string $attribute, mixed $value, callable $fail) {
                if (! (app(ProblemBrief::class)->handle($this->user(), (string) $value)['fixable'] ?? false)) {
                    $fail(__('change.problem_not_ready'));
                }
            }],
        ];
    }

    public function attributes(): array
    {
        return __('change.fields');
    }

    /** @return array<string, mixed> */
    public function changeData(): array
    {
        $data = $this->safe()->except('problem');
        if ($this->route('change') === null && $this->filled('problem')) {
            $data['problem_id'] = app(ProblemBrief::class)->handle($this->user(), (string) $this->input('problem'))['id'];
        }

        return $data;
    }
}
