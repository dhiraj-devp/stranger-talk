<?php

namespace App\Services;

use App\Jobs\RecordAnalytics;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AnalyticsRecorder
{
    /**
     * Event names already tracked accurately in visits/page_views or deprecated duplicate names.
     *
     * @var array<string, string|null>
     */
    private const NORMALIZE = [
        'landing_page_view' => null,
        'match_search_started' => null,
        'find_stranger' => null,
        'next_clicked' => null,
        'connection_connected' => null,
        'report_submitted' => null,
        'block_submitted' => null,
        'match_created' => null,
        'registration' => 'signup_completed',
    ];

    public function track(
        ?User $user,
        string $name,
        array $meta = [],
        ?Carbon $occurredAt = null,
        ?string $idempotencyKey = null,
    ): void {
        if (array_key_exists($name, self::NORMALIZE)) {
            $mapped = self::NORMALIZE[$name];
            if ($mapped === null) {
                return;
            }
            $name = $mapped;
        }

        $at = ($occurredAt ?? now())->utc()->toIso8601String();
        $key = $idempotencyKey ?: Str::uuid()->toString();

        try {
            RecordAnalytics::dispatch($user?->id, $name, $meta, $at, $key);
        } catch (\Throwable) {
            Log::warning('Analytics dispatch failed.', ['event' => $name]);
        }
    }
}
