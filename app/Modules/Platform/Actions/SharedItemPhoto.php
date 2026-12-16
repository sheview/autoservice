<?php

namespace App\Modules\Platform\Actions;

use App\Modules\Asset\Models\Asset;
use App\Modules\Asset\Models\CheckoutItem;
use App\Modules\Inventory\Models\Part;
use Spatie\MediaLibrary\HasMedia;

/**
 * The item of the current company whose photo another company of the checkout group may see:
 * only what SharedAssetSearch / SharedPartSearch would list to them. Called inside the owner
 * company through ShareGateway.
 */
class SharedItemPhoto
{
    /**
     * @param  string  $type  CheckoutItem::TYPE_ASSET or TYPE_PART
     * @param  list<int>  $branchIds  assets only of these branches; empty = all
     */
    public function handle(string $type, int $id, array $branchIds = []): ?HasMedia
    {
        if ($type === CheckoutItem::TYPE_ASSET) {
            return Asset::query()
                ->where('status', '!=', Asset::STATUS_RETIRED)
                ->when($branchIds !== [], fn ($q) => $q->whereIn('branch_id', $branchIds))
                ->find($id);
        }

        return Part::query()->where('is_active', true)->find($id);
    }
}
