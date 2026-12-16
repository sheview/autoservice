<?php

namespace App\Modules\Service\Support;

/**
 * A ticket's priority, and so its SLA, comes from its title (config/sla.php title_priorities):
 * nobody picks it on the form. A title not on the list ("other", typed by hand) gets title_default.
 */
class TitlePriority
{
    public static function of(?string $title): string
    {
        return self::map()[trim((string) $title)] ?? self::default();
    }

    public static function default(): string
    {
        return config('sla.title_default', 'medium');
    }

    /**
     * Every listed title with its priority, for the forms to show what a title will get.
     *
     * @return array<string, string> title => priority
     */
    public static function map(): array
    {
        $map = [];
        foreach (config('sla.title_priorities', []) as $priority => $titles) {
            foreach ($titles as $title) {
                $map[$title] = $priority;
            }
        }

        return $map;
    }
}
