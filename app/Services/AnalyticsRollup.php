<?php

namespace App\Services;

use App\Models\AnalyticsEvent;
use App\Models\DailyMetric;
use App\Models\PageView;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Support\Carbon;

class AnalyticsRollup
{
    public function day(Carbon $date): void
    {
        $start = $date->copy()->startOfDay();
        $end = $date->copy()->endOfDay();
        $rows = [];

        $rows[] = ['visits', '', Visit::query()->whereBetween('started_at', [$start, $end])->count()];
        $rows[] = ['page_views', '', PageView::query()->whereBetween('entered_at', [$start, $end])->count()];
        $rows[] = ['duration', '', (int) PageView::query()->whereBetween('entered_at', [$start, $end])->sum('duration')];

        PageView::query()->whereBetween('entered_at', [$start, $end])
            ->selectRaw('path as dimension, count(*) as value')
            ->groupBy('path')
            ->get()
            ->each(function ($row) use (&$rows) {
                $rows[] = ['path_views', (string) $row->dimension, (int) $row->value];
            });

        Visit::query()->whereBetween('started_at', [$start, $end])
            ->selectRaw("coalesce(referrer_host, '') as dimension, count(*) as value")
            ->groupByRaw("coalesce(referrer_host, '')")
            ->get()
            ->each(function ($row) use (&$rows) {
                $rows[] = ['referrer', (string) $row->dimension, (int) $row->value];
            });

        Visit::query()->whereBetween('started_at', [$start, $end])
            ->selectRaw("coalesce(country, '') as dimension, count(*) as value")
            ->groupByRaw("coalesce(country, '')")
            ->get()
            ->each(function ($row) use (&$rows) {
                $rows[] = ['country', (string) $row->dimension, (int) $row->value];
            });

        Visit::query()->whereBetween('started_at', [$start, $end])
            ->selectRaw('device as dimension, count(*) as value')
            ->groupBy('device')
            ->get()
            ->each(function ($row) use (&$rows) {
                $rows[] = ['device', (string) $row->dimension, (int) $row->value];
            });

        $eventCounts = AnalyticsEvent::query()->whereBetween('created_at', [$start, $end])
            ->selectRaw('name as dimension, count(*) as value')
            ->groupBy('name')
            ->get();

        $registrations = 0;
        $eventCounts->each(function ($row) use (&$rows, &$registrations) {
            $name = (string) $row->dimension;
            $value = (int) $row->value;
            $rows[] = ['event', $name, $value];
            if (in_array($name, ['signup_completed', 'registration'], true)) {
                $registrations += $value;
            }
        });

        $rows[] = ['registrations', '', $registrations];

        $totalCallSeconds = 0;
        $callDurationCount = 0;
        AnalyticsEvent::query()
            ->where('name', 'call_duration')
            ->whereBetween('created_at', [$start, $end])
            ->select(['meta'])
            ->chunk(500, function ($chunk) use (&$totalCallSeconds, &$callDurationCount) {
                foreach ($chunk as $event) {
                    $meta = $event->meta;
                    if (is_array($meta) && isset($meta['seconds']) && is_numeric($meta['seconds'])) {
                        $sec = max(0, (int) $meta['seconds']);
                        $totalCallSeconds += $sec;
                        $callDurationCount++;
                    }
                }
            });
        $rows[] = ['call_duration_seconds', '', $totalCallSeconds];
        $rows[] = ['call_duration_avg', '', $callDurationCount > 0 ? (int) round($totalCallSeconds / $callDurationCount) : 0];

        $activeUserIds = AnalyticsEvent::query()
            ->whereNotNull('user_id')
            ->whereBetween('created_at', [$start, $end])
            ->distinct()
            ->pluck('user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $rows[] = ['dau', '', count($activeUserIds)];

        // D1, D7, D30 retention: how many users who signed up N days prior were active on this date.
        foreach ([1, 7, 30] as $offset) {
            $cohortStart = $start->copy()->subDays($offset);
            $cohortEnd = $cohortStart->copy()->endOfDay();
            $cohortIds = User::query()
                ->whereBetween('created_at', [$cohortStart, $cohortEnd])
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            $retained = ($cohortIds !== [] && $activeUserIds !== [])
                ? count(array_intersect($cohortIds, $activeUserIds))
                : 0;
            $rows[] = ['retention_d'.$offset, '', $retained];
            $rows[] = ['retention_cohort_d'.$offset, '', count($cohortIds)];
        }

        foreach ($rows as [$metric, $dimension, $value]) {
            DailyMetric::query()->updateOrCreate(
                ['date' => $start->toDateString(), 'metric' => $metric, 'dimension' => mb_substr($dimension, 0, 120)],
                ['value' => $value]
            );
        }
    }
}
