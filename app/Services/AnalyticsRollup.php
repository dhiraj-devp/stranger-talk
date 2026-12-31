<?php

namespace App\Services;

use App\Models\AnalyticsEvent;
use App\Models\DailyMetric;
use App\Models\PageView;
use App\Models\User;
use App\Models\VideoMatch;
use App\Models\Visit;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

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
        $rows[] = [
            'matches_paired',
            '',
            VideoMatch::query()
                ->whereNotNull('user_two_id')
                ->whereBetween('created_at', [$start, $end])
                ->count(),
        ];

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

        $firstSessionUsers = 0;
        if ($activeUserIds !== []) {
            $firstSessionUsers = User::query()
                ->whereIn('id', $activeUserIds)
                ->whereBetween('created_at', [$start, $end])
                ->count();
        }
        $rows[] = ['first_session_users', '', $firstSessionUsers];
        $rows[] = ['returning_users', '', max(0, count($activeUserIds) - $firstSessionUsers)];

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

        $dateString = $start->toDateString();
        $lock = Cache::lock('analytics.rollup.lock.'.$dateString, 30);
        if (! $lock->get()) {
            return;
        }

        try {
            $existing = DailyMetric::query()
                ->whereDate('date', $dateString)
                ->get()
                ->keyBy(fn (DailyMetric $row) => $row->metric.'|'.$row->dimension);

            foreach ($rows as [$metric, $dimension, $value]) {
                $dim = mb_substr($dimension, 0, 120);
                $key = $metric.'|'.$dim;
                if ($current = $existing->get($key)) {
                    if ((int) $current->value !== (int) $value) {
                        $current->forceFill(['value' => (int) $value])->save();
                    }
                } else {
                    try {
                        DailyMetric::query()->create([
                            'date' => $dateString,
                            'metric' => $metric,
                            'dimension' => $dim,
                            'value' => (int) $value,
                        ]);
                    } catch (UniqueConstraintViolationException) {
                        DailyMetric::query()
                            ->whereDate('date', $dateString)
                            ->where('metric', $metric)
                            ->where('dimension', $dim)
                            ->update(['value' => (int) $value]);
                    }
                }
            }
        } finally {
            $lock->release();
        }
    }
}
