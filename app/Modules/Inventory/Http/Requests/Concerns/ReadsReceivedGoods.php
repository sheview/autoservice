<?php

namespace App\Modules\Inventory\Http\Requests\Concerns;

use App\Modules\Document\Support\PhotoSlots;

/**
 * What both receiving forms take about the goods: their serial numbers, as text with one per line
 * or as a list, and the photos the buyer took of them.
 */
trait ReadsReceivedGoods
{
    /** Blank lines are dropped. */
    protected function prepareForValidation(): void
    {
        $serials = $this->input('serials');
        if (is_string($serials)) {
            $serials = preg_split('/\r\n|\r|\n/', $serials) ?: [];
        }
        if (is_array($serials)) {
            $this->merge(['serials' => array_values(array_filter(
                array_map(fn ($serial) => is_scalar($serial) ? trim((string) $serial) : $serial, $serials),
                fn ($serial) => $serial !== '' && $serial !== null,
            ))]);
        }
    }

    /** @return array<string, list<mixed>> */
    protected function goodsRules(): array
    {
        return [
            'serials' => ['nullable', 'array', 'max:'.self::MAX_SERIALS],
            'serials.*' => ['string', 'max:255', 'distinct:ignore_case'],
            'photos' => ['nullable', 'array', 'max:'.PhotoSlots::COUNT],
            'photos.*' => PhotoSlots::FILE_RULES,
        ];
    }

    /**
     * What the user may not decide is left out: following a new part by serial (parts.serials),
     * and the photos of a part (parts.update, as on the part's own page).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function allowed(array $data, bool $asPart): array
    {
        if (! $this->user()->can('parts.serials')) {
            unset($data['track_serial']);
        }
        if ($asPart && ! $this->user()->can('parts.update')) {
            unset($data['photos']);
        }

        return $data;
    }

    public function attributes(): array
    {
        $fields = __('inventory.purchase_requests.fields');

        return [...$fields, 'serials.*' => $fields['serials'], 'photos.*' => $fields['photos']];
    }
}
