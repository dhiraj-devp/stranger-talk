<?php

namespace App\Console\Commands;

use App\Models\AnalyticsEvent;
use App\Models\DailyMetric;
use App\Models\MatchEvent;
use App\Models\MatchMessage;
use App\Models\PageView;
use App\Models\User;
use App\Models\VideoMatch;
use App\Models\Visit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class CleanupPlatform extends Command
{
    protected $signature = 'platform:cleanup {--prune : Also prune expired historical analytics, messages, and tokens}';

    protected $description = 'Clear stale matches, expired bans, and optionally prune old temporary records';

    public function handle(): int
    {
        $now = now();

        VideoMatch::query()
            ->where('status', VideoMatch::WAITING)
            ->where('user_one_seen_at', '<', $now->copy()->subSeconds(20))
            ->update(['status' => VideoMatch::EXPIRED, 'end_reason' => 'disconnect', 'ended_at' => $now, 'updated_at' => $now]);

        VideoMatch::query()
            ->whereIn('status', [VideoMatch::CONNECTING, VideoMatch::CONNECTED])
            ->where('user_one_seen_at', '<', $now->copy()->subSeconds(45))
            ->where('user_two_seen_at', '<', $now->copy()->subSeconds(45))
            ->update(['status' => VideoMatch::EXPIRED, 'end_reason' => 'disconnect', 'ended_at' => $now, 'updated_at' => $now]);

        User::query()
            ->where('status', User::BANNED)
            ->whereNotNull('banned_until')
            ->where('banned_until', '<', $now)
            ->update(['status' => User::ACTIVE, 'banned_until' => null, 'ban_reason' => null]);

        // Run heavy retention pruning only when explicitly requested or once daily.
        if ($this->option('prune') || Cache::add('platform.cleanup.pruned', 1, 86400)) {
            $analyticsCutoff = $now->copy()->subDays((int) config('platform.retention.analytics_days', 180));
            $matchCutoff = $now->copy()->subDays((int) config('platform.retention.match_events_days', 90));

            $this->chunkDelete('analytics_events', 'created_at', $analyticsCutoff);
            $this->chunkDelete('match_events', 'created_at', $matchCutoff);
            $this->chunkDelete('match_messages', 'created_at', $matchCutoff);
            $this->chunkDelete('page_views', 'entered_at', $analyticsCutoff);
            $this->chunkDelete('visits', 'started_at', $analyticsCutoff);
            $this->chunkDelete('daily_metrics', 'date', $analyticsCutoff->toDateString());

            DB::table('personal_access_tokens')
                ->whereNotNull('expires_at')
                ->where('expires_at', '<', $now)
                ->delete();
        }

        Cache::put('platform.cleanup.last_run', $now->toIso8601String(), 3600);
        $this->info('Cleanup finished.');

        return self::SUCCESS;
    }

    private function chunkDelete(string $table, string $column, mixed $cutoff): void
    {
        do {
            $ids = DB::table($table)->where($column, '<', $cutoff)->limit(500)->pluck('id');
            if ($ids->isEmpty()) {
                break;
            }
            DB::table($table)->whereIn('id', $ids->all())->delete();
        } while ($ids->count() === 500);
    }
}
