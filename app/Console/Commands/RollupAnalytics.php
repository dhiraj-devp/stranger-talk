<?php

namespace App\Console\Commands;

use App\Services\AnalyticsRollup;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

class RollupAnalytics extends Command
{
    protected $signature = 'analytics:rollup {--date= : Single YYYY-MM-DD date (defaults to yesterday UTC)} {--from= : Start YYYY-MM-DD date} {--to= : End YYYY-MM-DD date}';

    protected $description = 'Roll page views and product events into daily metrics';

    public function handle(AnalyticsRollup $rollup): int
    {
        if ($this->option('from') || $this->option('to')) {
            $from = $this->option('from') ? Carbon::parse($this->option('from'))->startOfDay() : now()->subDay()->startOfDay();
            $to = $this->option('to') ? Carbon::parse($this->option('to'))->startOfDay() : now()->subDay()->startOfDay();
            if ($from->greaterThan($to)) {
                [$from, $to] = [$to, $from];
            }
            $days = 0;
            for ($cursor = $from->copy(); $cursor->lte($to); $cursor->addDay()) {
                $rollup->day($cursor);
                $days++;
            }
            $this->info("Rolled up {$days} day(s) from {$from->toDateString()} to {$to->toDateString()}");

            return self::SUCCESS;
        }

        $date = $this->option('date') ? Carbon::parse($this->option('date')) : now()->subDay();
        $rollup->day($date);
        $this->info('Rolled up '.$date->toDateString());

        return self::SUCCESS;
    }
}
