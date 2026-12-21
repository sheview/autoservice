<?php

namespace App\Modules\Service\Actions;

use App\Modules\Service\Models\Ticket;
use Illuminate\Support\Facades\DB;

/**
 * What a device not in the system usually is, offered under the ticket form's device fields as
 * buttons to tap instead of typing (QuickPicks.vue): the tenant's most used names and brands
 * first, then the common ones (lang service.device_picks) the company has not used yet; models
 * by brand, so the form offers those of the brand picked.
 */
class DeviceSuggestions
{
    public const PICKS = 12;

    /** Brand/model pairs sent for the form to filter by the brand picked. */
    public const MODEL_PAIRS = 200;

    /** Typed for "none yet / not known": not a name to offer. */
    public const UNKNOWN = '-';

    /**
     * @return array{names: list<string>, brands: list<string>, models: list<array{brand: string, model: string}>}
     */
    public function handle(): array
    {
        return [
            'names' => $this->withCommon($this->mostUsed('device_name'), __('service.device_picks.names')),
            'brands' => $this->withCommon($this->mostUsed('device_brand'), __('service.device_picks.brands')),
            'models' => Ticket::query()
                ->whereNotNull('device_brand')
                ->whereNotNull('device_model')
                ->whereNotIn('device_model', ['', self::UNKNOWN])
                ->groupBy('device_brand', 'device_model')
                ->orderByDesc(DB::raw('count(*)'))
                ->orderBy('device_model')
                ->limit(self::MODEL_PAIRS)
                ->get(['device_brand as brand', 'device_model as model'])
                ->map(fn ($row) => ['brand' => (string) $row->brand, 'model' => (string) $row->model])
                ->all(),
        ];
    }

    /** @return list<string> */
    private function mostUsed(string $column): array
    {
        return Ticket::query()
            ->whereNotNull($column)
            ->whereNotIn($column, ['', self::UNKNOWN])
            ->groupBy($column)
            ->orderByDesc(DB::raw('count(*)'))
            ->orderBy($column)
            ->limit(self::PICKS)
            ->pluck($column)
            ->all();
    }

    /**
     * Case-insensitive, like the collation: "printer" used already hides the common "Printer".
     *
     * @param  list<string>  $used
     * @param  mixed  $common  the lang list
     * @return list<string>
     */
    private function withCommon(array $used, mixed $common): array
    {
        $seen = array_map('mb_strtolower', $used);
        $rest = array_filter((array) $common, fn (string $name) => ! in_array(mb_strtolower($name), $seen, true));

        return array_slice([...$used, ...array_values($rest)], 0, self::PICKS);
    }
}
