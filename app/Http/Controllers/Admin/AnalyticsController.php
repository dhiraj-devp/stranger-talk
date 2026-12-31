<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DailyMetric;
use App\Models\PageView;
use App\Models\Report;
use App\Models\User;
use App\Models\Visit;
use App\Services\AdminMetrics;
use App\Services\AnalyticsRollup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsController extends Controller
{
    /**
     * Five primary logical sections shown in navigation.
     *
     * @var array<string, string>
     */
    private const PRIMARY_SECTIONS = [
        'overview' => 'Overview',
        'traffic' => 'Traffic & Acquisition',
        'funnel' => 'Funnel & Retention',
        'calls' => 'Matching & Calls',
        'moderation' => 'Moderation',
    ];

    /**
     * Legacy slugs preserved so existing bookmarks and exports keep working.
     */
    private const LEGACY_ALIASES = [
        'acquisition' => 'traffic',
        'geography' => 'traffic',
        'devices' => 'traffic',
        'content' => 'traffic',
    ];

    public function show(Request $request, AnalyticsRollup $rollup, AdminMetrics $metrics, ?string $section = 'overview'): View
    {
        $rawSection = $section ?: 'overview';
        $activeSection = array_key_exists($rawSection, self::PRIMARY_SECTIONS)
            ? $rawSection
            : (self::LEGACY_ALIASES[$rawSection] ?? 'overview');

        [$from, $to, $rows] = $this->rows($request, $rollup);
        $days = max(1, (int) $from->diffInDays($to) + 1);
        $previousRows = DailyMetric::query()
            ->whereDate('date', '>=', $from->copy()->subDays($days)->toDateString())
            ->whereDate('date', '<=', $from->copy()->subDay()->toDateString())
            ->get();

        $traffic = null;
        $breakdowns = [];
        $funnel = [];
        $retention = null;
        $cohortSplit = null;
        $diagnostics = null;
        $reportReasons = [];
        $series = collect();
        $previous = [];
        $table = [];

        if ($activeSection === 'traffic') {
            $traffic = $this->traffic($from, $to);
            $cards = [
                'Page views' => $traffic['views'],
                'Unique addresses' => $traffic['uniques'],
                'Cookie visits' => $traffic['visits'],
            ];
            $breakdowns = [
                'Referrers' => $this->groupMetric($rows, 'referrer'),
                'Countries' => $this->groupMetric($rows, 'country'),
                'Devices' => $this->groupMetric($rows, 'device'),
                'Top pages' => $this->groupMetric($rows, 'path_views'),
            ];
            $series = collect($traffic['days']);
            $table = array_merge(
                array_map(fn (array $day) => ['label' => $day['label'].' unique '.$day['uniques'], 'value' => $day['value']], $traffic['days']),
                array_map(fn (array $hour) => ['label' => $traffic['day'].' '.$hour['label'].' unique '.$hour['uniques'], 'value' => $hour['views']], $traffic['hours'])
            );
        } elseif ($activeSection === 'funnel') {
            $funnel = $metrics->activationFunnel($rows);
            $retention = $metrics->retentionSummary($rows);
            $cohortSplit = $metrics->firstVsReturning($from, $to);
            $cards = [
                'Landing views' => $funnel[0]['value'] ?? 0,
                'Registrations' => $funnel[2]['value'] ?? 0,
                'First-session active' => $cohortSplit['first_session'],
                'Returning active' => $cohortSplit['returning'],
            ];
            $table = array_map(fn (array $step) => ['label' => $step['label'], 'value' => $step['value']], $funnel);
        } elseif ($activeSection === 'calls') {
            $diagnostics = $metrics->matchingDiagnostics($from, $to);
            $cards = [
                'Total matches' => $diagnostics['total_matches'],
                'Connected' => $diagnostics['connected'],
                'Failed' => $diagnostics['failed'],
                'Queue abandoned' => $diagnostics['queue_left'],
                'Avg wait (s)' => $diagnostics['avg_connect_seconds'],
                'Avg call (s)' => $diagnostics['avg_call_seconds'],
            ];
            $table = $diagnostics['events'];
        } elseif ($activeSection === 'moderation') {
            $eventSum = fn (string $name) => (int) $rows->where('metric', 'event')->where('dimension', $name)->sum('value');
            $prevEventSum = fn (string $name) => (int) $previousRows->where('metric', 'event')->where('dimension', $name)->sum('value');
            $cards = [
                'Reports' => $eventSum('report'),
                'Blocks' => $eventSum('block'),
                'Pending reports' => Report::query()->where('status', Report::PENDING)->count(),
                'Active bans' => User::query()->where('status', User::BANNED)->count(),
            ];
            $previous = [
                'Reports' => $prevEventSum('report'),
                'Blocks' => $prevEventSum('block'),
            ];
            $reportReasons = Report::query()
                ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
                ->selectRaw('reason as label, count(*) as value')
                ->groupBy('reason')
                ->orderByDesc('value')
                ->get()
                ->map(fn ($r) => ['label' => (string) $r->label, 'value' => (int) $r->value])
                ->all();
            $table = [
                ['label' => 'report', 'value' => $eventSum('report')],
                ['label' => 'block', 'value' => $eventSum('block')],
            ];
        } else {
            $cohortSplit = $metrics->firstVsReturning($from, $to);
            $retention = $metrics->retentionSummary($rows);
            $cards = $this->overviewCards($rows, $days, $cohortSplit);
            $previous = $this->overviewCards($previousRows, $days);
            $series = $rows->where('metric', 'visits')->where('dimension', '')->sortBy('date')
                ->map(fn ($row) => ['label' => $row->date->toDateString(), 'value' => (int) $row->value])
                ->values();
            $table = $this->groupMetric($rows, 'path_views');
        }

        return view('admin.analytics', [
            'section' => $activeSection,
            'requestedSection' => $rawSection,
            'sections' => self::PRIMARY_SECTIONS,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'rangeDays' => $days,
            'cards' => $cards,
            'previous' => $previous,
            'table' => $table,
            'series' => $series,
            'traffic' => $traffic,
            'breakdowns' => $breakdowns,
            'funnel' => $funnel,
            'retention' => $retention,
            'cohortSplit' => $cohortSplit,
            'diagnostics' => $diagnostics,
            'reportReasons' => $reportReasons,
        ]);
    }

    public function export(Request $request, AnalyticsRollup $rollup, AdminMetrics $metrics, string $section): StreamedResponse
    {
        $rawSection = $section;
        $known = array_merge(array_keys(self::PRIMARY_SECTIONS), array_keys(self::LEGACY_ALIASES));
        $section = in_array($section, $known, true) ? $section : 'overview';
        [$from, $to, $rows] = $this->rows($request, $rollup);

        if ($section === 'traffic') {
            $traffic = $this->traffic($from, $to);
            $table = array_merge(
                array_map(fn (array $day) => ['label' => $day['label'].' unique '.$day['uniques'], 'value' => $day['value']], $traffic['days']),
                array_map(fn (array $hour) => ['label' => $traffic['day'].' '.$hour['label'].' unique '.$hour['uniques'], 'value' => $hour['views']], $traffic['hours'])
            );
        } elseif ($section === 'calls') {
            $diag = $metrics->matchingDiagnostics($from, $to);
            $table = array_merge($diag['statuses'], $diag['end_reasons'], $diag['events']);
        } elseif ($section === 'funnel') {
            $table = array_map(fn (array $s) => ['label' => $s['label'], 'value' => $s['value']], $metrics->activationFunnel($rows));
        } else {
            $metric = match ($section) {
                'acquisition' => 'referrer',
                'geography' => 'country',
                'devices' => 'device',
                'moderation' => 'event',
                default => 'path_views',
            };
            $wanted = $section === 'moderation' ? ['report', 'block'] : null;
            $table = $this->groupMetric($rows, $metric, $wanted);
        }

        return response()->streamDownload(function () use ($table) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Label', 'Value']);
            foreach ($table as $row) {
                fputcsv($out, [self::safeCsv($row['label']), $row['value']]);
            }
            fclose($out);
        }, $rawSection.'.csv', ['Content-Type' => 'text/csv']);
    }

    public static function safeCsv(mixed $value): string
    {
        $str = (string) $value;
        if ($str !== '' && in_array($str[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$str;
        }

        return $str;
    }

    private function rows(Request $request, AnalyticsRollup $rollup): array
    {
        $to = $request->date('to') ?: now();
        $from = $request->date('from') ?: $to->copy()->subDays(6);
        if ($from->greaterThan($to)) {
            [$from, $to] = [$to, $from];
        }
        try {
            $today = now()->toDateString();
            if ($to->toDateString() >= $today && Cache::add('analytics.rollup.today', 1, 120)) {
                $rollup->day(now());
            }

            $rows = DailyMetric::query()
                ->whereDate('date', '>=', $from->toDateString())
                ->whereDate('date', '<=', $to->toDateString())
                ->get();

            // If a short historical window has no pre-rolled metrics yet, backfill only missing non-future days.
            if ($from->diffInDays($to) <= 14) {
                $existingDates = $rows->pluck('date')->map(fn ($d) => $d->toDateString())->unique()->all();
                $todayCap = now()->startOfDay();
                $loopEnd = $to->copy()->startOfDay()->greaterThan($todayCap) ? $todayCap : $to->copy()->startOfDay();
                $rolled = false;
                for ($cursor = $from->copy()->startOfDay(); $cursor->lte($loopEnd); $cursor->addDay()) {
                    $ds = $cursor->toDateString();
                    if (! in_array($ds, $existingDates, true)) {
                        $rollup->day($cursor);
                        $rolled = true;
                    }
                }
                if ($rolled) {
                    $rows = DailyMetric::query()
                        ->whereDate('date', '>=', $from->toDateString())
                        ->whereDate('date', '<=', $to->toDateString())
                        ->get();
                }
            }
        } catch (\Throwable $e) {
            report($e);
            $rows = collect();
        }

        return [$from, $to, $rows];
    }

    /**
     * @param  array{first_session: int, returning: int, total: int, returning_rate: float|null}|null  $cohortSplit
     * @return array<string, int>
     */
    private function overviewCards($rows, int $days, ?array $cohortSplit = null): array
    {
        $sum = fn (string $metric) => (int) $rows->where('metric', $metric)->where('dimension', '')->sum('value');
        $event = fn (string $name) => (int) $rows->where('metric', 'event')->where('dimension', $name)->sum('value');
        $registrations = $sum('registrations') ?: ($event('signup_completed') + $event('registration'));
        $dauSum = $sum('dau');

        $cards = [
            'Visits' => $sum('visits'),
            'Page views' => $sum('page_views'),
            'Visible seconds' => $sum('duration'),
            'Registrations' => $registrations,
            $days > 1 ? 'Avg DAU' : 'DAU' => $days > 1 ? (int) round($dauSum / $days) : $dauSum,
        ];

        if ($cohortSplit !== null) {
            $cards['First-session active'] = $cohortSplit['first_session'];
            $cards['Returning active'] = $cohortSplit['returning'];
        } else {
            $cards['First-session active'] = $sum('first_session_users');
            $cards['Returning active'] = $sum('returning_users');
        }

        $cards['D1 retained'] = $sum('retention_d1');

        return $cards;
    }

    /**
     * @param  array<int, string>|null  $wanted
     * @return array<int, array{label: string, value: int}>
     */
    private function groupMetric($rows, string $metric, ?array $wanted = null): array
    {
        return $rows->where('metric', $metric)
            ->when($wanted, fn ($set) => $set->whereIn('dimension', $wanted))
            ->groupBy('dimension')
            ->map(fn ($group, $dimension) => [
                'label' => $dimension === '' ? 'Direct / unknown' : (string) $dimension,
                'value' => (int) $group->sum('value'),
            ])
            ->sortByDesc('value')
            ->values()
            ->all();
    }

    private function traffic($from, $to): array
    {
        $from = $from->copy()->startOfDay();
        $toEnd = $to->copy()->endOfDay();
        if ($from->diffInDays($toEnd) > 31) {
            $from = $toEnd->copy()->subDays(30)->startOfDay();
        }

        $isSqlite = DB::connection()->getDriverName() === 'sqlite';
        $dayExpr = $isSqlite ? "strftime('%Y-%m-%d', page_views.entered_at)" : 'DATE(page_views.entered_at)';
        $hourExpr = $isSqlite ? "CAST(strftime('%H', page_views.entered_at) AS INTEGER)" : 'HOUR(page_views.entered_at)';

        $dayRows = PageView::query()
            ->leftJoin('visits', 'visits.id', '=', 'page_views.visit_id')
            ->whereBetween('page_views.entered_at', [$from, $toEnd])
            ->selectRaw("{$dayExpr} as d, COUNT(page_views.id) as views, COUNT(DISTINCT visits.ip_address) as uniques")
            ->groupByRaw($dayExpr)
            ->get()
            ->keyBy('d');

        $days = [];
        for ($cursor = $from->copy(); $cursor->lte($toEnd); $cursor->addDay()) {
            $key = $cursor->toDateString();
            $row = $dayRows->get($key);
            $days[] = [
                'label' => $key,
                'value' => (int) ($row->views ?? 0),
                'uniques' => (int) ($row->uniques ?? 0),
            ];
        }

        $reportDay = $to->copy()->startOfDay();
        $hourRows = PageView::query()
            ->leftJoin('visits', 'visits.id', '=', 'page_views.visit_id')
            ->whereBetween('page_views.entered_at', [$reportDay, $reportDay->copy()->endOfDay()])
            ->selectRaw("{$hourExpr} as h, COUNT(page_views.id) as views, COUNT(DISTINCT visits.ip_address) as uniques")
            ->groupByRaw($hourExpr)
            ->get()
            ->keyBy(fn ($r) => (int) $r->h);

        $hours = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $row = $hourRows->get($hour);
            $hours[] = [
                'label' => sprintf('%02d:00', $hour),
                'views' => (int) ($row->views ?? 0),
                'uniques' => (int) ($row->uniques ?? 0),
            ];
        }

        $totals = PageView::query()
            ->leftJoin('visits', 'visits.id', '=', 'page_views.visit_id')
            ->whereBetween('page_views.entered_at', [$from, $toEnd])
            ->selectRaw('COUNT(page_views.id) as views, COUNT(DISTINCT visits.ip_address) as uniques')
            ->first();

        return [
            'views' => (int) ($totals->views ?? 0),
            'uniques' => (int) ($totals->uniques ?? 0),
            'visits' => Visit::query()->whereBetween('started_at', [$from, $toEnd])->count(),
            'day' => $reportDay->toDateString(),
            'days' => $days,
            'hours' => $hours,
        ];
    }
}
