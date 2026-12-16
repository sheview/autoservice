<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\Asset;
use App\Modules\Document\Support\PhotoSlots;

/**
 * Assets of the current company for people of another company (cross-company sharing): a few
 * plain fields, read-only. Called inside the owner company through ShareGateway, which has
 * already decided the person may look; branch scopes of the owner do not apply to them, only the
 * branches the share names (none named = every branch).
 */
class SharedAssetSearch
{
    public function __construct(private AssetHeldQuantities $held) {}

    /**
     * @param  list<int>  $branchIds  only assets of these branches; empty = all
     * @param  int|null  $categoryId  only this category
     * @return list<array{id: int, available: int, asset_code: string, name: string, category: string|null, brand: string|null, model: string|null,
     *     serial_number: string|null, status: string, location: string|null, quantity: int, unit: string|null, photo_id: int|null}>
     *     photo_id: the media of the main photo, if any
     */
    public function handle(string $search, array $branchIds = [], int $limit = 30, ?int $categoryId = null): array
    {
        $search = trim($search);

        $assets = Asset::query()
            ->with(['category:id,name', 'media'])
            ->when($categoryId, fn ($q, $id) => $q->where('category_id', $id))
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('asset_code', 'like', "%{$search}%")
                ->orWhere('name', 'like', "%{$search}%")
                ->orWhere('brand', 'like', "%{$search}%")
                ->orWhere('model', 'like', "%{$search}%")
                ->orWhere('serial_number', 'like', "%{$search}%")))
            ->where('status', '!=', Asset::STATUS_RETIRED)
            ->when($branchIds !== [], fn ($q) => $q->whereIn('branch_id', $branchIds))
            ->orderBy('asset_code')
            ->limit($limit)
            ->get();
        // What is not already asked for or out on a request.
        $held = $this->held->handle($assets->pluck('id')->all());

        return $assets
            ->map(fn (Asset $asset) => [
                'id' => $asset->id,
                'available' => max(0, (int) $asset->quantity - ($held[$asset->id] ?? 0)),
                ...$asset->only(['asset_code', 'name', 'brand', 'model', 'serial_number', 'status', 'location', 'quantity', 'unit']),
                'category' => $asset->category?->name,
                'photo_id' => PhotoSlots::find($asset, 0)?->id,
            ])
            ->all();
    }
}
