<?php

namespace App\Modules\Contract\Actions;

use App\Modules\Contract\Exports\CustomersExport;
use App\Modules\Contract\Models\Customer;
use App\Modules\Identity\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

/**
 * Imports an uploaded customer Excel file (the layout of CustomersExport, so an exported list can be
 * edited and imported back) row by row, in the current tenant.
 *
 * A row whose code is already a customer's (case ignored) updates that customer; any other row
 * creates one, and a row with no code gets the next "CUST001" (SaveCustomer). A column missing from
 * the file leaves the customer as it is; "สัญญา" (contract count) and unknown columns are ignored.
 * Each row needs customers.update on that customer, or customers.create for a new one.
 * A bad row is skipped and reported with its Excel row number; the other rows are still imported.
 */
class ImportCustomers
{
    public const MAX_ROWS = 2000;

    /** At most this many row errors are reported. */
    public const MAX_ERRORS = 200;

    /** The columns read from the file (all text). */
    public const COLUMNS = ['code', 'name', 'short_name', 'tax_id', 'contact_name', 'phone', 'email', 'address', 'notes'];

    public function __construct(private SaveCustomer $saveCustomer) {}

    /**
     * @return array{ok: bool, total: int, created: int, updated: int, failed: int,
     *     errors: list<array{row: int|null, messages: list<string>}>}
     */
    public function handle(UploadedFile $file, User $actor): array
    {
        try {
            $rows = Excel::toCollection(null, $file)->first() ?? collect();
        } catch (Throwable $e) {
            report($e);

            return $this->failed(__('contract.customer_imports.unreadable'));
        }

        $columns = $this->mapHeadings($rows->first()?->all() ?? []);
        if (! in_array('name', $columns, true)) {
            return $this->failed(__('contract.customer_imports.missing_headings'));
        }

        $dataRows = $rows->slice(1)->filter(fn (Collection $row) => $row->contains(fn ($cell) => $cell !== null && trim((string) $cell) !== ''));
        if ($dataRows->count() > self::MAX_ROWS) {
            return $this->failed(__('contract.customer_imports.too_many_rows', ['max' => self::MAX_ROWS]));
        }

        $result = ['ok' => true, 'total' => $dataRows->count(), 'created' => 0, 'updated' => 0, 'failed' => 0, 'errors' => []];

        foreach ($dataRows as $index => $row) {
            $values = [];
            foreach ($columns as $cell => $column) {
                $value = $row[$cell] ?? null;
                // Every column is text: a tax id or phone may come back as a number.
                $value = is_scalar($value) ? trim((string) $value) : null;
                $values[$column] = $value === '' ? null : $value;
            }

            $outcome = $this->importRow($values, $actor);

            if (is_array($outcome)) {
                $result['failed']++;
                if (count($result['errors']) < self::MAX_ERRORS) {
                    // Excel rows start at 1; $index 0 is the heading row.
                    $result['errors'][] = ['row' => $index + 1, 'messages' => $outcome];
                }
            } else {
                $result[$outcome]++;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, string|null>  $values  column => cell (only the columns of the file)
     * @return 'created'|'updated'|list<string> the counter to bump, or the error messages
     */
    private function importRow(array $values, User $actor): string|array
    {
        $code = $values['code'] ?? null;
        $existing = $code === null ? null : Customer::withTrashed()
            ->whereRaw('lower(code) = ?', [mb_strtolower($code)])
            ->first();
        if ($existing?->trashed()) {
            return [__('contract.customer_imports.code_deleted', ['code' => $code])];
        }
        if ($existing ? ! $actor->can('update', $existing) : ! $actor->can('create', Customer::class)) {
            return [__('contract.customer_imports.not_allowed', ['code' => $code ?? $values['name'] ?? ''])];
        }

        $data = [];
        foreach (self::COLUMNS as $column) {
            $data[$column] = array_key_exists($column, $values) ? $values[$column] : $existing?->{$column};
        }
        // The existing customer keeps its own spelling of the code.
        $data['code'] = $existing?->code ?? $code;

        $validator = Validator::make($data, [
            'code' => ['nullable', 'string', 'regex:/^[A-Za-z0-9_-]{1,30}$/'],
            'name' => ['required', 'string', 'max:255'],
            'short_name' => ['nullable', 'string', 'max:50'],
            'tax_id' => ['nullable', 'string', 'max:20'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:2000'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], [], __('contract.fields'));
        if ($validator->fails()) {
            return $validator->errors()->all();
        }

        $this->saveCustomer->handle($existing, $data);

        return $existing ? 'updated' : 'created';
    }

    /**
     * Map a heading row to column index => column: the export's Thai headings or the column keys.
     *
     * @param  array<int, mixed>  $headingRow
     * @return array<int, string>
     */
    private function mapHeadings(array $headingRow): array
    {
        $byLabel = [];
        foreach (self::COLUMNS as $column) {
            $byLabel[mb_strtolower(__("ui.customers.{$column}"))] = $column;
            $byLabel[$column] = $column;
        }

        $map = [];
        foreach ($headingRow as $index => $heading) {
            $heading = mb_strtolower(trim((string) $heading));
            if (isset($byLabel[$heading]) && ! in_array($byLabel[$heading], $map, true)) {
                $map[$index] = $byLabel[$heading];
            }
        }

        return $map;
    }

    /**
     * @return array{ok: bool, total: int, created: int, updated: int, failed: int,
     *     errors: list<array{row: int|null, messages: list<string>}>}
     */
    private function failed(string $message): array
    {
        return ['ok' => false, 'total' => 0, 'created' => 0, 'updated' => 0, 'failed' => 0, 'errors' => [['row' => null, 'messages' => [$message]]]];
    }
}
