<?php

namespace App\Modules\Tenancy\Http\Requests;

use App\Modules\Tenancy\Http\Controllers\DepartmentController;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DepartmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can(DepartmentController::PERMISSION);
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100',
                Rule::unique('departments', 'name')->whereNull('deleted_at')->ignore($this->route('department')?->id)],
            'description' => ['nullable', 'string', 'max:255'],
        ];
    }

    public function attributes(): array
    {
        return __('tenancy.departments.fields');
    }
}
