<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\DataScope;
use App\Modules\Identity\Support\GrantableRoles;
use App\Modules\Identity\Support\PermissionCatalog;
use App\Modules\Platform\CrossTenant\UniqueUserEmail;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Approving a request for an account: what the administrator chooses, with the limits of the user
 * form (UserRequest). Staff only: a customer's account is made on that form, with its customer.
 */
class ApproveAccountForm extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', User::class);
    }

    public function rules(): array
    {
        return [
            'role' => ['required', 'string', Rule::in(GrantableRoles::names($this->user())), Rule::notIn([PermissionCatalog::CUSTOMER_ROLE])],
            'branch_id' => ['nullable', 'integer', Rule::exists('branches', 'id')->whereNull('deleted_at'),
                ...(DataScope::of($this->user(), 'users.manage') === PermissionCatalog::SCOPE_BRANCH
                    ? [Rule::in(array_filter([$this->user()->branch_id]))] : [])],
            // Only for a person with an account in another company (ApproveAccountRequest).
            'company_email' => ['nullable', 'string', 'lowercase', 'email', 'max:255', new UniqueUserEmail],
        ];
    }

    public function attributes(): array
    {
        return __('identity.account_requests.fields');
    }
}
