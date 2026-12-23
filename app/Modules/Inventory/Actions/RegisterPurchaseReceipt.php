<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Asset\Actions\RegisterPurchasedAsset;
use App\Modules\Document\Actions\SavePhotoSlot;
use App\Modules\Document\Support\PhotoSlots;
use App\Modules\Identity\Models\User;
use App\Modules\Inventory\Events\PurchaseStocked;
use App\Modules\Inventory\Models\Part;
use App\Modules\Inventory\Models\PartUnit;
use App\Modules\Inventory\Models\PurchaseReceipt;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Support\PartSerials;
use App\Modules\Inventory\Support\PurchaseWorkflow;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Puts a delivery into the system, filled in from the purchase request and the receipt (name,
 * unit, brand, model, serials, price, date):
 *
 *   asset  spare assets in the chosen category (Asset module, RegisterPurchasedAsset): one per serial
 *          in a category counted by serial, else one holding the quantity
 *   part   received into stock of an existing part (chosen, or of the same name and not of another
 *          brand or model than what came), or of a new part with the code given
 *          (or the next "PT-00001" code when none is given); a part followed by serial number
 *          gets one piece per serial of the receipt, which must then be one per unit received
 *
 * Photos of the goods go to every asset made, or to the part's empty photo slots (photos it already
 * has are kept). Serials given here replace those of the receipt.
 *
 * Once everything asked for is registered the request is "registered" and can be handed out.
 * All or nothing.
 */
class RegisterPurchaseReceipt
{
    public function __construct(
        private RegisterPurchasedAsset $registerAsset,
        private SavePart $savePart,
        private GeneratePartCode $generatePartCode,
        private RecordStockMovement $recordMovement,
        private ReceivePartUnits $receiveUnits,
        private LogPurchaseEvent $logEvent,
        private SavePhotoSlot $savePhoto,
    ) {}

