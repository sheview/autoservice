<?php

namespace App\Modules\Contract\Http\Requests;

use App\Modules\Contract\Models\Customer;
use App\Modules\Platform\Support\SimilarText;
use Closure;

/**
 * A customer added from another form (opening a ticket): the rules of the customer form, and never
 * one that is already there. "บริษัท ก จำกัด", "บจก. ก" and "ก" count as the same name.
 */
class QuickCustomerRequest extends CustomerRequest
{
    /** Words of a company's legal form, which people leave out or shorten. */
    private const LEGAL_FORMS = ['ห้างหุ้นส่วนจำกัด', 'ห้างหุ้นส่วน', 'บริษัท', 'จำกัด', 'มหาชน', 'บจก', 'บมจ', 'หจก'];

    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail) {
            $name = self::plainName((string) $value);
            $same = Customer::query()->orderBy('id')->get(['id', 'code', 'name'])
                ->first(fn (Customer $customer) => self::plainName($customer->name) === $name);
            if ($same) {
                $fail(__('contract.customers.already_there', ['name' => $same->name, 'code' => $same->code]));
            }
        }]] + parent::rules();
    }

    private static function plainName(string $name): string
    {
        // "ํา" typed as two characters is the same letter as "ำ".
        $whole = SimilarText::normalize(str_replace("\u{0E4D}\u{0E32}", "\u{0E33}", $name));

        return str_replace(self::LEGAL_FORMS, '', $whole) ?: $whole;
    }
}
