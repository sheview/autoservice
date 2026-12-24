<?php

namespace App\Modules\Change\Http\Requests;

use App\Modules\Change\Models\ChangeRequest;
use App\Modules\Change\Support\ChangeWorkflow;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MoveChangeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $ability = ChangeWorkflow::ACTIONS[(string) $this->input('action')]['ability'] ?? 'view';

        return $this->user()->can($ability, $this->route('change'));
    }

    public function rules(): array
    {
        $action = $this->input('action');

        return [
            'action' => ['required', Rule::in(array_keys(ChangeWorkflow::ACTIONS))],
            'note' => [Rule::requiredIf(in_array($action, ['reject', 'finish', 'close', 'cancel'], true)), 'nullable', 'string', 'max:5000'],
            ...($action === 'finish' ? ['result' => ['required', Rule::in(ChangeRequest::RESULTS)]] : []),
        ];
    }

    public function attributes(): array
    {
        return __('change.fields');
    }
}
