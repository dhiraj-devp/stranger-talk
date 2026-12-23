<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DailyMetric;
use App\Models\PageView;
use App\Models\Visit;
use App\Services\AnalyticsRollup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AnalyticsController extends Controller
{
    private const SECTIONS = ['overview', 'traffic', 'acquisition', 'funnel', 'calls', 'geography', 'devices', 'content', 'moderation'];

    public function show(Request $request, AnalyticsRollup $rollup, ?string $section = 'overview'): View
    {
        $section = in_array($section, self::SECTIONS, true) ? $section : 'overview';
        [$from, $to, $rows] = $this->rows($request, $rollup);

        $traffic = $section === 'traffic' ? $this->traffic($from, $to) : null;
        if ($traffic) {
            $cards = [
                'Page views' => $traffic['views'],
                'Unique addresses' => $traffic['uniques'],
                'Cookie visits' => $traffic['visits'],
            ];
            $previous = [];
            $table = array_merge(
                array_map(fn (array $day) => ['label' => $day['label'].' unique '.$day['uniques'], 'value' => $day['value']], $traffic['days']),
                array_map(fn (array $hour) => ['label' => $traffic['day'].' '.$hour['label'].' unique '.$hour['uniques'], 'value' => $hour['views']], $traffic['hours'])
            );
            $series = collect($traffic['days']);
        } else {
            $cards = $this->cards($section, $rows);
            $days = max(1, $from->diffInDays($to) + 1);
            $previousRows = DailyMetric::query()->whereBetween('date', [$from->copy()->subDays($days)->toDateString(), $from->copy()->subDay()->toDateString()])->get();
            $previous = $this->cards($section, $previousRows);
            $table = $this->table($section, $rows);
            $series = $rows->where('metric', 'visits')->where('dimension', '')->sortBy('date')->map(fn ($row) => ['label' => $row->date->toDateString(), 'value' => (int) $row->value])->values();
        }

        return view('admin.analytics', [
            'section' => $section,
            'sections' => self::SECTIONS,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'cards' => $cards,
            'previous' => $previous,
            'table' => $table,
            'series' => $series,
            'traffic' => $traffic,
        ]);
    }

    public function export(Request $request, AnalyticsRollup $rollup, string $section): StreamedResponse
    {
        $section = in_array($section, self::SECTIONS, true) ? $section : 'overview';
        [$from, $to, $rows] = $this->rows($request, $rollup);
        if ($section === 'traffic') {
            $traffic = $this->traffic($from, $to);
            $table = array_merge(
                array_map(fn (array $day) => ['label' => $day['label'].' unique '.$day['uniques'], 'value' => $day['value']], $traffic['days']),
                array_map(fn (array $hour) => ['label' => $traffic['day'].' '.$hour['label'].' unique '.$hour['uniques'], 'value' => $hour['views']], $traffic['hours'])
            );
        } else {
            $table = $this->table($section, $rows);
        }

        return response()->streamDownload(function () use ($table) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Label', 'Value']);
            foreach ($table as $row) {
                fputcsv($out, [self::safeCsv($row['label']), $row['value']]);
            }
            fclose($out);
        }, $section.'.csv', ['Content-Type' => 'text/csv']);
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
                ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                ->get();

            // If a short historical window has no pre-rolled metrics yet, backfill only missing days.
            if ($from->diffInDays($to) <= 14) {
                $existingDates = $rows->pluck('date')->map(fn ($d) => $d->toDateString())->unique()->all();
                for ($cursor = $from->copy(); $cursor->lte($to); $cursor->addDay()) {
                    $ds = $cursor->toDateString();
                    if (! in_array($ds, $existingDates, true)) {
                        $rollup->day($cursor);
                    }
                }
                if (count($existingDates) < ($from->diffInDays($to) + 1)) {
                    $rows = DailyMetric::query()
                        ->whereBetween('date', [$from->toDateString(), $to->toDateString()])
                        ->get();
                }
            }
        } catch (\Throwable) {
            $rows = collect();
        }

        return [$from, $to, $rows];
    }

    private function cards(string $section, $rows): array
    {
        $sum = fn (string $metric, string $dimension = '') => (int) $rows->where('metric', $metric)->when($dimension !== '', fn ($set) => $set->where('dimension', $dimension))->sum('value');
        $event = fn (string $name) => $sum('event', $name);
        $registrations = $sum('registrations') ?: ($event('signup_completed') + $event('registration'));
        $callSeconds = $sum('call_duration_seconds');
        $callCount = $event('call_duration');

        return match ($section) {
            'acquisition' => ['Visits' => $sum('visits'), 'Referrers' => $sum('referrer')],
            'funnel' => [
                'Landing views' => $sum('path_views', '/'),
                'Registrations' => $registrations,
                'Sign-ins' => $event('login'),
                'Profiles' => $event('profile_completed'),
                'Searches' => $event('search_started'),
                'Matches found' => $event('match_found'),
                'Connected' => $event('call_connected'),
                'Next' => $event('next'),
                'Reports' => $event('report'),
            ],
            'calls' => [
                'Connected' => $event('call_connected'),
                'Next' => $event('next'),
                'Ended' => $event('call_ended'),
                'Call seconds' => $callSeconds,
                'Avg seconds' => $callCount > 0 ? (int) round($callSeconds / $callCount) : 0,
            ],
            'geography' => ['Visits' => $sum('visits')],
            'devices' => ['Visits' => $sum('visits')],
            'content' => ['Page views' => $sum('page_views'), 'Visible seconds' => $sum('duration')],
            'moderation' => ['Reports' => $event('report'), 'Blocks' => $event('block')],
            default => [
                'Visits' => $sum('visits'),
                'Page views' => $sum('page_views'),
                'Visible seconds' => $sum('duration'),
                'Registrations' => $registrations,
                'DAU' => $sum('dau'),
                'D1 retained' => $sum('retention_d1'),
                'D7 retained' => $sum('retention_d7'),
            ],
        };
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

    private function table(string $section, $rows): array
    {
        $metric = match ($section) {
            'acquisition' => 'referrer',
            'geography' => 'country',
            'devices' => 'device',
            'content' => 'path_views',
            'funnel', 'calls', 'moderation' => 'event',
            default => 'path_views',
        };
        $wanted = match ($section) {
            'funnel' => ['login', 'signup_completed', 'profile_completed', 'search_started', 'match_found', 'call_connected', 'next', 'report'],
            'calls' => ['call_connected', 'call_duration', 'next', 'call_ended'],
            'moderation' => ['report', 'block'],
            default => null,
        };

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
}
