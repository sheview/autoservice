<?php

namespace App\Modules\Contract\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Contract\Actions\ImportCustomers;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Customers from Excel: for whoever may add or edit customers (each row is checked again by ImportCustomers).
 */
class CustomerImportController extends Controller
{
    public static function allowed(User $user): bool
    {
        return $user->can('customers.create') || $user->can('customers.update');
    }

    public function create(Request $request): Response
    {
        abort_unless(self::allowed($request->user()), 403);

        return $this->page(null);
    }

    /**
     * The import runs here and the page comes back with its result (nothing is kept about it).
     */
    public function store(Request $request, ImportCustomers $importCustomers): Response
    {
        abort_unless(self::allowed($request->user()), 403);

        $request->validate(
            ['file' => ['required', 'file', 'mimes:xlsx,xls,csv', 'max:5120']],
            attributes: ['file' => __('contract.customer_imports.file')],
        );

        return $this->page($importCustomers->handle($request->file('file'), $request->user()));
    }

    /**
     * An empty sheet with the import headings.
     */
    public function template(Request $request): BinaryFileResponse
    {
        abort_unless(self::allowed($request->user()), 403);

        $headings = array_map(fn (string $column) => __("ui.customers.{$column}"), ImportCustomers::COLUMNS);

        return Excel::download(new class($headings) implements FromArray, ShouldAutoSize, WithHeadings
        {
            /** @param list<string> $headings */
            public function __construct(private array $headings) {}

            public function array(): array
            {
                return [];
            }

            public function headings(): array
            {
                return $this->headings;
            }
        }, 'customer-import-template.xlsx');
    }

    /**
     * @param  array<string, mixed>|null  $result  from ImportCustomers
     */
    private function page(?array $result): Response
    {
        return Inertia::render('Contract/Customers/Import', [
            'result' => $result,
            'maxRows' => ImportCustomers::MAX_ROWS,
        ]);
    }
}
