<?php

namespace App\Modules\Contract\Actions;

use App\Modules\Contract\Http\Requests\QuickCustomerRequest;
use App\Modules\Platform\Support\SimilarText;

/**
 * The customers a name said in passing may mean ("ABC" for "บริษัท เอบีซี (ABC) จำกัด"), likeliest
 * first; the legal form does not count. For drafts: a person confirms the pick.
 */
class FindCustomersByName
{
    private const LIMIT = 5;

    public function __construct(private ListCustomers $customers) {}

    /** @return list<array{id: int, code: string, name: string, score: float}> */
    public function handle(string $name): array
    {
        $said = QuickCustomerRequest::plainName($name);
        if ($said === '') {
            return [];
        }

        return collect($this->customers->handle())
            ->map(fn (array $customer) => $customer + ['score' => mb_strtolower(trim($name)) === mb_strtolower($customer['code'])
                ? 1.0 : SimilarText::score($said, QuickCustomerRequest::plainName($customer['name']))])
            ->filter(fn (array $customer) => $customer['score'] >= SimilarText::THRESHOLD)
            ->sortByDesc('score')->take(self::LIMIT)->values()->all();
    }
}
