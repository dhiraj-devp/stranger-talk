<?php

namespace App\Console\Commands;

use App\Jobs\RecordAnalytics;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class BackfillAnalyticsJobs extends Command
{
    protected $signature = 'analytics:backfill-jobs
        {--queue=default : Queue name to read from}
        {--chunk=250 : Batch size per transaction}
        {--after-id=0 : Resume strictly after this jobs.id}
        {--max-jobs=0 : Maximum jobs to inspect (0 = all)}
        {--skip-landing : Skip landing_page_view records}
        {--dry-run : Parse and report counts without inserting into analytics_events}';

    protected $description = 'Safely backfill historical RecordAnalytics rows from jobs into analytics_events without modifying or deleting jobs';

    public function handle(): int
    {
        $queue = (string) $this->option('queue');
        $chunk = max(1, min(1000, (int) $this->option('chunk')));
        $afterId = max(0, (int) $this->option('after-id'));
        $maxJobs = max(0, (int) $this->option('max-jobs'));
        $skipLanding = (bool) $this->option('skip-landing');
        $dryRun = (bool) $this->option('dry-run');

        $inspected = 0;
        $eligible = 0;
        $inserted = 0;
        $alreadyProcessed = 0;
        $inBatchDuplicates = 0;
        $skippedNonAnalytics = 0;
        $skippedLanding = 0;
        $malformed = 0;
        $lastId = $afterId;
        $minDate = null;
        $maxDate = null;
        $eventCounts = [];
        $seenAcrossRun = [];

        while (true) {
            $limit = $maxJobs > 0 ? min($chunk, $maxJobs - $inspected) : $chunk;

            if ($limit <= 0) {
                break;
            }

            $rows = DB::table('jobs')
                ->select(['id', 'queue', 'payload', 'created_at'])
                ->where('queue', $queue)
                ->where('id', '>', $lastId)
                ->orderBy('id')
                ->limit($limit)
                ->get();

            if ($rows->isEmpty()) {
                break;
            }

            $batch = [];
            $batchKeys = [];
            $batchInDuplicates = 0;

            foreach ($rows as $row) {
                $inspected++;
                $lastId = (int) $row->id;

                $decoded = $this->decodeAnalyticsRow($row);

                if ($decoded === null) {
                    $malformed++;
                    continue;
                }

                if ($decoded['skip'] ?? false) {
                    $skippedNonAnalytics++;
                    continue;
                }

                if ($skipLanding && $decoded['name'] === 'landing_page_view') {
                    $skippedLanding++;
                    continue;
                }

                $eligible++;
                $key = $decoded['idempotency_key'];

                if (isset($batchKeys[$key])) {
                    $batchInDuplicates++;
                    continue;
                }

                $batchKeys[$key] = true;

                $eventCounts[$decoded['name']] =
                    ($eventCounts[$decoded['name']] ?? 0) + 1;

                $dateStr = $decoded['created_at']->toDateString();

                $minDate = $minDate === null || $dateStr < $minDate
                    ? $dateStr
                    : $minDate;

                $maxDate = $maxDate === null || $dateStr > $maxDate
                    ? $dateStr
                    : $maxDate;

                $batch[] = [
                    'user_id' => $decoded['user_id'],
                    'name' => $decoded['name'],
                    'meta' => $decoded['meta'],
                    'idempotency_key' => $key,
                    'created_at' => $decoded['created_at'],
                ];
            }

            $inBatchDuplicates += $batchInDuplicates;

            if ($batch !== []) {
                $keys = array_keys($batchKeys);

                $existingKeys = DB::table('analytics_events')
                    ->whereIn('idempotency_key', $keys)
                    ->pluck('idempotency_key')
                    ->flip()
                    ->all();

                if ($dryRun) {
                    foreach ($keys as $key) {
                        if (isset($existingKeys[$key]) || isset($seenAcrossRun[$key])) {
                            $alreadyProcessed++;
                        } else {
                            $seenAcrossRun[$key] = true;
                            $inserted++;
                        }
                    }
                } else {
                    DB::transaction(function () use (
                        $batch,
                        &$inserted,
                        &$alreadyProcessed
                    ) {
                        $affected = DB::table('analytics_events')
                            ->insertOrIgnore($batch);

                        $inserted += $affected;
                        $alreadyProcessed += max(0, count($batch) - $affected);
                    });
                }
            }
        }

        $this->info(
            $dryRun
                ? 'Backfill DRY RUN complete (no records written, jobs untouched).'
                : 'Backfill complete (jobs table untouched).'
        );

        $this->table(['Metric', 'Value'], [
            ['Total inspected', $inspected],
            ['Eligible analytics jobs', $eligible],
            [$dryRun ? 'Would insert' : 'Inserted', $inserted],
            ['Already processed (DB)', $alreadyProcessed],
            ['In-batch duplicates', $inBatchDuplicates],
            ['Skipped (non-analytics)', $skippedNonAnalytics],
            ['Skipped (landing filter)', $skippedLanding],
            ['Malformed payloads', $malformed],
            ['Last inspected job ID', $lastId],
            ['Earliest recovered date (UTC)', $minDate ?? 'n/a'],
            ['Latest recovered date (UTC)', $maxDate ?? 'n/a'],
        ]);

        if ($eventCounts !== []) {
            arsort($eventCounts);

            $this->table(
                ['Event Name', 'Count'],
                array_map(
                    fn (string $name, int $count) => [$name, $count],
                    array_keys($eventCounts),
                    array_values($eventCounts),
                ),
            );
        }

        return $malformed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeAnalyticsRow(object $row): ?array
    {
        $payload = json_decode((string) $row->payload, true);

        if (! is_array($payload)) {
            return null;
        }

        $displayName = $payload['displayName'] ?? '';

        if ($displayName !== RecordAnalytics::class) {
            return ['skip' => true];
        }

        $serialized = $payload['data']['command'] ?? null;

        if (! is_string($serialized) || $serialized === '') {
            return null;
        }

        try {
            $job = @unserialize(
                $serialized,
                ['allowed_classes' => [RecordAnalytics::class]]
            );
        } catch (\Throwable) {
            return null;
        }

        if (! $job instanceof RecordAnalytics) {
            return null;
        }

        if (! isset($job->name) || ! is_string($job->name)) {
            return null;
        }

        $name = mb_substr(trim($job->name), 0, 40);

        if ($name === '') {
            return null;
        }

        $rawCreatedAt = is_numeric($row->created_at)
            ? (int) $row->created_at
            : 0;

        // Older serialized jobs may omit any of these typed properties.
        $occurredAt = isset($job->occurredAt)
            ? $job->occurredAt
            : null;

        $createdAt = is_string($occurredAt) && $occurredAt !== ''
            ? $job->resolveTimestamp()
            : (
                $rawCreatedAt > 0
                    ? Carbon::createFromTimestampUTC($rawCreatedAt)
                    : now()->utc()
            );

        $idempotencyKey = isset($job->idempotencyKey)
            ? $job->idempotencyKey
            : null;

        $key = (is_string($idempotencyKey) && $idempotencyKey !== '')
            ? mb_substr($idempotencyKey, 0, 64)
            : 'job:'.$row->id;

        $userId = isset($job->userId) && is_numeric($job->userId)
            ? (int) $job->userId
            : null;

        $meta = isset($job->meta) && is_array($job->meta)
            ? $job->meta
            : [];

        $encodedMeta = $meta === [] ? null : json_encode($meta);
        if ($encodedMeta === false) {
            $encodedMeta = null;
        }

        return [
            'user_id' => $userId,
            'name' => $name,
            'meta' => $encodedMeta,
            'idempotency_key' => $key,
            'created_at' => $createdAt,
        ];
    }
}
