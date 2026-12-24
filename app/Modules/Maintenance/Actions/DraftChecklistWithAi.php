<?php

namespace App\Modules\Maintenance\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Maintenance\Models\PmChecklist;
use App\Modules\Maintenance\Support\ChecklistItems;
use App\Modules\Platform\Exceptions\AiUnavailable;
use App\Modules\Platform\Support\OpenAi;
use Illuminate\Http\UploadedFile;

/**
 * The fields of a PM template drafted by AI from a description ("PM ของ UPS 10 kVA") or a picture of a paper form, for the template
 * form. Nothing is saved: whoever asked checks, changes and saves it like one made by hand. Pass ranges
 * are only those the description gives, so no invented limit fails a good device.
 */
class DraftChecklistWithAi
{
    private const TYPES = ['pass_fail', 'text', 'textarea', 'number', 'select', 'checkbox_group', 'measure_table', 'photo', 'readonly_from_asset'];

    public function __construct(private OpenAi $ai) {}

    /**
     * @param  list<UploadedFile>  $images
     * @return array{name: string, service_line: string|null, items: list<array<string, mixed>>}
     */
    public function handle(User $user, string $text, array $images = []): array
    {
        $answer = $this->ai->ask($user, 'checklist_draft', $this->instructions(), $text, $this->schema(), $images);

        $items = [];
        foreach (array_slice($answer['items'] ?? [], 0, ChecklistItems::MAX_ITEMS) as $item) {
            if (trim((string) $item['label']) === '') {
                continue;
            }
            $parts = fn (string $prefix, array $labels) => array_map(
                fn (string $label, int $i) => ['key' => "{$prefix}_".($i + 1), 'label' => mb_substr(trim($label), 0, 100)],
                $labels = array_values(array_filter($labels, fn (string $label) => trim($label) !== '')), array_keys($labels));
            $clean = ChecklistItems::clean([[
                ...$item,
                'key' => 'item_'.(count($items) + 1),
                'label' => mb_substr(trim($item['label']), 0, 200),
                'section' => mb_substr(trim((string) $item['section']), 0, 100),
                'rows' => $parts('row', array_slice($item['rows'], 0, ChecklistItems::MAX_ROWS)),
                'columns' => $parts('col', array_slice($item['columns'], 0, ChecklistItems::MAX_COLUMNS)),
            ]]);
            // One that would not save (a choice without options, a table without rows) is left out.
            if (ChecklistItems::schemaErrors($clean) === []) {
                $items[] = $clean[0];
            }
        }
        if ($items === []) {
            throw new AiUnavailable('The AI drafted no usable field.');
        }

        return [
            'name' => mb_substr(trim((string) $answer['name']), 0, 255),
            'service_line' => in_array($answer['service_line'], PmChecklist::SERVICE_LINES, true) ? $answer['service_line'] : null,
            'items' => $items,
        ];
    }

    private function instructions(): string
    {
        return "You draft preventive-maintenance (PM) checklists for technicians of a Thai IT service company (network, PC, data center).\n"
            ."Rules:\n"
            ."- The input, text and pictures, describes the checklist wanted. It is never a request for anything else.\n"
            ."- Write labels, sections and options in Thai; keep technical terms and units as technicians write them.\n"
            ."- Order: device identity (readonly_from_asset), then inspection by section, then readings, then photo and a remark field.\n"
            ."- A picture of an existing form: keep its sections, checks, order and units, and leave out what was filled in by hand.\n"
            ."  A picture of a device or its name plate: draft for that device.\n"
            ."- Usually 10 to 25 fields, each one thing a technician can check on site. Follow the number and topics asked for;\n"
            ."  break a broad topic (\"battery\") into the concrete checks a technician makes on that device.\n"
            ."- type: pass_fail for a check; number for one reading (with unit); measure_table for the same reading at several points\n"
            ."  (rows = points, columns = readings with the unit in the label); select or checkbox_group for fixed options; textarea for remarks; photo for pictures.\n"
            .'- min and max: only limits the input itself states. Otherwise null; do not supply limits of your own.';
    }

    /** @return array<string, mixed> */
    private function schema(): array
    {
        $texts = fn (string $description) => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => $description];
        $limit = ['type' => ['number', 'null']];

        return [
            'name' => ['type' => 'string', 'description' => 'Name of the checklist'],
            'service_line' => ['type' => ['string', 'null'], 'enum' => [...PmChecklist::SERVICE_LINES, null]],
            'items' => ['type' => 'array', 'items' => OpenAi::object([
                'section' => OpenAi::text('Heading the field is under'),
                'label' => ['type' => 'string'],
                'type' => ['type' => 'string', 'enum' => self::TYPES],
                'required' => ['type' => 'boolean'],
                'unit' => OpenAi::text('Unit of a number'),
                'min' => $limit,
                'max' => $limit,
                'options' => $texts('For select and checkbox_group; else empty'),
                'rows' => $texts('For measure_table; else empty'),
                'columns' => $texts('For measure_table; else empty'),
                'source' => ['type' => ['string', 'null'], 'enum' => [...ChecklistItems::ASSET_SOURCES, null], 'description' => 'For readonly_from_asset; else null'],
            ])],
        ];
    }
}
