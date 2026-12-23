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
        if (! isset($this->name) || ! is_string($this->name)) {
            return;
        }

        $name = mb_substr(trim($this->name), 0, 40);
        if ($name === '') {
            return;
        }

        $jobId = $this->resolveQueueJobId();
        $rawKey = isset($this->idempotencyKey) ? $this->idempotencyKey : null;
        $idempotencyKey = (is_string($rawKey) && $rawKey !== '')
            ? mb_substr($rawKey, 0, 64)
            : ($jobId !== null ? 'job:'.$jobId : null);

        $userId = isset($this->userId) && is_numeric($this->userId) ? (int) $this->userId : null;
        $meta = isset($this->meta) && is_array($this->meta) ? $this->meta : [];
        $encodedMeta = $meta === [] ? null : json_encode($meta);
        if ($encodedMeta === false) {
            $encodedMeta = null;
        }
        $timestamp = $this->resolveTimestamp($jobId);
        $row = [
            'user_id' => $userId,
            'name' => $name,
            'meta' => $encodedMeta,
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
            'meta' => $encodedMeta === null ? null : $meta,
            'idempotency_key' => null,
            'created_at' => $timestamp,
        ]);
    }

    public function resolveTimestamp(int|string|null $jobId = null): Carbon
    {
        $occurredAt = isset($this->occurredAt) ? $this->occurredAt : null;
        if (is_string($occurredAt) && $occurredAt !== '') {
            try {
                return Carbon::parse($occurredAt)->utc();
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
