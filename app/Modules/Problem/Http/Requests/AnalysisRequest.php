<?php

namespace App\Modules\Problem\Http\Requests;

use App\Modules\Problem\Models\Problem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AnalysisRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('problem')) && $this->route('problem')->isActive();
    }

    public function rules(): array
    {
        return [
            'analysis_method' => ['nullable', Rule::in(Problem::METHODS)],
            'five_whys' => ['present', 'array', 'max:5'],
            'five_whys.*' => ['nullable', 'string', 'max:1000'],
            'fishbone' => ['present', 'array:'.implode(',', Problem::BONES)],
            'fishbone.*' => ['nullable', 'string', 'max:2000'],
            // A known error keeps its cause.
            'root_cause' => [Rule::requiredIf($this->route('problem')->known_error_at !== null), 'nullable', 'string', 'max:5000'],
            'workaround' => ['nullable', 'string', 'max:5000'],
        ];
    }

    public function attributes(): array
    {
        return __('problem.fields');
    }
}
