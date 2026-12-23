<?php

namespace App\Modules\Asset\Actions;

use App\Modules\Asset\Models\Asset;
use App\Modules\Asset\Models\AssetCategory;
use App\Modules\Asset\Models\AssetSerial;
use App\Modules\Document\Actions\SavePhotoSlot;
use App\Modules\Document\Support\PhotoSlots;
use App\Modules\Identity\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Registers what a purchase brought (Inventory module, a purchase receipt) as spare assets. In a
 * category counted by serial each device becomes an asset of its own (its code, label, holder and
 * history), so one serial is needed for every unit; otherwise one asset holds the quantity (with
 * any serials written down). A serial may be on one asset only.
 * Photos of the goods go to every asset made (many assets: the main photo only). All or nothing.
 */
class RegisterPurchasedAsset
{
    /** More assets than this at once get the main photo only, to keep the request short. */
    public const ALL_PHOTOS_UP_TO = 20;

    public function __construct(private CreateAsset $createAsset, private SavePhotoSlot $savePhoto) {}

    /**
     * @param  array{category_id: int, name: string, brand?: string|null, model?: string|null, quantity: int, unit?: string|null,
     *     location?: string|null, purchased_at?: string|null, purchase_price?: int|null, notes?: string|null}  $data  price in satang
     * @param  list<string>  $serials
     * @param  list<UploadedFile>  $photos  the first is the main photo
     * @return list<array{id: int, ulid: string, asset_code: string, quantity: int}> the assets made
     */
    public function handle(array $data, array $serials, User $actor, array $photos = []): array
    {
        $category = AssetCategory::query()->find($data['category_id']);
        if ($category === null) {
            throw ValidationException::withMessages(['category_id' => __('validation.exists', ['attribute' => __('asset.columns.category')])]);
        }
        if ($category->requires_serial && count($serials) !== $data['quantity']) {
            throw ValidationException::withMessages(['category_id' => __('asset.assets.purchase_serials_needed', [
                'category' => $category->name, 'count' => $data['quantity'],
            ])]);
        }

        $taken = AssetSerial::query()->with('asset:id,asset_code')
            ->whereIn(DB::raw('lower(serial_number)'), array_map(mb_strtolower(...), $serials))->first();
        if ($taken !== null) {
            throw ValidationException::withMessages(['serials' => __('asset.assets.serial_taken', [
                'serial' => $taken->serial_number, 'code' => $taken->asset?->asset_code ?? '-',
            ])]);
        }

        // One device per serial, or one asset holding the lot.
        $units = $category->requires_serial
            ? array_map(fn (string $serial) => [[...$data, 'quantity' => 1], [$serial]], $serials)
            : [[$data, $serials]];

        $photos = array_slice($photos, 0, count($units) > self::ALL_PHOTOS_UP_TO ? 1 : PhotoSlots::COUNT);

        return DB::transaction(fn () => array_map(function (array $unit) use ($actor, $photos) {
            [$fields, $unitSerials] = $unit;
            $asset = $this->createAsset->handle([...$fields, 'status' => Asset::STATUS_SPARE], $unitSerials, [], null, $actor);
            foreach ($photos as $slot => $photo) {
                $this->savePhoto->handle($asset, $slot, $photo, keepFile: true);
            }

            return [...$asset->only(['id', 'ulid', 'asset_code']), 'quantity' => (int) $asset->quantity];
        }, $units));
    }
}
