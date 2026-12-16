<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Document\Support\PhotoSlots;
use App\Modules\Inventory\Models\Part;

/**
 * Spare parts of the current company for people of another company (cross-company sharing):
 * what it is and how many are in stock, read-only. Called inside the owner company through
 * ShareGateway, which has already decided the person may look. Costs are not shown.
 */
class SharedPartSearch
{
    /**
     * @param  int|null  $categoryId  only this category (asset categories are shared with parts)
     * @return list<array{id: int, code: string, name: string, part_number: string|null, brand: string|null, unit: string|null, qty_on_hand: int,
     *     category_id: int|null, photo_id: int|null}> photo_id: the media of the main photo, if any
     */
    public function handle(string $search, int $limit = 30, ?int $categoryId = null): array
    {
        $search = trim($search);

        return Part::query()
            ->with('media')
            ->where('is_active', true)
            ->when($categoryId, fn ($q, $id) => $q->where('asset_category_id', $id))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('code', 'like', "%{$search}%")
                ->orWhere('name', 'like', "%{$search}%")
                ->orWhere('part_number', 'like', "%{$search}%")
                ->orWhere('brand', 'like', "%{$search}%")))
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(fn (Part $part) => [
                ...$part->only(['id', 'code', 'name', 'part_number', 'brand', 'unit']),
                'qty_on_hand' => (int) $part->qty_on_hand,
                'category_id' => $part->asset_category_id,
                'photo_id' => PhotoSlots::find($part, 0)?->id,
            ])
            ->all();
    }
}