    /**
     * @param  array{as: string, category_id?: int|null, location?: string|null, part_id?: int|null, part_code?: string|null,
     *     track_serial?: bool|null, serials?: list<string>|null, photos?: list<UploadedFile>|null}  $data  validated; track_serial for a new part (else its category's default, none)
     */
    public function handle(PurchaseReceipt $receipt, array $data, User $actor): PurchaseReceipt
    {
        return DB::transaction(function () use ($receipt, $data, $actor) {
            $receipt = PurchaseReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->registered_at !== null) {
                throw ValidationException::withMessages(['as' => __('inventory.purchase_requests.already_registered')]);
            }
            if (filled($data['serials'] ?? null)) {
                if (count($data['serials']) > $receipt->quantity) {
                    throw ValidationException::withMessages(['serials' => __('inventory.purchase_requests.serials_over', ['count' => $receipt->quantity])]);
                }
                $receipt->serials = array_values($data['serials']);
            }
            $photos = array_values($data['photos'] ?? []);
            $request = $receipt->purchaseRequest;
            $price = $receipt->unit_price ?? $request->unit_price;
            $note = __('inventory.purchase_requests.registered_from', ['no' => $request->pr_no, 'name' => $request->requested_by_name ?? '-']);

            $assets = [];
            if ($data['as'] === PurchaseReceipt::AS_ASSET) {
                $assets = $this->registerAsset->handle([
                    'category_id' => (int) $data['category_id'],
                    'name' => $request->item_name,
                    'brand' => $receipt->brand,
                    'model' => $receipt->model,
                    'quantity' => $receipt->quantity,
                    'unit' => $request->unit,
                    'location' => $data['location'] ?? null,
                    'purchased_at' => $receipt->received_at->toDateString(),
                    'purchase_price' => $price,
                    'notes' => $note,
                ], $receipt->serials, $actor, $photos);
                $receipt->fill(['registered_as' => PurchaseReceipt::AS_ASSET]);
            } else {
                // The part chosen; or, with no code typed, an active part of the same name; or a new one.
                $part = match (true) {
                    filled($data['part_id'] ?? null) => Part::query()->findOrFail($data['part_id']),
                    blank($data['part_code'] ?? null) => Part::query()->where('is_active', true)
                        ->whereRaw('lower(name) = ?', [mb_strtolower(trim($request->item_name))])->orderBy('id')->get()
                        ->first(fn (Part $part) => $this->sameOrUnknown($part->brand, $receipt->brand) && $this->sameOrUnknown($part->part_number, $receipt->model)),
                    default => null,
                } ?? $this->savePart->handle(null, [
                    'code' => filled($data['part_code'] ?? null) ? (string) $data['part_code'] : $this->generatePartCode->handle(),
                    'name' => $request->item_name,
                    'unit' => $request->unit,
                    'brand' => $receipt->brand,
                    'part_number' => $receipt->model,
                    'contract_id' => $request->contract_id,
                    'unit_cost' => $price,
                    'notes' => $note,
                    'track_serial' => $data['track_serial'] ?? null,
                ]);
                $details = ['unit_cost' => $price, 'reference' => $request->pr_no, 'note' => $note];
                if ($part->track_serial) {
                    // One piece per serial read off the goods: as many serials as units received.
                    PartSerials::check($part, $receipt->serials, $receipt->quantity);
                    $movement = $this->receiveUnits->handle($part, $receipt->serials, $actor, $details + [
                        'source' => PartUnit::SOURCE_PURCHASE,
                        'purchase_receipt_id' => $receipt->id,
                        'received_on' => $receipt->received_at->toDateString(),
                    ]);
                } else {
                    $movement = $this->recordMovement->handle($part, StockMovement::TYPE_RECEIVE, $receipt->quantity, $actor, $details);
                }
                $this->addPhotos($part, $photos);
                $receipt->fill(['registered_as' => PurchaseReceipt::AS_PART, 'part_id' => $part->id, 'stock_movement_id' => $movement->id]);
            }

            $receipt->fill(['registered_by_name' => $actor->name, 'registered_at' => now()])->save();
            foreach ($assets as $asset) {
                $receipt->assets()->create(['asset_id' => $asset['id'], 'quantity' => $asset['quantity']]);
            }

            $request = PurchaseRequest::query()->lockForUpdate()->findOrFail($request->id);
            $from = $request->status;
            $request->qty_registered += $receipt->quantity;
            $request->status = PurchaseWorkflow::progress($request);
            $request->save();
            $this->logEvent->handle($request, 'register', $from, $actor, __("inventory.purchase_requests.registered_as.{$receipt->registered_as}", [
                'qty' => $receipt->quantity, 'unit' => $request->unit,
            ]));

            activity()->performedOn($request)->causedBy($actor)->event('purchase_register')
                ->withProperties(['pr_no' => $request->pr_no, 'as' => $receipt->registered_as, 'qty' => $receipt->quantity])
                ->log(__('inventory.purchase_requests.log.register'));

            // It can be taken out now: whoever asked and the technician hear about it.
            PurchaseStocked::dispatch((int) $request->id, $request->pr_no, $request->item_name, (int) $receipt->quantity, $request->unit,
                $request->ticket_id, $request->requested_by === null ? null : (int) $request->requested_by, (int) $actor->id, route('inventory.purchase-requests.show', $request));

            return $receipt;
        });
    }

    /** @param  list<UploadedFile>  $photos */
    private function addPhotos(Part $part, array $photos): void
    {
        $empty = array_values(array_filter(range(0, PhotoSlots::COUNT - 1), fn (int $slot) => PhotoSlots::find($part, $slot) === null));
        foreach (array_slice($photos, 0, count($empty)) as $index => $photo) {
            $this->savePhoto->handle($part, $empty[$index], $photo);
        }
    }

    private function sameOrUnknown(?string $ours, ?string $came): bool
    {
        return blank($ours) || blank($came) || mb_strtolower(trim($ours)) === mb_strtolower(trim($came));
    }
}
