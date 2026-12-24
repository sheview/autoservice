<?php

namespace App\Modules\Problem\Http\Requests;

use App\Modules\Identity\Actions\UsersWithPermission;
use App\Modules\Problem\Models\Problem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProblemRequest extends FormRequest
{
    public function authorize(): bool
    {
        $problem = $this->route('problem');

        return $problem instanceof Problem ? $this->user()->can('update', $problem) : $this->user()->can('create', Problem::class);
    }

    public function rules(): array
    {
        // Whoever has it already may keep it (their role may have changed since).
        $owners = app(UsersWithPermission::class)->handle('problems.update')->modelKeys();

        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:10000'],
            'priority' => ['required', Rule::in(Problem::PRIORITIES)],
            'owner_id' => ['nullable', 'integer', Rule::in([...$owners, $this->route('problem')?->owner_id])],
            'tickets' => ['array', 'max:50'],
            'tickets.*' => ['string', 'distinct', 'size:26'],
        ];
    }

    public function attributes(): array
    {
        return __('problem.fields');
    }
}
