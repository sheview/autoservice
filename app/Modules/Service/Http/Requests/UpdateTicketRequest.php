<?php

namespace App\Modules\Service\Http\Requests;

use App\Modules\Document\Support\Attachments;
use App\Modules\Service\Actions\UpdateTicket;
use App\Modules\Service\Models\Ticket;
use App\Modules\Service\Support\TitlePriority;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

class UpdateTicketRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('ticket'));
    }

    protected function prepareForValidation(): void
    {
        // The device fields come only from the edit form of a ticket whose device is not in the system.
        if ($this->has('device_name')) {
            // "-" typed (or tapped) as the serial: none yet / not known.
            $this->merge(['device_serial_unknown' => $this->boolean('device_serial_unknown') || trim((string) $this->input('device_serial')) === '-']);
        }

        // The priority follows the title: a new title takes its priority, the same title keeps the
        // ticket's (one opened before the priority came from the title keeps what was picked then).
        $ticket = $this->route('ticket');
        $this->merge([
            'priority' => trim((string) $this->input('title')) === $ticket->title ? $ticket->priority : TitlePriority::of($this->input('title')),
        ]);
    }

    /** The ticket's device is not in the system: described by hand, and corrected here. */
    private function unregistered(): bool
    {
        return $this->route('ticket')->asset_id === null;
    }

    public function rules(): array
    {
        $unregistered = $this->unregistered();

        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:10000'],
            'priority' => ['required', Rule::in(Ticket::PRIORITIES)],
            'source' => ['required', Rule::in(Ticket::SOURCES)],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            // Only for a device not in the system (a registered one is edited on its asset); when sent,
            // the same as when the ticket is opened.
            'device_name' => ['sometimes', Rule::requiredIf($unregistered), 'nullable', 'string', 'max:255'],
            'device_brand' => ['sometimes', Rule::requiredIf($unregistered), 'nullable', 'string', 'max:255'],
            'device_model' => ['sometimes', Rule::requiredIf($unregistered), 'nullable', 'string', 'max:255'],
            'device_serial' => ['sometimes', Rule::requiredIf($unregistered && ! $this->boolean('device_serial_unknown')), 'nullable', 'string', 'max:255'],
            'device_serial_unknown' => ['sometimes', 'boolean'],
            'device_location' => ['sometimes', 'nullable', 'string', 'max:255'],
            'device_ip' => ['sometimes', 'nullable', 'ip'],
            ...Attachments::rules(images: true),
        ];
    }

    public function attributes(): array
    {
        return [...__('service.fields'), ...Attachments::attributes()];
    }

    /** @return array<string, mixed> the ticket fields, without the files */
    public function ticketData(): array
    {
        $data = $this->safe()->except('attachments');
        if (! $this->unregistered()) {
            return array_diff_key($data, array_flip(UpdateTicket::DEVICE_FIELDS));
        }
        if ($data['device_serial_unknown'] ?? false) {
            $data['device_serial'] = null;
        }

        return $data;
    }

    /** @return list<UploadedFile> */
    public function attachments(): array
    {
        return array_values($this->file('attachments', []));
    }

    public function after(): array
    {
        return [
            function ($validator) {
                if (! in_array($this->route('ticket')->status, Ticket::OPEN_STATUSES, true)) {
                    $validator->errors()->add('title', __('service.tickets.not_open'));
                }
            },
        ];
    }
}
