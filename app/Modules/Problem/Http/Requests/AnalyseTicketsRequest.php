<?php

namespace App\Modules\Problem\Http\Requests;

use App\Modules\Problem\Models\Problem;
use Illuminate\Foundation\Http\FormRequest;

/** The tickets to look for a cause in: for who may open a problem. */
class AnalyseTicketsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Problem::class);
    }

    public function rules(): array
    {
        return ['tickets' => ['required', 'array', 'max:50'], 'tickets.*' => ['string', 'size:26']];
    }

    public function attributes(): array
    {
        return __('problem.fields');
    }
}
