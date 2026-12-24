<?php

namespace App\Modules\Change\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Problem\Actions\ProblemsToFix;
use App\Modules\Service\Actions\HolidaysBetween;
use Illuminate\Support\Carbon;

/**
 * What the change form is filled in with: ready-made changes (lang/th/change.php "templates"), the
 * problems to fix with the one that suits each, and the evening of the next working day.
 */
class ChangeFormHelp
{
    private const START_HOUR = 18;

    public function __construct(private ProblemsToFix $problems, private HolidaysBetween $holidays) {}

    /** @return array{templates: list<array<string, mixed>>, problems: list<array<string, mixed>>, startAt: string} */
    public function handle(User $user): array
    {
        $templates = __('change.templates');

        return [
            'templates' => collect($templates)->map(fn (array $template, string $key) => ['key' => $key, ...collect($template)->except('keywords')])->values()->all(),
            'problems' => array_map(fn (array $problem) => [
                ...collect($problem)->only(['ulid', 'problem_no', 'title', 'priority', 'owner_id']),
                'reason' => __('change.reason_of_problem', ['no' => $problem['problem_no'], 'title' => $problem['title'], 'cause' => $problem['root_cause'] ?? '-']),
                'template' => $this->suits($templates, "{$problem['root_cause']} {$problem['title']}"),
            ], $this->problems->handle($user)),
            'startAt' => $this->nextWorkingEvening()->format('Y-m-d\TH:i'),
        ];
    }

    /** The template with the most of its keywords in the text; the first when none has any. */
    private function suits(array $templates, string $text): string
    {
        return collect($templates)
            ->map(fn (array $template) => collect($template['keywords'])->filter(fn (string $word) => mb_stripos($text, $word) !== false)->count())
            ->sortDesc()->keys()->first();
    }

    private function nextWorkingEvening(): Carbon
    {
        $holidays = $this->holidays->handle(today(), today()->addDays(30));
        $day = today()->addDay();
        while (($day->isWeekend() || isset($holidays[$day->toDateString()])) && $day->lt(today()->addDays(30))) {
            $day->addDay();
        }

        return $day->setTime(self::START_HOUR, 0);
    }
}
