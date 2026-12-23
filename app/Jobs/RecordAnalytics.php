<?php

namespace App\Jobs;

use App\Models\AnalyticsEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class RecordAnalytics implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public function __construct(
        public ?int $userId,
        public string $name,
        public array $meta = [],
        public ?string $occurredAt = null,
        public ?string $idempotencyKey = null,
    ) {}

    public function handle(): void
    {
        $jobId = $this->resolveQueueJobId();
        $idempotencyKey = $this->idempotencyKey
            ? mb_substr($this->idempotencyKey, 0, 64)
            : ($jobId !== null ? 'job:'.$jobId : null);

        $timestamp = $this->resolveTimestamp($jobId);
        $row = [
            'user_id' => $this->userId,
            'name' => mb_substr($this->name, 0, 40),
            'meta' => $this->meta === [] ? null : json_encode($this->meta),
            'idempotency_key' => $idempotencyKey,
            'created_at' => $timestamp,
        ];

        if ($row['idempotency_key'] !== null) {
            DB::table('analytics_events')->insertOrIgnore([$row]);

            return;
        }

        AnalyticsEvent::query()->create([
            'user_id' => $row['user_id'],
            'name' => $row['name'],
            'meta' => $this->meta === [] ? null : $this->meta,
            'idempotency_key' => null,
            'created_at' => $timestamp,
        ]);
    }

    public function resolveTimestamp(int|string|null $jobId = null): Carbon
    {
        if (is_string($this->occurredAt) && $this->occurredAt !== '') {
            try {
                return Carbon::parse($this->occurredAt)->utc();
            } catch (\Throwable) {
                return now()->utc();
            }
        }

        // Legacy queued jobs serialized before $occurredAt existed: read original jobs.created_at when available.
        if ($jobId !== null && is_numeric($jobId)) {
            try {
                $rawTs = DB::table('jobs')->where('id', (int) $jobId)->value('created_at');
                if ($rawTs !== null) {
                    return Carbon::createFromTimestampUTC((int) $rawTs);
                }
            } catch (\Throwable) {
                // Fall back to current UTC timestamp if jobs row is unavailable.
            }
        }

        return now()->utc();
    }

    private function resolveQueueJobId(): int|string|null
    {
        if (! $this->job) {
            return null;
        }

        $id = $this->job->getJobId();

        return ($id !== null && $id !== '') ? $id : null;
    }
}
