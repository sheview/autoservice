<?php

namespace App\Modules\Inventory\Actions;

use App\Modules\Asset\Actions\AssetSuggestions;
use App\Modules\Inventory\Models\Part;
use App\Modules\Inventory\Models\PurchaseReceipt;
use App\Modules\Inventory\Models\PurchaseRequest;
use App\Modules\Platform\Support\Modules;

/**
 * What the receiving form of a purchase request starts with, so the buyer only corrects what came
 * differently: brand and model, what it goes into stock as, and the part it adds to. In order: the
 * last delivery of the same request, the part of the same name, then what the request's own text
 * says ("ssd samsung 480 GB" = Samsung, 480 GB) and what an earlier purchase of that name became.
 */
class PurchaseReceiptDefaults
{
    private const MAX = 100;

    /** Words that say what kind of thing it is: the word after one is usually the brand. */
    private const KINDS = 'ssd|hdd|ram|harddisk|hard disk|notebook|laptop|pc|monitor|printer|switch|router|firewall|server|nas|ups|access point|mouse|keyboard|scanner|projector|camera|cctv|adapter|battery|toner';

    /** Words that follow a kind and are not a brand. */
    private const NOT_BRANDS = ['internal', 'external', 'portable', 'wireless', 'gaming', 'managed', 'unmanaged', 'gigabit', 'laser', 'inkjet', 'sata', 'nvme', 'usb', 'ddr', 'ecc', 'poe', 'mini', 'rack', 'tower', 'desktop', 'optical', 'for', 'with', 'and', 'size', 'type', 'color', 'module', 'charger', 'cable', 'server', 'notebook', 'laptop'];

    public function __construct(private Modules $modules) {}

    /**
     * @return array{brand: string|null, model: string|null, item_kind: string|null, asset_category_id: int|null, part_id: int|null}
     */
    public function handle(PurchaseRequest $request): array
    {
        [$brand, $model] = $this->fromText($request);

        $part = Part::query()->where('is_active', true)
            ->whereRaw('lower(name) = ?', [mb_strtolower(trim($request->item_name))])->orderBy('id')->get()
            ->first(fn (Part $part) => $brand === null || blank($part->brand) || mb_strtolower($part->brand) === mb_strtolower($brand));
        $before = PurchaseRequest::query()->whereKeyNot($request->id)->whereNotNull('item_kind')
            ->whereRaw('lower(item_name) = ?', [mb_strtolower(trim($request->item_name))])->latest('id')->first();

        $kind = $request->item_kind ?? ($part ? PurchaseRequest::KIND_PART : $before?->item_kind);
        if ($part !== null && $kind === PurchaseRequest::KIND_PART) {
            $model = filled($part->part_number) ? $part->part_number : ($brand === null ? null : $model);
            $brand = filled($part->brand) ? $part->brand : $brand;
        }

        /** @var PurchaseReceipt|null $last */
        $last = $request->receipts()->reorder()->latest('id')->first();
        if ($last !== null) {
            [$brand, $model] = [$last->brand, $last->model];
        }

        return [
            'brand' => $brand,
            'model' => $model,
            'item_kind' => $kind,
            'asset_category_id' => $kind === PurchaseRequest::KIND_ASSET ? ($request->asset_category_id ?? $before?->asset_category_id) : null,
            'part_id' => $kind === PurchaseRequest::KIND_PART ? ($last?->part_id ?? $part?->id) : null,
        ];
    }

    /**
     * Brand and model as the item name, else the details, say them: a brand the company already
     * uses (or a common one), else the word after the kind of thing; the model is what follows.
     * No brand found: the first line of the details stands as the model.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function fromText(PurchaseRequest $request): array
    {
        $details = preg_split('/\R/u', (string) $request->description) ?: [];
        // The line the asking company's ticket was written on (SharedPurchases) is not about the goods.
        $jobLine = mb_substr(__('platform.shares.for_ticket'), 0, mb_strpos(__('platform.shares.for_ticket'), ':') ?: 0);
        $details = array_values(array_filter(array_map('trim', $details),
            fn (string $line) => $line !== '' && ($jobLine === '' || ! str_starts_with($line, $jobLine))));
        $lines = [trim($request->item_name), ...$details];

        $known = $this->knownBrands();
        $patterns = [];
        if ($known !== []) {
            $patterns[] = '/(?<![\p{L}\p{N}])('.implode('|', array_map(fn (string $brand) => preg_quote($brand, '/'), $known)).')(?![\p{L}\p{N}])[\s:,-]*(.*)$/iu';
        }
        $patterns[] = '/(?<![\p{L}\p{N}])(?:'.self::KINDS.')\s+(?!(?:'.implode('|', self::NOT_BRANDS).')\b)([a-z]{3,})(?![\p{L}\p{N}])[\s:,-]*(.*)$/iu';

        foreach ($patterns as $pattern) {
            $brand = $model = null;
            foreach ($lines as $line) {
                if (preg_match($pattern, $line, $found) && ($brand === null || mb_strtolower($found[1]) === mb_strtolower($brand))) {
                    $brand ??= $found[1];
                    $model ??= $this->clean($found[2]);
                }
            }
            if ($brand !== null) {
                // As the company writes it, when it does.
                $written = collect($known)->first(fn (string $name) => mb_strtolower($name) === mb_strtolower($brand));

                return [$this->clean($written ?? $brand), $model];
            }
        }

        return [null, $this->clean($details[0] ?? '')];
    }

    /** @return list<string> longest first, so "TP-Link Omada" wins over "TP-Link" */
    private function knownBrands(): array
    {
        return collect(Part::query()->whereNotNull('brand')->distinct()->pluck('brand')->all())
            ->merge($this->modules->enabled('asset') ? array_column(app(AssetSuggestions::class)->handle()['brands'], 'name') : [])
            ->merge((array) __('service.device_picks.brands'))
            ->map(fn ($brand) => trim((string) $brand))
            ->filter(fn (string $brand) => mb_strlen($brand) >= 2)
            ->unique(fn (string $brand) => mb_strtolower($brand))
            ->sortByDesc(fn (string $brand) => mb_strlen($brand))
            ->values()->all();
    }

    private function clean(string $text): ?string
    {
        $text = trim(mb_substr(trim($text), 0, self::MAX));

        return $text === '' ? null : $text;
    }
}
