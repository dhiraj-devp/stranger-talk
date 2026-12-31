<?php

namespace App\Services;

use App\Models\AnalyticsEvent;
use App\Models\DailyMetric;
use App\Models\MatchEvent;
use App\Models\Report;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\VideoMatch;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AdminMetrics
{
    public const DASHBOARD_CACHE_KEY = 'admin.dashboard';

    public function forgetDashboardCache(): void
    {
        Cache::forget(self::DASHBOARD_CACHE_KEY);
    }

    /**
     * Primary dashboard metrics cached briefly to keep admin loads light.
     *
     * @return array<string, mixed>
     */
    public function dashboardStats(): array
    {
        return Cache::remember(self::DASHBOARD_CACHE_KEY, 60, fn () => $this->computeDashboardStats());
    }

    /**
     * @return array<string, mixed>
     */
    private function computeDashboardStats(): array
    {
        $now = now();
        $todayStart = $now->copy()->startOfDay();
        $weekStart = $now->copy()->subDays(6)->startOfDay();
        $prevWeekStart = $now->copy()->subDays(13)->startOfDay();
        $prevWeekEnd = $now->copy()->subDays(7)->endOfDay();

        $totalUsers = User::query()->count();
        $newUsersToday = User::query()->where('created_at', '>=', $todayStart)->count();
        $newUsers7d = User::query()->where('created_at', '>=', $weekStart)->count();
        $newUsersPrev7d = User::query()->whereBetween('created_at', [$prevWeekStart, $prevWeekEnd])->count();

        $online = User::query()->where('last_seen_at', '>=', $now->copy()->subMinutes(2))->count();
        $searching = User::query()->where('status', User::SEARCHING)->count();
        $activeBans = User::query()->where('status', User::BANNED)->count();

        $activeCalls = VideoMatch::query()->whereIn('status', [VideoMatch::CONNECTING, VideoMatch::CONNECTED])->count();
        $callsToday = VideoMatch::query()->where('created_at', '>=', $todayStart)->count();
        $callsYesterday = VideoMatch::query()->whereBetween('created_at', [
            $now->copy()->subDay()->startOfDay(),
            $now->copy()->subDay()->endOfDay(),
        ])->count();

        $staleThreshold = $now->copy()->subMinutes(5);
        $staleMatches = VideoMatch::query()
            ->whereIn('status', [VideoMatch::WAITING, VideoMatch::CONNECTING])
            ->where('updated_at', '<', $staleThreshold)
            ->count();

        $eventTotals = MatchEvent::query()
            ->whereNotNull('match_id')
            ->whereIn('type', [MatchEvent::CONNECTED, MatchEvent::FAILED])
            ->selectRaw('type, count(distinct match_id) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $successful = (int) ($eventTotals[MatchEvent::CONNECTED] ?? 0);
        $failed = (int) ($eventTotals[MatchEvent::FAILED] ?? 0);
        $attempts = $successful + $failed;
        $connectRate = $attempts > 0 ? (int) round(($successful / $attempts) * 100) : null;

        $samples = VideoMatch::query()
            ->whereNotNull('connected_at')
            ->whereNotNull('ended_at')
            ->latest('id')
            ->limit(100)
            ->get(['created_at', 'connected_at', 'ended_at']);

        $avgSeconds = $samples->isEmpty()
            ? 0
            : (int) round($samples->avg(fn (VideoMatch $m) => $m->connected_at->diffInSeconds($m->ended_at, true)));

        $pendingReports = Report::query()->where('status', Report::PENDING)->count();
        $pendingUnderage = Report::query()
            ->where('status', Report::PENDING)
            ->where('reason', 'underage')
            ->count();
        $needsReview = Report::query()
            ->select('reported_user_id')
            ->where('status', Report::PENDING)
            ->where('created_at', '>=', $now->copy()->subDay())
            ->groupBy('reported_user_id')
            ->havingRaw('count(*) >= 3')
            ->count();

        $dau = AnalyticsEvent::query()
            ->whereNotNull('user_id')
            ->where('created_at', '>=', $now->copy()->subDay())
            ->distinct()
            ->count('user_id');

        $mau = AnalyticsEvent::query()
            ->whereNotNull('user_id')
            ->where('created_at', '>=', $now->copy()->subDays(30))
            ->distinct()
            ->count('user_id');

        $registrations30d = AnalyticsEvent::query()
            ->whereIn('name', ['signup_completed', 'registration'])
            ->where('created_at', '>=', $now->copy()->subDays(30))
            ->count();

        $pendingJobs = 0;
        try {
            if (Schema::hasTable('jobs')) {
                $pendingJobs = DB::table('jobs')->count();
            }
        } catch (\Throwable) {
            $pendingJobs = 0;
        }

        $analyticsCount = AnalyticsEvent::query()->count();

        return [
            'users' => $totalUsers,
            'new_users_today' => $newUsersToday,
            'new_users_7d' => $newUsers7d,
            'new_users_prev_7d' => $newUsersPrev7d,
            'online' => $online,
            'searching' => $searching,
            'active_calls' => $activeCalls,
            'calls_today' => $callsToday,
            'calls_yesterday' => $callsYesterday,
            'stale_matches' => $staleMatches,
            'successful' => $successful,
            'failed' => $failed,
            'connect_rate' => $connectRate,
            'avg_seconds' => $avgSeconds,
            'pending_reports' => $pendingReports,
            'pending_underage' => $pendingUnderage,
            'needs_review' => $needsReview,
            'active_bans' => $activeBans,
            'dau' => $dau,
            'mau' => $mau,
            'registrations' => $registrations30d,
            'pending_jobs' => $pendingJobs,
            'analytics_total' => $analyticsCount,
        ];
    }

    /**
     * Growth series for the last N days from daily_metrics (visits + registrations from users).
     *
     * @return Collection<int, array{label: string, visits: int, signups: int}>
     */
    public function growthTrend(int $days = 7): Collection
    {
        $start = now()->subDays($days - 1)->startOfDay();
        $end = now()->endOfDay();

        $visits = collect();
        try {
            $visits = DailyMetric::query()
                ->where('metric', 'visits')
                ->where('dimension', '')
                ->whereDate('date', '>=', $start->toDateString())
                ->get()
                ->keyBy(fn (DailyMetric $row) => $row->date->toDateString());
        } catch (\Throwable) {
            $visits = collect();
        }

        $dayExpr = DB::connection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m-%d', created_at)"
            : 'DATE(created_at)';

        $signups = User::query()
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw("{$dayExpr} as d, count(*) as total")
            ->groupByRaw($dayExpr)
            ->pluck('total', 'd');

        return collect(range($days - 1, 0))->map(function (int $daysAgo) use ($visits, $signups) {
            $date = now()->subDays($daysAgo)->toDateString();

            return [
                'label' => $date,
                'visits' => (int) ($visits[$date]->value ?? 0),
                'signups' => (int) ($signups[$date] ?? 0),
            ];
        });
    }

    /**
     * Dynamic, read-only alert center built from live operational checks (no new DB table).
     *
     * @param  array<string, mixed>  $health
     * @param  array<string, mixed>  $stats
     * @return array<int, array{severity: string, title: string, detail: string, action_label: string, action_url: string}>
     */
    public function alerts(array $health, array $stats): array
    {
        $alerts = [];

        if (($health['database'] ?? '') === 'unavailable') {
            $alerts[] = [
                'severity' => 'critical',
                'title' => 'Database check failed',
                'detail' => 'Primary database ping did not succeed.',
                'action_label' => 'System health',
                'action_url' => route('admin.health'),
            ];
        }

        if (($health['queue'] ?? '') === 'unavailable') {
            $alerts[] = [
                'severity' => 'critical',
                'title' => 'Jobs table unavailable',
                'detail' => 'Queue storage could not be reached.',
                'action_label' => 'System health',
                'action_url' => route('admin.health'),
            ];
        }

        try {
            $site = SiteSetting::current();
            if ($site->robots_disallow_all) {
                $alerts[] = [
                    'severity' => 'critical',
                    'title' => 'Site-wide crawler block enabled',
                    'detail' => 'robots.txt currently disallows all indexing.',
                    'action_label' => 'SEO settings',
                    'action_url' => route('admin.seo.edit'),
                ];
            }
            if (app()->environment('production') && ! $site->ga_measurement_id && ! $site->gtm_id) {
                $alerts[] = [
                    'severity' => 'info',
                    'title' => 'GA4 / GTM not configured',
                    'detail' => 'Only server-side analytics are active in production.',
                    'action_label' => 'SEO settings',
                    'action_url' => route('admin.seo.edit'),
                ];
            }
        } catch (\Throwable) {
        }

        $underage = (int) ($stats['pending_underage'] ?? 0);
        if ($underage > 0) {
            $alerts[] = [
                'severity' => 'critical',
                'title' => "{$underage} pending underage ".($underage === 1 ? 'report' : 'reports'),
                'detail' => 'Review immediately under 18+ safety policy.',
                'action_label' => 'Review reports',
                'action_url' => route('admin.reports', ['status' => 'pending', 'reason' => 'underage']),
            ];
        }

        $needsReview = (int) ($stats['needs_review'] ?? 0);
        if ($needsReview > 0) {
            $alerts[] = [
                'severity' => 'warn',
                'title' => "{$needsReview} ".($needsReview === 1 ? 'account needs' : 'accounts need').' urgent review',
                'detail' => '3+ pending reports received in the last 24 hours.',
                'action_label' => 'Open queue',
                'action_url' => route('admin.reports', ['status' => 'pending']),
            ];
        } elseif ((int) ($stats['pending_reports'] ?? 0) > 0) {
            $pending = (int) $stats['pending_reports'];
            $alerts[] = [
                'severity' => 'warn',
                'title' => "{$pending} pending ".($pending === 1 ? 'report' : 'reports'),
                'detail' => 'Awaiting moderator triage.',
                'action_label' => 'Open queue',
                'action_url' => route('admin.reports', ['status' => 'pending']),
            ];
        }

        $attempts = (int) ($stats['successful'] ?? 0) + (int) ($stats['failed'] ?? 0);
        $connectRate = $stats['connect_rate'] ?? null;
        if ($attempts >= 5 && $connectRate !== null && $connectRate < 70) {
            $alerts[] = [
                'severity' => 'critical',
                'title' => "Low connect rate ({$connectRate}%)",
                'detail' => ($stats['failed'] ?? 0).' failed out of '.$attempts.' recorded connection attempts.',
                'action_label' => 'Diagnostics',
                'action_url' => route('admin.analytics', ['section' => 'calls']),
            ];
        }

        $stale = (int) ($stats['stale_matches'] ?? 0);
        if ($stale > 0) {
            $alerts[] = [
                'severity' => 'warn',
                'title' => "{$stale} stale ".($stale === 1 ? 'match' : 'matches').' open > 5m',
                'detail' => 'Waiting or connecting rows have not updated recently.',
                'action_label' => 'Live ops',
                'action_url' => route('admin.live'),
            ];
        }

        $jobs = (int) ($stats['pending_jobs'] ?? 0);
        if ($jobs > 100) {
            $hasZeroEvents = (int) ($stats['analytics_total'] ?? 0) === 0;
            $alerts[] = [
                'severity' => 'warn',
                'title' => number_format($jobs).' pending queue jobs',
                'detail' => $hasZeroEvents
                    ? 'analytics_events is empty — use the safe backfill command rather than queue:work.'
                    : 'Backlog detected in the database queue table.',
                'action_label' => 'System health',
                'action_url' => route('admin.health'),
            ];
        }

        if (($health['reverb'] ?? '') === 'not_configured') {
            $alerts[] = [
                'severity' => 'info',
                'title' => 'Using HTTP polling for signaling',
                'detail' => 'Reverb is not configured; calls operate via polling fallback.',
                'action_label' => 'Health details',
                'action_url' => route('admin.health'),
            ];
        }

        return $alerts;
    }

    /**
     * Detailed matching performance and failure diagnostics for a date window.
     *
     * @return array<string, mixed>
     */
    public function matchingDiagnostics(Carbon $from, Carbon $to): array
    {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();

        $statuses = VideoMatch::query()
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $endReasons = VideoMatch::query()
            ->whereBetween('created_at', [$start, $end])
            ->whereNotNull('end_reason')
            ->selectRaw('end_reason, count(*) as total')
            ->groupBy('end_reason')
            ->pluck('total', 'end_reason');

        $events = MatchEvent::query()
            ->whereNotNull('match_id')
            ->whereBetween('created_at', [$start, $end])
            ->selectRaw('type, count(distinct match_id) as total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $searches = AnalyticsEvent::query()
            ->where('name', 'search_started')
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $queueLeft = AnalyticsEvent::query()
            ->where('name', 'queue_left')
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $connected = (int) ($events[MatchEvent::CONNECTED] ?? 0);
        $failed = (int) ($events[MatchEvent::FAILED] ?? 0);
        $timeouts = (int) ($events[MatchEvent::TIMEOUT] ?? 0);
        $disconnects = (int) ($events[MatchEvent::DISCONNECT] ?? 0);
        $attempts = $connected + $failed;

        $samples = VideoMatch::query()
            ->whereBetween('created_at', [$start, $end])
            ->whereNotNull('connected_at')
            ->select(['created_at', 'connected_at', 'ended_at'])
            ->latest('id')
            ->limit(200)
            ->get();

        $withDuration = $samples->filter(fn (VideoMatch $m) => $m->ended_at !== null);
        $avgCallSeconds = $withDuration->isEmpty()
            ? 0
            : (int) round($withDuration->avg(fn (VideoMatch $m) => $m->connected_at->diffInSeconds($m->ended_at, true)));

        $avgConnectSeconds = $samples->isEmpty()
            ? 0
            : (int) round($samples->avg(fn (VideoMatch $m) => $m->created_at->diffInSeconds($m->connected_at, true)));

        $totalMatches = (int) $statuses->sum();
        $staleOpen = VideoMatch::query()
            ->whereIn('status', [VideoMatch::WAITING, VideoMatch::CONNECTING])
            ->where('updated_at', '<', now()->subMinutes(5))
            ->count();

        return [
            'total_matches' => $totalMatches,
            'connected' => $connected,
            'failed' => $failed,
            'timeouts' => $timeouts,
            'disconnects' => $disconnects,
            'attempts' => $attempts,
            'connect_rate' => $attempts > 0 ? round(($connected / $attempts) * 100, 1) : null,
            'fail_rate' => $attempts > 0 ? round(($failed / $attempts) * 100, 1) : null,
            'searches' => $searches,
            'queue_left' => $queueLeft,
            'abandon_rate' => $searches > 0 ? round(($queueLeft / $searches) * 100, 1) : null,
            'avg_call_seconds' => $avgCallSeconds,
            'avg_connect_seconds' => $avgConnectSeconds,
            'stale_open' => $staleOpen,
            'statuses' => collect(['waiting', 'connecting', 'connected', 'ended', 'failed', 'expired'])
                ->map(fn (string $s) => ['label' => $s, 'value' => (int) ($statuses[$s] ?? 0)])
                ->all(),
            'end_reasons' => collect(['end', 'next', 'disconnect'])
                ->map(fn (string $r) => ['label' => $r, 'value' => (int) ($endReasons[$r] ?? 0)])
                ->all(),
            'events' => [
                ['label' => 'match_created', 'value' => (int) ($events[MatchEvent::CREATED] ?? 0)],
                ['label' => 'match_accepted', 'value' => (int) ($events[MatchEvent::ACCEPTED] ?? 0)],
                ['label' => 'connection_started', 'value' => (int) ($events[MatchEvent::STARTED] ?? 0)],
                ['label' => 'connection_connected', 'value' => $connected],
                ['label' => 'connection_failed', 'value' => $failed],
                ['label' => 'timeout', 'value' => $timeouts],
                ['label' => 'disconnect', 'value' => $disconnects],
                ['label' => 'next_clicked', 'value' => (int) ($events[MatchEvent::NEXT] ?? 0)],
                ['label' => 'call_ended', 'value' => (int) ($events[MatchEvent::ENDED] ?? 0)],
            ],
        ];
    }

    /**
     * Signed-in first-session (same-day signup) vs returning active users in the range.
     *
     * @return array{first_session: int, returning: int, total: int, returning_rate: float|null}
     */
    public function firstVsReturning(Carbon $from, Carbon $to): array
    {
        $start = $from->copy()->startOfDay();
        $end = $to->copy()->endOfDay();

        $activeIds = AnalyticsEvent::query()
            ->whereNotNull('user_id')
            ->whereBetween('created_at', [$start, $end])
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($activeIds === []) {
            return ['first_session' => 0, 'returning' => 0, 'total' => 0, 'returning_rate' => null];
        }

        $firstSession = User::query()
            ->whereIn('id', $activeIds)
            ->whereBetween('created_at', [$start, $end])
            ->count();

        $total = count($activeIds);
        $returning = max(0, $total - $firstSession);

        return [
            'first_session' => $firstSession,
            'returning' => $returning,
            'total' => $total,
            'returning_rate' => $total > 0 ? round(($returning / $total) * 100, 1) : null,
        ];
    }

    /**
     * D1, D7, D30 retention summary aggregated from daily_metrics.
     *
     * @param  Collection<int, DailyMetric>  $rows
     * @return array{summary: array<string, array{retained: int, cohort: int, rate: float|null}>, daily: array<int, array<string, mixed>>}
     */
    public function retentionSummary(Collection $rows): array
    {
        $summary = [];
        foreach ([1, 7, 30] as $day) {
            $retained = (int) $rows->where('metric', 'retention_d'.$day)->sum('value');
            $cohort = (int) $rows->where('metric', 'retention_cohort_d'.$day)->sum('value');
            $summary['d'.$day] = [
                'retained' => $retained,
                'cohort' => $cohort,
                'rate' => $cohort > 0 ? round(($retained / $cohort) * 100, 1) : null,
            ];
        }

        $byDate = $rows->whereIn('metric', [
            'retention_d1', 'retention_cohort_d1',
            'retention_d7', 'retention_cohort_d7',
            'retention_d30', 'retention_cohort_d30',
        ])->groupBy(fn (DailyMetric $r) => $r->date->toDateString())->sortKeysDesc();

        $daily = [];
        foreach ($byDate as $date => $group) {
            $get = fn (string $metric) => (int) $group->where('metric', $metric)->sum('value');
            $daily[] = [
                'date' => $date,
                'd1_retained' => $get('retention_d1'),
                'd1_cohort' => $get('retention_cohort_d1'),
                'd7_retained' => $get('retention_d7'),
                'd7_cohort' => $get('retention_cohort_d7'),
                'd30_retained' => $get('retention_d30'),
                'd30_cohort' => $get('retention_cohort_d30'),
            ];
        }

        return ['summary' => $summary, 'daily' => $daily];
    }

    /**
     * Structured activation funnel with safe step-to-step conversion rates.
     *
     * @param  Collection<int, DailyMetric>  $rows
     * @return array<int, array{label: string, value: int, step_rate: float|null, overall_rate: float|null, bar_pct: int, note: string|null}>
     */
    public function activationFunnel(Collection $rows): array
    {
        $sum = fn (string $metric, string $dimension = '') => (int) $rows
            ->where('metric', $metric)
            ->when($dimension !== '', fn ($set) => $set->where('dimension', $dimension))
            ->sum('value');
        $event = fn (string $name) => $sum('event', $name);

        $registrations = $sum('registrations') ?: ($event('signup_completed') + $event('registration'));
        $matchFoundParticipants = $event('match_found');
        $pairedMatches = $sum('matches_paired') ?: (int) round($matchFoundParticipants / 2);
        $raw = [
            ['label' => 'Landing views', 'value' => $sum('path_views', '/'), 'note' => 'Page views on /'],
            ['label' => 'Signup started (Google)', 'value' => $event('signup_started'), 'note' => 'Email signup start is not instrumented'],
            ['label' => 'Registrations', 'value' => $registrations, 'note' => null],
            ['label' => 'Profile completed', 'value' => $event('profile_completed'), 'note' => null],
            ['label' => 'Search started', 'value' => $event('search_started'), 'note' => 'User search attempts'],
            ['label' => 'Unique matches paired', 'value' => $pairedMatches, 'note' => $matchFoundParticipants > 0 ? number_format($matchFoundParticipants).' participant match_found events' : 'Deduplicated per match'],
            ['label' => 'Call connected', 'value' => $event('call_connected'), 'note' => 'Match-to-match connect conversion'],
            ['label' => 'Next clicked', 'value' => $event('next'), 'note' => null],
        ];

        $maxVal = max(1, max(array_column($raw, 'value')));
        $topVal = $raw[0]['value'];
        $prev = null;
        $steps = [];

        foreach ($raw as $item) {
            $val = $item['value'];
            $stepRate = ($prev !== null && $prev > 0) ? round(($val / $prev) * 100, 1) : null;
            $overallRate = $topVal > 0 ? round(($val / $topVal) * 100, 1) : null;
            $steps[] = [
                'label' => $item['label'],
                'value' => $val,
                'step_rate' => $stepRate,
                'overall_rate' => $overallRate,
                'bar_pct' => (int) round(($val / $maxVal) * 100),
                'note' => $item['note'],
            ];
            $prev = $val;
        }

        return $steps;
    }
}
