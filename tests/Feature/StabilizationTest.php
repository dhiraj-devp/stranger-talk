<?php

namespace Tests\Feature;

use App\Jobs\RecordAnalytics;
use App\Models\AnalyticsEvent;
use App\Models\Block;
use App\Models\Content;
use App\Models\DailyMetric;
use App\Models\PageView;
use App\Models\Report;
use App\Models\SeoRedirect;
use App\Models\User;
use App\Models\VideoMatch;
use App\Models\Visit;
use App\Services\AnalyticsRecorder;
use App\Services\AnalyticsRollup;
use App\Services\SafetyService;
use App\Support\ConversationPrompts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

class StabilizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_koko_vid_cookie_is_set_and_pulse_updates_duration(): void
    {
        $response = $this->get('/')->assertOk();
        $cookie = $response->getCookie('koko_vid');
        $this->assertNotNull($cookie, 'koko_vid cookie must be attached to GET / response.');

        $view = PageView::query()->where('path', '/')->first();
        $this->assertNotNull($view);
        $this->assertSame(0, (int) $view->duration);

        $this->withCookie('koko_vid', (string) $cookie->getValue())
            ->post('/analytics/pulse', ['path' => '/', 'duration' => 42])
            ->assertNoContent();

        $this->assertSame(42, (int) $view->fresh()->duration);
        $this->assertSame(1, Visit::query()->count());
    }

    public function test_landing_page_does_not_queue_redundant_analytics_job(): void
    {
        config(['queue.default' => 'database']);
        $this->get('/')->assertOk();
        $this->assertSame(0, DB::table('jobs')->count());

        app(AnalyticsRecorder::class)->track(null, 'landing_page_view', ['path' => '/']);
        $this->assertSame(0, DB::table('jobs')->count());
    }

    public function test_historical_backfill_preserves_timestamps_is_idempotent_and_keeps_jobs(): void
    {
        $t1 = Carbon::parse('2026-10-05 14:30:00', 'UTC');
        $t2 = Carbon::parse('2026-11-12 08:15:00', 'UTC');

        foreach ([
            [$t1, new RecordAnalytics(null, 'signup_completed', [])],
            [$t2, new RecordAnalytics(null, 'call_duration', ['seconds' => 95])],
        ] as [$ts, $job]) {
            DB::table('jobs')->insert([
                'queue' => 'default',
                'payload' => json_encode([
                    'displayName' => RecordAnalytics::class,
                    'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                    'data' => ['commandName' => RecordAnalytics::class, 'command' => serialize($job)],
                ]),
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => $ts->getTimestamp(),
                'created_at' => $ts->getTimestamp(),
            ]);
        }

        // Dry run writes nothing.
        $this->artisan('analytics:backfill-jobs --dry-run')->assertSuccessful();
        $this->assertSame(0, AnalyticsEvent::query()->count());
        $this->assertSame(2, DB::table('jobs')->count());

        // Real backfill preserves timestamps & leaves jobs untouched.
        $this->artisan('analytics:backfill-jobs --chunk=1')->assertSuccessful();
        $this->assertSame(2, AnalyticsEvent::query()->count());
        $this->assertSame(2, DB::table('jobs')->count());

        $signup = AnalyticsEvent::query()->where('name', 'signup_completed')->first();
        $duration = AnalyticsEvent::query()->where('name', 'call_duration')->first();
        $this->assertSame('2026-10-05', $signup->created_at->toDateString());
        $this->assertSame('2026-11-12', $duration->created_at->toDateString());
        $this->assertSame(95, $duration->meta['seconds']);

        // Re-run produces zero duplicates.
        $this->artisan('analytics:backfill-jobs')->assertSuccessful();
        $this->assertSame(2, AnalyticsEvent::query()->count());

        // Rollup sums call_duration_seconds and counts registrations.
        app(AnalyticsRollup::class)->day($t1);
        app(AnalyticsRollup::class)->day($t2);
        $this->assertSame(1, (int) DailyMetric::query()->whereDate('date', '2026-10-05')->where('metric', 'registrations')->value('value'));
        $this->assertSame(95, (int) DailyMetric::query()->whereDate('date', '2026-11-12')->where('metric', 'call_duration_seconds')->value('value'));

        // Default analytics:rollup targets yesterday.
        Carbon::setTestNow('2026-12-23 00:20:00');
        $this->artisan('analytics:rollup')->expectsOutputToContain('2026-12-22')->assertSuccessful();
        Carbon::setTestNow();
    }

    public function test_permanent_ban_is_not_bypassed_on_google_relogin_and_revokes_tokens(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true, 'role' => 'admin'])->save();
        $banned = User::factory()->create(['email' => 'banned@example.com', 'email_verified_at' => now()]);
        $banned->forceFill(['google_id' => 'gid-banned'])->save();
        $token = $banned->createToken('mobile')->plainTextToken;
        $this->assertNotEmpty($token);

        app(SafetyService::class)->ban($banned, $admin, 'abuse', null, null, '127.0.0.1');
        $this->assertTrue($banned->fresh()->isBanned());
        $this->assertSame(0, $banned->fresh()->tokens()->count());

        config([
            'services.google.client_id' => 'test-client',
            'services.google.client_secret' => 'test-secret',
            'services.google.redirect' => 'http://127.0.0.1:8010/auth/google/callback',
        ]);
        $provider = \Mockery::mock(\Laravel\Socialite\Contracts\Provider::class);
        $provider->shouldReceive('user')->andReturn(
            (new SocialiteUser)->setRaw(['email_verified' => true])->map([
                'id' => 'gid-banned',
                'email' => 'banned@example.com',
                'name' => 'Banned',
            ])
        );
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);

        $this->get('/auth/google/callback')->assertRedirect('/banned');
        $this->assertTrue($banned->fresh()->isBanned());
    }

    public function test_moderator_can_resolve_reports_and_underage_report_auto_blocks(): void
    {
        $mod = User::factory()->create();
        $mod->forceFill(['role' => 'moderator', 'is_admin' => false])->save();
        $a = User::factory()->create();
        $b = User::factory()->create();

        $this->actingAs($a)->postJson('/match/find', ['token' => 'ma'])->assertOk();
        $this->actingAs($b)->postJson('/match/find', ['token' => 'mb'])->assertOk();

        $this->actingAs($a)->postJson('/match/report', [
            'token' => 'ma',
            'reason' => 'underage',
            'description' => 'appears underage',
        ])->assertOk()->assertJsonPath('blocked', true);

        $this->assertTrue(Block::query()->where('blocker_id', $a->id)->where('blocked_id', $b->id)->exists());
        $match = VideoMatch::query()->first();
        $this->assertSame(VideoMatch::ENDED, $match->status);
        $this->assertNotNull($match->ended_at);

        $report = Report::query()->first();
        $this->actingAs($mod)->post('/admin/reports/'.$report->id, [
            'status' => 'resolved',
            'moderator_notes' => 'reviewed by mod',
        ])->assertRedirect();
        $this->assertSame('resolved', $report->fresh()->status);

        // Non-staff user cannot be assigned as moderator_id.
        $this->actingAs($mod)->post('/admin/reports/'.$report->id, [
            'status' => 'reviewing',
            'moderator_id' => $a->id,
        ])->assertSessionHasErrors('moderator_id');
    }

    public function test_age_assurance_and_terms_gate_enforced_in_profile_setup(): void
    {
        $user = User::factory()->incomplete()->create();
        $this->actingAs($user)->post('/profile/setup', [
            'gender' => 'male',
            'country_code' => 'IN',
        ])->assertSessionHasErrors(['confirm_age', 'accept_terms']);
        $this->assertNull($user->fresh()->age_confirmed_at);

        $this->actingAs($user)->post('/profile/setup', [
            'gender' => 'male',
            'country_code' => 'IN',
            'confirm_age' => '1',
            'accept_terms' => '1',
        ])->assertRedirect('/home');
        $user->refresh();
        $this->assertNotNull($user->age_confirmed_at);
        $this->assertNotNull($user->terms_accepted_at);
    }

    public function test_upload_and_url_validation_rejects_svg_and_javascript_urls(): void
    {
        Storage::fake('public');
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true, 'role' => 'admin'])->save();

        // Author upload rejects non-image PHP/text file.
        $fake = UploadedFile::fake()->create('evil.php', 10, 'application/x-php');
        $this->actingAs($admin)->post('/admin/authors', [
            'name' => 'Test Author',
            'slug' => 'test-author',
            'image' => $fake,
        ])->assertSessionHasErrors('image');

        // Settings rejects SVG upload.
        $svg = UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml');
        $this->actingAs($admin)->post('/admin/seo/settings', [
            'site_name' => 'Koko Meet',
            'default_title' => 'Koko Meet',
            'default_description' => 'Desc',
            'theme_color' => '#7c3aed',
            'language' => 'en',
            'locale' => 'en_IN',
            'timezone' => 'UTC',
            'primary_color' => '#7c3aed',
            'secondary_color' => '#a78bfa',
            'logo' => $svg,
        ])->assertSessionHasErrors('logo');

        // Settings rejects javascript: header_cta_url.
        $this->actingAs($admin)->post('/admin/seo/settings', [
            'site_name' => 'Koko Meet',
            'default_title' => 'Koko Meet',
            'default_description' => 'Desc',
            'theme_color' => '#7c3aed',
            'language' => 'en',
            'locale' => 'en_IN',
            'timezone' => 'UTC',
            'primary_color' => '#7c3aed',
            'secondary_color' => '#a78bfa',
            'header_cta_url' => 'javascript:alert(1)',
        ])->assertSessionHasErrors('header_cta_url');

        // Content rejects protocol-relative canonical URL.
        $this->actingAs($admin)->post('/admin/content', [
            'type' => 'page',
            'title' => 'Safe Page',
            'slug' => 'safe-page',
            'body' => 'Body content',
            'status' => 'published',
            'canonical' => '//evil.example.com/phish',
        ])->assertSessionHasErrors('canonical');
    }

    public function test_call_lifecycle_separates_queue_left_from_connected_call_duration(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();

        // Leaving while waiting emits queue_left, NOT call_duration.
        $this->actingAs($a)->postJson('/match/find', ['token' => 'q1'])->assertJsonPath('status', 'waiting');
        $this->actingAs($a)->postJson('/match/end', ['token' => 'q1'])->assertOk();
        $this->assertTrue(AnalyticsEvent::query()->where('name', 'queue_left')->exists());
        $this->assertSame(0, AnalyticsEvent::query()->where('name', 'call_duration')->count());

        // Real connected call sets connected_at and measures real call duration.
        $this->actingAs($a)->postJson('/match/find', ['token' => 'c1'])->assertJsonPath('status', 'waiting');
        $this->actingAs($b)->postJson('/match/find', ['token' => 'c2'])->assertJsonPath('status', 'connecting');
        $this->actingAs($a)->postJson('/match/signal', ['token' => 'c1', 'type' => 'connected', 'payload' => []])->assertOk();

        $match = VideoMatch::query()->latest('id')->first();
        $this->assertNotNull($match->connected_at);
        $match->forceFill(['connected_at' => now()->subSeconds(45)])->save();

        $this->actingAs($a)->postJson('/match/end', ['token' => 'c1'])->assertOk();
        $durationEvent = AnalyticsEvent::query()->where('name', 'call_duration')->first();
        $this->assertNotNull($durationEvent);
        $this->assertGreaterThanOrEqual(44, (int) $durationEvent->meta['seconds']);
        $this->assertLessThanOrEqual(50, (int) $durationEvent->meta['seconds']);
    }

    public function test_webrtc_js_includes_stun_fallback_pagehide_and_safe_device_switch(): void
    {
        $js = file_get_contents(resource_path('js/webrtc.js'));
        $this->assertStringContainsString("window.addEventListener('pagehide'", $js);
        $this->assertStringContainsString('readEmbeddedIceServers', $js);
        $this->assertStringContainsString('scheduleConnectTimeout', $js);
        $this->assertStringContainsString('reportConnectionFailed', $js);
        $this->assertStringNotContainsString("window.__reacquireMedia = async function () {\n    stopMedia();", $js);
    }

    public function test_seo_improvements_robots_sitemap_prompts_and_internal_links(): void
    {
        // /login is crawlable so Googlebot can honor noindex.
        $this->get('/robots.txt')->assertOk()->assertDontSee('Disallow: /login');
        $this->get('/login')->assertOk()->assertSee('noindex,nofollow', false);

        // Prompt tools have zero duplicate questions.
        $starters = array_merge(...array_values(ConversationPrompts::starters()));
        $questions = array_merge(...array_values(ConversationPrompts::questions()));
        $this->assertSame([], array_values(array_intersect($starters, $questions)));

        // Footer links /free-video-chat, /would-you-rather, /random-topic-generator, and /help (not 301-consolidated URLs).
        $this->get('/')->assertOk()
            ->assertSee('href="/free-video-chat"', false)
            ->assertSee('href="'.route('tools.rather').'"', false)
            ->assertSee('href="'.route('tools.topics').'"', false)
            ->assertSee('href="/help"', false)
            ->assertDontSee('href="/talk-to-girls-online"', false)
            ->assertDontSee('href="/one-to-one-video-chat"', false)
            ->assertDontSee('href="/video-chat-with-strangers"', false)
            ->assertDontSee('href="/make-friends-online"', false);

        // /blog lists posts only (not landing pages).
        $this->get('/blog')->assertOk()
            ->assertSee('How random video chat works')
            ->assertDontSee('Koko Meet Features');

        // Interactive tools expanded to meaningful unique depth.
        $rather = array_merge(...array_values(ConversationPrompts::rather()));
        $topics = array_merge(...array_values(ConversationPrompts::topics()));
        $this->assertGreaterThanOrEqual(36, count($rather));
        $this->assertGreaterThanOrEqual(48, count($topics));

        // Legal pages have semantic H2 subheadings.
        $this->get('/privacy')->assertOk()->assertSee('<h2>', false);
        $this->get('/terms')->assertOk()->assertSee('<h2>', false);
        $this->get('/guidelines')->assertOk()->assertSee('<h2>', false);

        // Pagination fixes: ?page=1 -> 301, ?page=999 -> 404.
        $this->get('/blog?page=1')->assertStatus(301)->assertRedirect('/blog');
        $this->get('/blog?page=999')->assertStatus(404);

        // Sitemap excludes redirected and non-self-canonical pages.
        $redirected = Content::query()->create([
            'type' => 'page',
            'title' => 'Redirected Page',
            'slug' => 'old-redirected-page',
            'body' => 'Old body',
            'status' => 'published',
            'robots_index' => true,
            'robots_follow' => true,
        ]);
        SeoRedirect::query()->create([
            'from_path' => '/old-redirected-page',
            'to_path' => '/about',
            'status_code' => 301,
            'enabled' => true,
        ]);
        SeoRedirect::forgetCache();

        $canonicalized = Content::query()->create([
            'type' => 'page',
            'title' => 'Canonical Override',
            'slug' => 'canon-override',
            'body' => 'Override body',
            'canonical' => '/about',
            'status' => 'published',
            'robots_index' => true,
            'robots_follow' => true,
        ]);

        $this->get('/sitemap.xml')->assertOk()
            ->assertDontSee($redirected->publicPath().'</loc>', false)
            ->assertDontSee($canonicalized->publicPath().'</loc>', false);

        // Article OG type emitted for blog posts.
        $this->get('/blog/how-random-video-chat-works')->assertOk()
            ->assertSee('property="og:type" content="article"', false);

        // Content::blocks() supports h3, ul, ol.
        $rich = new Content(['body' => "### Heading 3\n\n- Alpha\n- Beta\n\n1. First\n2. Second"]);
        $types = array_column($rich->blocks(), 'type');
        $this->assertSame(['h3', 'ul', 'ol'], $types);
    }

    public function test_backfilled_legacy_job_cannot_duplicate_if_worker_later_runs_it(): void
    {
        $ts = Carbon::parse('2026-10-12 09:00:00', 'UTC');
        // Legacy serialized job: occurredAt=null, idempotencyKey=null.
        $legacy = new RecordAnalytics(null, 'signup_completed', ['source' => 'legacy']);
        $jobId = DB::table('jobs')->insertGetId([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => RecordAnalytics::class,
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => ['commandName' => RecordAnalytics::class, 'command' => serialize($legacy)],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $ts->getTimestamp(),
            'created_at' => $ts->getTimestamp(),
        ]);

        // Backfill inserts with deterministic key job:{id} and original timestamp.
        $this->artisan('analytics:backfill-jobs')->assertSuccessful();
        $row = AnalyticsEvent::query()->first();
        $this->assertSame('job:'.$jobId, $row->idempotency_key);
        $this->assertSame('2026-10-12', $row->created_at->toDateString());

        // Simulate a queue worker later executing the exact same legacy job row.
        $fakeQueueJob = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $fakeQueueJob->shouldReceive('getJobId')->andReturn($jobId);
        $legacy->setJob($fakeQueueJob);
        $legacy->handle();

        $this->assertSame(1, AnalyticsEvent::query()->count());
        $this->assertSame('2026-10-12', AnalyticsEvent::query()->first()->created_at->toDateString());
    }

    public function test_backfill_resumes_safely_after_interrupted_batch(): void
    {
        $ids = [];
        foreach ([
            ['2026-10-01 10:00:00', 'login'],
            ['2026-10-02 10:00:00', 'search_started'],
            ['2026-10-03 10:00:00', 'call_connected'],
        ] as [$dt, $event]) {
            $ts = Carbon::parse($dt, 'UTC');
            $job = new RecordAnalytics(null, $event, []);
            $ids[] = DB::table('jobs')->insertGetId([
                'queue' => 'default',
                'payload' => json_encode([
                    'displayName' => RecordAnalytics::class,
                    'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                    'data' => ['commandName' => RecordAnalytics::class, 'command' => serialize($job)],
                ]),
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => $ts->getTimestamp(),
                'created_at' => $ts->getTimestamp(),
            ]);
        }

        // First partial run processes only job #1.
        $this->artisan('analytics:backfill-jobs --max-jobs=1')->assertSuccessful();
        $this->assertSame(1, AnalyticsEvent::query()->count());

        // Resume strictly after job #1 processes #2 and #3 cleanly.
        $this->artisan('analytics:backfill-jobs --after-id='.$ids[0])->assertSuccessful();
        $this->assertSame(3, AnalyticsEvent::query()->count());
        $this->assertSame(3, DB::table('jobs')->count());
        $this->assertSame(['login', 'search_started', 'call_connected'], AnalyticsEvent::query()->orderBy('created_at')->pluck('name')->all());
    }

    public function test_backfill_rejects_malformed_and_disallowed_serialized_payloads(): void
    {
        $now = Carbon::now('UTC')->getTimestamp();

        // 1. Corrupt JSON payload
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => '{not-valid-json',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $now,
            'created_at' => $now,
        ]);

        // 2. Disallowed class inside serialized command (stdClass must NOT hydrate)
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => RecordAnalytics::class,
                'data' => ['command' => serialize((object) ['evil' => 'payload'])],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $now,
            'created_at' => $now,
        ]);

        // 3. Garbage serialized command
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => RecordAnalytics::class,
                'data' => ['command' => 'O:99:"NonExistentClass":0:{}'],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $now,
            'created_at' => $now,
        ]);

        $this->artisan('analytics:backfill-jobs')
            ->expectsOutputToContain('Malformed payloads')
            ->assertFailed();
        $this->assertSame(0, AnalyticsEvent::query()->count());
        $this->assertSame(3, DB::table('jobs')->count());
    }

    public function test_analytics_recorder_normalizes_duplicates_and_sets_idempotency_keys(): void
    {
        $recorder = app(AnalyticsRecorder::class);
        $recorder->track(null, 'landing_page_view');
        $recorder->track(null, 'find_stranger');
        $recorder->track(null, 'match_search_started');
        $recorder->track(null, 'connection_connected');
        $recorder->track(null, 'next_clicked');
        $recorder->track(null, 'report_submitted');
        $recorder->track(null, 'block_submitted');
        $this->assertSame(0, AnalyticsEvent::query()->count());

        $recorder->track(null, 'registration', [], Carbon::parse('2026-12-01 12:00:00', 'UTC'), 'reg-key-1');
        $recorder->track(null, 'signup_completed', [], Carbon::parse('2026-12-01 12:00:00', 'UTC'), 'reg-key-1');

        $this->assertSame(1, AnalyticsEvent::query()->count());
        $event = AnalyticsEvent::query()->first();
        $this->assertSame('signup_completed', $event->name);
        $this->assertSame('reg-key-1', $event->idempotency_key);
        $this->assertSame('2026-12-01', $event->created_at->toDateString());
    }

    public function test_backfill_dry_run_reports_exact_insert_or_ignore_counters(): void
    {
        $ts = Carbon::parse('2026-11-05 10:00:00', 'UTC')->getTimestamp();

        // Pre-existing row already in analytics_events.
        AnalyticsEvent::query()->create([
            'user_id' => null,
            'name' => 'login',
            'idempotency_key' => 'already-key',
            'created_at' => Carbon::createFromTimestampUTC($ts),
        ]);

        // 1. Already processed DB key
        $lastId = DB::table('jobs')->insertGetId([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => RecordAnalytics::class,
                'data' => ['command' => serialize(new RecordAnalytics(null, 'login', [], null, 'already-key'))],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $ts,
            'created_at' => $ts,
        ]);

        // 2 & 3. Two eligible jobs sharing the same idempotency key in the SAME batch (1 insert, 1 in-batch dup)
        foreach ([1, 2] as $i) {
            $lastId = DB::table('jobs')->insertGetId([
                'queue' => 'default',
                'payload' => json_encode([
                    'displayName' => RecordAnalytics::class,
                    'data' => ['command' => serialize(new RecordAnalytics(null, 'call_connected', [], null, 'dup-batch-key'))],
                ]),
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => $ts,
                'created_at' => $ts,
            ]);
        }

        // 4. Fresh eligible job
        $lastId = DB::table('jobs')->insertGetId([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => RecordAnalytics::class,
                'data' => ['command' => serialize(new RecordAnalytics(null, 'search_started', [], null, 'fresh-key'))],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $ts,
            'created_at' => $ts,
        ]);

        // 5. Filtered landing_page_view (--skip-landing)
        $lastId = DB::table('jobs')->insertGetId([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => RecordAnalytics::class,
                'data' => ['command' => serialize(new RecordAnalytics(null, 'landing_page_view', [], null, 'landing-key'))],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $ts,
            'created_at' => $ts,
        ]);

        // 6. Non-analytics job class
        $lastId = DB::table('jobs')->insertGetId([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => 'App\\Jobs\\SomeOtherJob',
                'data' => ['command' => ''],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $ts,
            'created_at' => $ts,
        ]);

        // 7. Malformed payload
        $lastId = DB::table('jobs')->insertGetId([
            'queue' => 'default',
            'payload' => '{corrupt',
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $ts,
            'created_at' => $ts,
        ]);

        // Dry run must report exact breakdown matching insertOrIgnore behavior without writing anything.
        $this->artisan('analytics:backfill-jobs --skip-landing --dry-run --chunk=10')
            ->expectsTable(['Metric', 'Value'], [
                ['Total inspected', 7],
                ['Eligible analytics jobs', 4],
                ['Would insert', 2],
                ['Already processed (DB)', 1],
                ['In-batch duplicates', 1],
                ['Skipped (non-analytics)', 1],
                ['Skipped (landing filter)', 1],
                ['Malformed payloads', 1],
                ['Last inspected job ID', $lastId],
                ['Earliest recovered date (UTC)', '2026-11-05'],
                ['Latest recovered date (UTC)', '2026-11-05'],
            ])
            ->assertFailed();
        $this->assertSame(1, AnalyticsEvent::query()->count());

        // Real run must match dry run's exact counters: 2 inserted, 1 already processed, 1 in-batch dup.
        $this->artisan('analytics:backfill-jobs --skip-landing --chunk=10')
            ->expectsTable(['Metric', 'Value'], [
                ['Total inspected', 7],
                ['Eligible analytics jobs', 4],
                ['Inserted', 2],
                ['Already processed (DB)', 1],
                ['In-batch duplicates', 1],
                ['Skipped (non-analytics)', 1],
                ['Skipped (landing filter)', 1],
                ['Malformed payloads', 1],
                ['Last inspected job ID', $lastId],
                ['Earliest recovered date (UTC)', '2026-11-05'],
                ['Latest recovered date (UTC)', '2026-11-05'],
            ])
            ->assertFailed();
        $this->assertSame(3, AnalyticsEvent::query()->count());
        $this->assertSame(7, DB::table('jobs')->count());
    }

    public function test_uninitialized_legacy_typed_properties_work_in_backfill_and_worker(): void
    {
        $ts = Carbon::parse('2026-09-29 14:22:00', 'UTC');

        // Craft an authentic pre-upgrade serialized RecordAnalytics object
        // that omits the newly added $occurredAt and $idempotencyKey properties.
        $legacySerialized = 'O:24:"App\\Jobs\\RecordAnalytics":3:{'
            .'s:6:"userId";N;'
            .'s:4:"name";s:16:"signup_completed";'
            .'s:4:"meta";a:1:{s:4:"path";s:12:"/auth/google";}'
            .'}';

        $jobId = DB::table('jobs')->insertGetId([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => RecordAnalytics::class,
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => ['commandName' => RecordAnalytics::class, 'command' => $legacySerialized],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $ts->getTimestamp(),
            'created_at' => $ts->getTimestamp(),
        ]);

        // 1. Backfill handles uninitialized typed properties without throwing and preserves timestamp.
        $this->artisan('analytics:backfill-jobs')->assertSuccessful();
        $this->assertSame(1, AnalyticsEvent::query()->count());
        $event = AnalyticsEvent::query()->first();
        $this->assertSame('job:'.$jobId, $event->idempotency_key);
        $this->assertSame('signup_completed', $event->name);
        $this->assertSame('2026-09-29 14:22:00', $event->created_at->utc()->format('Y-m-d H:i:s'));

        // 2. Worker execution of the same legacy uninitialized job does not throw or duplicate.
        $unserialized = unserialize($legacySerialized, ['allowed_classes' => [RecordAnalytics::class]]);
        $this->assertInstanceOf(RecordAnalytics::class, $unserialized);
        $this->assertFalse(isset($unserialized->occurredAt));
        $this->assertFalse(isset($unserialized->idempotencyKey));

        $fakeQueueJob = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $fakeQueueJob->shouldReceive('getJobId')->andReturn($jobId);
        $unserialized->setJob($fakeQueueJob);
        $unserialized->handle();

        $this->assertSame(1, AnalyticsEvent::query()->count());
        $this->assertSame('2026-09-29 14:22:00', AnalyticsEvent::query()->first()->created_at->utc()->format('Y-m-d H:i:s'));

        // 3. Direct worker run on a fresh uninitialized legacy job also succeeds and preserves jobs.created_at.
        $ts2 = Carbon::parse('2026-10-02 07:45:00', 'UTC');
        $jobId2 = DB::table('jobs')->insertGetId([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => RecordAnalytics::class,
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => ['commandName' => RecordAnalytics::class, 'command' => $legacySerialized],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $ts2->getTimestamp(),
            'created_at' => $ts2->getTimestamp(),
        ]);
        $unserialized2 = unserialize($legacySerialized, ['allowed_classes' => [RecordAnalytics::class]]);
        $fakeQueueJob2 = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $fakeQueueJob2->shouldReceive('getJobId')->andReturn($jobId2);
        $unserialized2->setJob($fakeQueueJob2);
        $unserialized2->handle();

        $event2 = AnalyticsEvent::query()->where('idempotency_key', 'job:'.$jobId2)->first();
        $this->assertNotNull($event2);
        $this->assertSame('2026-10-02 07:45:00', $event2->created_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(2, AnalyticsEvent::query()->count());
    }

    public function test_legacy_serialized_job_missing_meta_userid_and_name_is_handled_safely(): void
    {
        $ts = Carbon::parse('2026-09-28 11:10:00', 'UTC');

        // 1. Missing $meta, $occurredAt, $idempotencyKey, AND $userId (only $name present).
        $minimalValid = 'O:24:"App\\Jobs\\RecordAnalytics":1:{'
            .'s:4:"name";s:5:"login";'
            .'}';
        $validJobId = DB::table('jobs')->insertGetId([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => RecordAnalytics::class,
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => ['commandName' => RecordAnalytics::class, 'command' => $minimalValid],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $ts->getTimestamp(),
            'created_at' => $ts->getTimestamp(),
        ]);

        // 2. Missing $name completely — must be counted as malformed, never crash.
        $missingName = 'O:24:"App\\Jobs\\RecordAnalytics":0:{}';
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode([
                'displayName' => RecordAnalytics::class,
                'job' => 'Illuminate\\Queue\\CallQueuedHandler@call',
                'data' => ['commandName' => RecordAnalytics::class, 'command' => $missingName],
            ]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => $ts->getTimestamp(),
            'created_at' => $ts->getTimestamp(),
        ]);

        // Dry run must NOT crash and must report 1 eligible + 1 malformed.
        $this->artisan('analytics:backfill-jobs --dry-run')
            ->expectsOutputToContain('Malformed payloads')
            ->assertFailed();
        $this->assertSame(0, AnalyticsEvent::query()->count());

        // Real backfill inserts the valid minimal job with null meta/user_id and original timestamp.
        $this->artisan('analytics:backfill-jobs')->assertFailed();
        $this->assertSame(1, AnalyticsEvent::query()->count());
        $event = AnalyticsEvent::query()->first();
        $this->assertSame('job:'.$validJobId, $event->idempotency_key);
        $this->assertSame('login', $event->name);
        $this->assertNull($event->user_id);
        $this->assertNull($event->meta);
        $this->assertSame('2026-09-28 11:10:00', $event->created_at->utc()->format('Y-m-d H:i:s'));

        // Worker execution on both legacy payloads must not throw or duplicate.
        $workerValid = unserialize($minimalValid, ['allowed_classes' => [RecordAnalytics::class]]);
        $fakeJob = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $fakeJob->shouldReceive('getJobId')->andReturn($validJobId);
        $workerValid->setJob($fakeJob);
        $workerValid->handle();
        $this->assertSame(1, AnalyticsEvent::query()->count());

        $workerInvalid = unserialize($missingName, ['allowed_classes' => [RecordAnalytics::class]]);
        $workerInvalid->handle();
        $this->assertSame(1, AnalyticsEvent::query()->count());
    }
}
