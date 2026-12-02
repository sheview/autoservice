<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Document\Support\PhotoSlots;
use App\Modules\Inventory\Models\Part;
use Illuminate\Support\Facades\Gate;

/**
 * Parts as plain arrays for the issue/loan requests (Asset module): by id, or found by a search
 * (active parts only), with what is on hand and the unit cost (satang) for auto-approval.
 */
class PartsForCheckout
{
    public const LIMIT = 30;

    /**
     * @param  list<int>|null  $ids  these parts (deleted and inactive ones too); null = search
     * @param  int|null  $categoryId  a search only in this category (asset categories are shared with parts)
     * @return array<int, array{id: int, code: string, name: string, part_number: string|null, brand: string|null, unit: string, category_id: int|null,
     *     qty_on_hand: int, unit_cost: int|null, is_active: bool, track_serial: bool, photo: string|null}> keyed by id
     */
    public function handle(?array $ids = null, string $search = '', ?int $categoryId = null): array
    {
        $query = $ids !== null
            ? Part::withTrashed()->whereKey($ids)
            : Part::query()->where('is_active', true)
                ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                    ->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%")
                    ->orWhere('part_number', 'like', "%{$search}%")))
                ->when($categoryId, fn ($q, $id) => $q->where('asset_category_id', $id))
                ->orderBy('name')
                ->limit(self::LIMIT);
        // The photo only for whoever may open it (the photo address checks the same).
        $photos = Gate::allows('viewAny', Part::class);

        return $query->with('media')->get(['id', 'code', 'name', 'part_number', 'brand', 'unit', 'qty_on_hand', 'unit_cost', 'is_active', 'track_serial', 'asset_category_id'])
            ->mapWithKeys(fn (Part $part) => [$part->id => [
                'id' => $part->id,
                'code' => $part->code,
                'name' => $part->name,
                'part_number' => $part->part_number,
                'brand' => $part->brand,
                'unit' => $part->unit,
                'category_id' => $part->asset_category_id,
                'qty_on_hand' => (int) $part->qty_on_hand,
                'unit_cost' => $part->unit_cost,
                'is_active' => (bool) $part->is_active,
                // Issued by choosing pieces (serial numbers), not by a quantity.
                'track_serial' => (bool) $part->track_serial,
                'photo' => $photos ? PhotoSlots::thumbnail($part, fn (int $slot) => route('inventory.parts.photos.show', [$part, $slot])) : null,
            ]])
            ->all();
    }
}
