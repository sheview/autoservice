<?php

namespace App\Modules\Platform\Actions;

use App\Modules\Platform\CrossTenant\CompanyUsage;
use App\Modules\Platform\Support\BackupSettings;
use App\Modules\Tenancy\Models\Tenant;
use App\Modules\Tenancy\Support\Subscription;
use Carbon\CarbonImmutable;

/**
 * The platform's home page: how many customer companies there are and where they stand, how much
 * they use the system (CompanyUsage: counts only), the ones whose paid period ends soon or has ended
 * (to renew), and whether the backups work. The training company is listed but left out of the totals
 * and the chart: its work is made up.
 */
class PlatformDashboard
{
    /** Companies whose period ends within this many days are listed to renew. */
    public const WATCH_DAYS = 60;

    /** Companies listed, the busiest first. */
    public const COMPANIES = 10;

    public function __construct(private CompanyUsage $usage) {}

    /**
     * @param  bool  $withBackup  for who may open the backups page
     * @return array{counts: array<string, int>, usage: array<string, int>, trend: array<string, mixed>,
     *     companies: list<array<string, mixed>>, renewals: list<array<string, mixed>>, watch_days: int,
     *     backup: array{state: string, last_success_at: string|null}|null}
     */
    public function handle(bool $withBackup = false): array
    {
        $tenants = Tenant::query()->where('is_platform', false)->orderBy('name')->get();
        $usage = $this->usage->perCompany($tenants->modelKeys());
        $real = $tenants->where('is_sample', false)->modelKeys();

        $companies = $tenants->map(fn (Tenant $tenant) => [
            ...$tenant->only(['ulid', 'name', 'subdomain', 'status', 'is_sample']),
            'created_at' => $tenant->created_at?->toIso8601String(),
            'subscription' => Subscription::of($tenant),
            'usage' => $usage[$tenant->id],
        ]);

        $states = $companies->countBy(fn (array $company) => $company['subscription']['state']);
        $trend = $this->usage->monthly($real);
        $total = fn (string $key) => (int) collect($usage)->only($real)->sum($key);

        return [
            'counts' => [
                'total' => $companies->count(),
                'active' => (int) (($states[Subscription::ACTIVE] ?? 0) + ($states[Subscription::UNLIMITED] ?? 0)),
                'expiring' => (int) ($states[Subscription::EXPIRING] ?? 0),
                'grace' => (int) ($states[Subscription::GRACE] ?? 0),
                'locked' => (int) ($states[Subscription::LOCKED] ?? 0),
                'not_started' => (int) ($states[Subscription::NOT_STARTED] ?? 0),
                'suspended' => $companies->where('status', Tenant::STATUS_SUSPENDED)->count(),
            ],
            'usage' => [
                'users' => $total('users'),
                'open' => $total('open'),
                'breached' => $total('breached'),
                'opened_month' => $total('opened_month'),
                'opened_last_month' => $trend['opened'][CompanyUsage::MONTHS - 2],
            ],
            'trend' => $trend,
            'companies' => $companies
                ->sortBy([
                    fn (array $a, array $b) => $a['is_sample'] <=> $b['is_sample'],
                    fn (array $a, array $b) => $b['usage']['open'] <=> $a['usage']['open'],
                    fn (array $a, array $b) => $b['usage']['opened_month'] <=> $a['usage']['opened_month'],
                ])
                ->take(self::COMPANIES)->values()->all(),
            // Ending within WATCH_DAYS, or already ended: soonest (or longest gone) first.
            'renewals' => $companies
                ->filter(fn (array $company) => $company['subscription']['days_left'] !== null && $company['subscription']['days_left'] <= self::WATCH_DAYS)
                ->sortBy(fn (array $company) => $company['subscription']['days_left'])
                ->values()->all(),
            'watch_days' => self::WATCH_DAYS,
            'backup' => $withBackup ? $this->backup() : null,
        ];
    }

    /** @return array{state: 'ok'|'failing'|'late'|'never', last_success_at: string|null} */
    private function backup(): array
    {
        $status = BackupSettings::status();
        $success = $status['last_success_at'] !== null ? CarbonImmutable::parse($status['last_success_at']) : null;
        $failure = $status['last_failure_at'] !== null ? CarbonImmutable::parse($status['last_failure_at']) : null;

        return [
            'state' => match (true) {
                $failure !== null && ($success === null || $failure->gt($success)) => 'failing',
                $success === null => 'never',
                $success->lt(now()->subDays(BackupSettings::get()['alert_after_days'])) => 'late',
                default => 'ok',
            },
            'last_success_at' => $success?->toIso8601String(),
        ];
    }
}
