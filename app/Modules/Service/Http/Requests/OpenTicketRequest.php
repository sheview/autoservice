<?php

namespace App\Modules\Service\Http\Requests;

use App\Modules\Asset\Actions\AssetSummaries;
use App\Modules\Contract\Actions\CoveringContracts;
use App\Modules\Document\Support\Attachments;
use App\Modules\Identity\Actions\DepartmentsWithPermission;
use App\Modules\Identity\Actions\RolesWithPermission;
use App\Modules\Platform\Actions\TicketCompanies;
use App\Modules\Platform\Support\Modules;
use App\Modules\Service\Http\Controllers\TicketController;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Support\TitlePriority;
use App\Modules\Tenancy\Support\TenantContext;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class OpenTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', Ticket::class);
    }

    /**
     * A customer account opens tickets for its own customer, through the portal, without choosing
     * the contract (OpenTicket picks the covering one) or an assignee.
     */
    protected function prepareForValidation(): void
    {
        $user = $this->user();

        if ($user->customer_id !== null) {
            $this->merge([
                'customer_id' => $user->customer_id,
                'source' => 'portal',
                'contract_id' => null,
                'assignee_id' => null,
                'assignee_role' => null,
                'assignee_department_id' => null,
                // The person reporting is the account holder unless they name someone else.
                'contact_name' => $this->filled('contact_name') ? $this->input('contact_name') : $user->name,
                'contact_phone' => $this->filled('contact_phone') ? $this->input('contact_phone') : $user->phone,
            ]);
        }

        $this->merge([
            // "-" typed (or tapped) as the serial: none yet / not known.
            'device_serial_unknown' => $this->boolean('device_serial_unknown') || trim((string) $this->input('device_serial')) === '-',
            // The priority (and so the SLA) comes from the title: nobody picks it.
            'priority' => TitlePriority::of($this->input('title')),
        ]);
    }

    /** Our own staff with tickets.assign; a customer account never assigns. */
    private function mustAssign(): bool
    {
        return $this->user()->customer_id === null && $this->user()->can('tickets.assign');
    }

    /**
     * Our own staff give the customer and the contract of every ticket they open: a covering contract
     * from the list, or (when the customer has none that covers the job) one typed by hand.
     * A customer account does not (OpenTicket picks the covering contract); nor without contracts.
     */
    private function isStaff(): bool
    {
        return $this->user()->customer_id === null;
    }

    /** Staff said the job is outside any contract. */
    private function outsideContract(): bool
    {
        return $this->mustGiveContract() && $this->filled('outside_contract');
    }

    private function mustGiveContract(): bool
    {
        return $this->user()->customer_id === null && app(Modules::class)->enabled('contract');
    }

    /** No asset picked: the device is not in the system and must be described by hand. */
    private function unregistered(): bool
    {
        return ! $this->filled('asset_id');
    }

    /**
     * Customer, asset, contract and assignee must be rows of the current tenant (RLS + tenant scope).
     */
    public function rules(): array
    {
        return [
            // Someone who works in several companies says which one the ticket is for, and it must be the
            // one open now: it may have been changed in another tab since the form was opened.
            'company' => app(TicketCompanies::class)->handle($this->user()) === []
                ? ['nullable', 'string']
                : ['required', 'string', Rule::in([app(TenantContext::class)->tenant()->ulid])],
            'customer_id' => [Rule::requiredIf($this->mustGiveContract()), 'nullable', 'integer', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'asset_id' => ['nullable', 'integer'],
            // Checked in after(): a covering contract, or why the job is outside any contract
            // (with a reference: quotation, PO, paper contract — required for "other").
            'contract_id' => ['nullable', 'integer'],
            'outside_contract' => ['nullable', Rule::in(Ticket::OUTSIDE_CONTRACT)],
            'contract_ref' => [Rule::requiredIf($this->mustGiveContract() && $this->input('outside_contract') === 'other'), 'nullable', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            // Staff take the call: what is wrong, who reported it and how to reach them. A customer
            // account is the one reporting (prepareForValidation).
            'description' => [Rule::requiredIf($this->isStaff()), 'nullable', 'string', 'max:10000'],
            'priority' => ['required', Rule::in(Ticket::PRIORITIES)],
            'source' => ['required', Rule::in(Ticket::SOURCES)],
            'contact_name' => [Rule::requiredIf($this->isStaff()), 'nullable', 'string', 'max:255'],
            'contact_phone' => [Rule::requiredIf($this->isStaff()), 'nullable', 'string', 'max:50'],
            // Staff who may assign must pick who takes the job — a person, a department or a role (everyone in it
            // sees the job): no ticket is left unassigned on opening.
            'assignee_id' => [Rule::requiredIf($this->mustAssign() && ! $this->filled('assignee_role') && ! $this->filled('assignee_department_id')), 'nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)->whereNull('deleted_at')],
            'assignee_department_id' => ['nullable', 'integer', app(DepartmentsWithPermission::class)->rule(TicketController::ASSIGNABLE_PERMISSION)],
            'assignee_role' => ['nullable', 'string', Rule::in(array_column(app(RolesWithPermission::class)->handle(TicketController::ASSIGNABLE_PERMISSION), 'name'))],
            // A device not in the system: what it is, and its serial unless that is knowingly unknown.
            'device_name' => [Rule::requiredIf($this->unregistered()), 'nullable', 'string', 'max:255'],
            'device_brand' => [Rule::requiredIf($this->unregistered()), 'nullable', 'string', 'max:255'],
            'device_model' => [Rule::requiredIf($this->unregistered()), 'nullable', 'string', 'max:255'],
            'device_serial' => [Rule::requiredIf($this->unregistered() && ! $this->boolean('device_serial_unknown')), 'nullable', 'string', 'max:255'],
            'device_serial_unknown' => ['boolean'],
            'device_location' => ['nullable', 'string', 'max:255'],
            'device_ip' => ['nullable', 'ip'],
            ...Attachments::rules(images: true),
        ];
    }

    public function messages(): array
    {
        return [
            'company.required' => __('ui.tickets.company_required'),
            'company.in' => __('ui.tickets.company_changed', ['company' => app(TenantContext::class)->tenant()?->name]),
        ];
    }

    public function attributes(): array
    {
        return [...__('service.fields'), ...Attachments::attributes()];
    }

    /**
     * @return array<string, mixed> the ticket fields, without the files. A registered asset brings its
     *                              own device facts (OpenTicket), so what was typed for it is dropped.
     */
    public function ticketData(): array
    {
        $data = $this->safe()->except(['attachments', 'company']);
        // A contract of the system, or a job outside any (with its reference): never both; a customer
        // account gives neither (OpenTicket takes the covering contract).
        if ($this->outsideContract()) {
            $data['contract_id'] = null;
        } else {
            $data['outside_contract'] = null;
            $data['contract_ref'] = null;
        }
        if (! $this->unregistered()) {
            return collect($data)->except(self::DEVICE_FIELDS)->all();
        }
        if ($data['device_serial_unknown']) {
            $data['device_serial'] = null;
        }

        return $data;
    }

    private const DEVICE_FIELDS = ['device_name', 'device_brand', 'device_model', 'device_serial', 'device_serial_unknown', 'device_location', 'device_ip'];

    /** @return list<UploadedFile> */
    public function attachments(): array
    {
        return array_values($this->file('attachments', []));
    }

    /**
     * The asset must be one the user can see and belong to the chosen customer; the contract must
     * cover that customer/asset today; only users with tickets.assign pick an assignee.
     */
    public function after(): array
    {
        return [
            function ($validator) {
                if ($validator->errors()->isNotEmpty()) {
                    return;
                }

                if (($this->filled('assignee_id') || $this->filled('assignee_role') || $this->filled('assignee_department_id')) && ! $this->user()->can('tickets.assign')) {
                    $validator->errors()->add('assignee_id', __('service.tickets.cannot_assign'));
                }

                $assetId = $this->integer('asset_id') ?: null;
                $customerId = $this->integer('customer_id') ?: null;

                if ($assetId !== null) {
                    $asset = app(AssetSummaries::class)->handle($this->user(), ['ids' => [$assetId]])[0] ?? null;
                    if ($asset === null) {
                        $validator->errors()->add('asset_id', __('validation.exists', ['attribute' => __('service.fields.asset_id')]));

                        return;
                    }
                    if ($customerId !== null && $asset['customer_id'] !== $customerId) {
                        $validator->errors()->add('asset_id', __('service.tickets.asset_other_customer'));
                    }
                    $customerId ??= $asset['customer_id'];
                }

                $covering = collect(app(CoveringContracts::class)->handle($customerId, $assetId))->pluck('id');
                if ($this->filled('contract_id') && ! $this->outsideContract()) {
                    if (! $covering->contains($this->integer('contract_id'))) {
                        $validator->errors()->add('contract_id', __('service.tickets.contract_not_covering'));
                    }
                } elseif ($this->mustGiveContract() && ! $this->outsideContract()) {
                    // A covering contract from the list, or why the job is outside one (also when the
                    // customer has a contract that does not take in this job).
                    $validator->errors()->add(
                        $covering->isNotEmpty() ? 'contract_id' : 'outside_contract',
                        __($covering->isNotEmpty() ? 'service.tickets.contract_required' : 'service.tickets.outside_contract_required'),
                    );
                }
            },
        ];
    }
}
