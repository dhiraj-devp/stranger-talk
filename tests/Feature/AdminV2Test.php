<?php

namespace Tests\Feature;

use App\Models\AnalyticsEvent;
use App\Models\Content;
use App\Models\DailyMetric;
use App\Models\MatchEvent;
use App\Models\Report;
use App\Models\SiteSetting;
use App\Models\User;
use App\Models\VideoMatch;
use App\Services\AdminMetrics;
use App\Services\AnalyticsRollup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AdminV2Test extends TestCase
{
    use RefreshDatabase;

    private function makeStaff(string $role): User
    {
        $user = User::factory()->create();
        $user->forceFill([
            'role' => $role,
            'is_admin' => $role === 'admin',
        ])->save();

        return $user;
    }

    public function test_simplified_sidebar_respects_role_boundaries(): void
    {
        $admin = $this->makeStaff('admin');
        $moderator = $this->makeStaff('moderator');
        $analyst = $this->makeStaff('analyst');

        $this->actingAs($admin)->get('/admin')
            ->assertOk()
            ->assertSee('Dashboard')
            ->assertSee('Users')
            ->assertSee('Analytics')
            ->assertSee('Safety')
            ->assertSee('Administration')
            ->assertSee('Funnel &amp; retention', false)
            ->assertSee('Matching &amp; calls', false);

        $this->actingAs($moderator)->get('/admin')
            ->assertOk()
            ->assertSee('Dashboard')
            ->assertSee('Users')
            ->assertSee('Safety')
            ->assertDontSee('Administration');

        $this->actingAs($analyst)->get('/admin/analytics')
            ->assertOk()
            ->assertSee('Analytics')
            ->assertDontSee('Administration')
            ->assertDontSee('Report queue')
            ->assertDontSee('All users');
    }

    public function test_dashboard_kpis_alerts_csp_safety_and_cache_invalidation(): void
    {
        $admin = $this->makeStaff('admin');
        $u1 = User::factory()->create();
        $u2 = User::factory()->create();

        // Pending underage report -> critical alert.
        $report = Report::query()->create([
            'reporter_id' => $u1->id,
            'reported_user_id' => $u2->id,
            'reason' => 'underage',
            'description' => 'looks underage',
            'status' => Report::PENDING,
        ]);

        // Stale waiting match (>5m) -> warning alert.
        $stale = VideoMatch::query()->create([
            'user_one_id' => $u1->id,
            'user_one_token' => 'stale-1',
            'status' => VideoMatch::WAITING,
            'signal' => [],
        ]);
        VideoMatch::query()->where('id', $stale->id)->update(['updated_at' => now()->subMinutes(10)]);

        // Low connect rate across 6 distinct matches: 2 connected, 4 failed (33%).
        foreach (range(1, 2) as $i) {
            $m = VideoMatch::query()->create([
                'user_one_id' => $u1->id,
                'user_two_id' => $u2->id,
                'user_one_token' => 'ok-'.$i,
                'user_two_token' => 'okp-'.$i,
                'status' => VideoMatch::ENDED,
                'signal' => [],
            ]);
            MatchEvent::write($m->id, $u1->id, MatchEvent::CONNECTED);
            MatchEvent::write($m->id, $u2->id, MatchEvent::CONNECTED); // duplicate peer signal
        }
        foreach (range(1, 4) as $i) {
            $m = VideoMatch::query()->create([
                'user_one_id' => $u1->id,
                'user_two_id' => $u2->id,
                'user_one_token' => 'fail-'.$i,
                'user_two_token' => 'failp-'.$i,
                'status' => VideoMatch::FAILED,
                'signal' => [],
            ]);
            MatchEvent::write($m->id, $u1->id, MatchEvent::FAILED);
            MatchEvent::write($m->id, $u2->id, MatchEvent::FAILED); // duplicate peer signal
        }

        // robots_disallow_all -> critical alert.
        $site = SiteSetting::current();
        $site->forceFill(['robots_disallow_all' => true])->save();
        SiteSetting::forgetCache();

        $response = $this->actingAs($admin)->get('/admin')
            ->assertOk()
            ->assertSee('Alert center')
            ->assertSee('1 pending underage report')
            ->assertSee('Site-wide crawler block enabled')
            ->assertSee('Low connect rate (33%)')
            ->assertSee('1 stale match open')
            ->assertSee('Growth trend (7 days)')
            ->assertSee('Matching performance (7 days)')
            ->assertDontSee('style="', false);

        $this->assertTrue(Cache::has(AdminMetrics::DASHBOARD_CACHE_KEY));

        // Resolving report immediately invalidates cached dashboard stats.
        $this->actingAs($admin)->post('/admin/reports/'.$report->id, [
            'status' => Report::RESOLVED,
            'moderator_notes' => 'handled',
        ])->assertRedirect();

        $this->assertFalse(Cache::has(AdminMetrics::DASHBOARD_CACHE_KEY));
        $this->assertSame(0, app(AdminMetrics::class)->dashboardStats()['pending_reports']);
    }

    public function test_consolidated_analytics_sections_and_legacy_aliases_work(): void
    {
        $analyst = $this->makeStaff('analyst');

        foreach (['overview', 'traffic', 'funnel', 'calls', 'moderation', 'acquisition', 'geography', 'devices', 'content'] as $section) {
            $this->actingAs($analyst)->get('/admin/analytics/'.$section)
                ->assertOk()
                ->assertDontSee('style="', false);
            $this->actingAs($analyst)->get('/admin/analytics/'.$section.'/export')
                ->assertOk();
        }
    }

    public function test_retention_d1_d7_d30_and_first_vs_returning_tracking(): void
    {
        $admin = $this->makeStaff('admin');
        $today = now()->startOfDay()->addHours(10);

        // Cohort users created 0, 1, 7, and 30 days ago.
        $newToday = User::factory()->create(['created_at' => $today]);
        $d1User = User::factory()->create(['created_at' => $today->copy()->subDay()]);
        $d1Miss = User::factory()->create(['created_at' => $today->copy()->subDay()]);
        $d7User = User::factory()->create(['created_at' => $today->copy()->subDays(7)]);
        $d30User = User::factory()->create(['created_at' => $today->copy()->subDays(30)]);

        foreach ([$newToday, $d1User, $d7User, $d30User] as $active) {
            AnalyticsEvent::query()->create([
                'user_id' => $active->id,
                'name' => 'login',
                'created_at' => $today,
            ]);
        }

        // Keep $d1Miss inactive today so D1 retention is 1/2 = 50%.
        $this->assertNotNull($d1Miss->id);

        app(AnalyticsRollup::class)->day($today);

        $date = $today->toDateString();
        $val = fn (string $metric) => (int) DailyMetric::query()->whereDate('date', $date)->where('metric', $metric)->value('value');

        $this->assertSame(4, $val('dau'));
        $this->assertSame(1, $val('first_session_users'));
        $this->assertSame(3, $val('returning_users'));
        $this->assertSame(1, $val('retention_d1'));
        $this->assertSame(2, $val('retention_cohort_d1'));
        $this->assertSame(1, $val('retention_d7'));
        $this->assertSame(1, $val('retention_cohort_d7'));
        $this->assertSame(1, $val('retention_d30'));
        $this->assertSame(1, $val('retention_cohort_d30'));

        $this->actingAs($admin)->get('/admin/analytics/funnel?from='.$date.'&to='.$date)
            ->assertOk()
            ->assertSee('Activation funnel')
            ->assertSee('First-session vs returning')
            ->assertSee('Cohort retention (D1 / D7 / D30)')
            ->assertSee('50%')
            ->assertSee('100%')
            ->assertSee('Tracking gaps:');
    }

    public function test_matching_diagnostics_and_failure_breakdown(): void
    {
        $admin = $this->makeStaff('admin');
        $a = User::factory()->create();
        $b = User::factory()->create();

        $connectedMatch = VideoMatch::query()->create([
            'user_one_id' => $a->id,
            'user_two_id' => $b->id,
            'user_one_token' => 'c-1',
            'user_two_token' => 'c-2',
            'status' => VideoMatch::ENDED,
            'end_reason' => 'next',
            'created_at' => now()->subSeconds(120),
            'connected_at' => now()->subSeconds(110),
            'ended_at' => now()->subSeconds(50),
            'signal' => [],
        ]);
        MatchEvent::write($connectedMatch->id, $a->id, MatchEvent::CONNECTED);
        MatchEvent::write($connectedMatch->id, $a->id, MatchEvent::FAILED);
        MatchEvent::write($connectedMatch->id, $a->id, MatchEvent::TIMEOUT);

        AnalyticsEvent::query()->create(['user_id' => $a->id, 'name' => 'search_started', 'created_at' => now()]);
        AnalyticsEvent::query()->create(['user_id' => $a->id, 'name' => 'search_started', 'created_at' => now()]);
        AnalyticsEvent::query()->create(['user_id' => $a->id, 'name' => 'queue_left', 'created_at' => now()]);

        $this->actingAs($admin)->get('/admin/analytics/calls')
            ->assertOk()
            ->assertSee('Match status breakdown')
            ->assertSee('End reasons')
            ->assertSee('Lifecycle &amp; failure diagnostics', false)
            ->assertSee('50%')
            ->assertSee('Tracking gap:');
    }

    public function test_audit_bug_fixes_across_reports_settings_users_and_seo(): void
    {
        $admin = $this->makeStaff('admin');
        $mod = $this->makeStaff('moderator');
        $member = User::factory()->create();

        // 1. Report queue includes 'underage' reason filter and filters accurately.
        Report::query()->create([
            'reporter_id' => $admin->id,
            'reported_user_id' => $member->id,
            'reason' => 'underage',
            'description' => 'underage-match-desc',
            'status' => Report::PENDING,
        ]);
        Report::query()->create([
            'reporter_id' => $admin->id,
            'reported_user_id' => $member->id,
            'reason' => 'spam',
            'description' => 'filtered-out-spam-desc',
            'status' => Report::PENDING,
        ]);

        $this->actingAs($mod)->get('/admin/reports?reason=underage')
            ->assertOk()
            ->assertSee('value="underage"', false)
            ->assertSee('underage-match-desc')
            ->assertDontSee('filtered-out-spam-desc');

        // 2. Settings exposes chat_read, pulse, and api rate-limit inputs.
        $this->actingAs($admin)->get('/admin/settings')
            ->assertOk()
            ->assertSee('name="limits[chat_read]"', false)
            ->assertSee('name="limits[pulse]"', false)
            ->assertSee('name="limits[api]"', false);

        // 3. Delete account form is hidden from moderators, visible to admins (for other users).
        $this->actingAs($mod)->get('/admin/users/'.$member->id)
            ->assertOk()
            ->assertDontSee('Delete account');

        $this->actingAs($admin)->get('/admin/users/'.$member->id)
            ->assertOk()
            ->assertSee('Delete account');

        // 4. Users list renders summary cards and report badge count.
        $this->actingAs($mod)->get('/admin/users')
            ->assertOk()
            ->assertSee('Online (2m)')
            ->assertSee('Reports');

        // 5. Bans list renders summary cards.
        $this->actingAs($mod)->get('/admin/bans')
            ->assertOk()
            ->assertSee('Permanent')
            ->assertSee('Expired');

        // 6. SEO settings file accept omits image/svg+xml.
        $this->actingAs($admin)->get('/admin/seo/settings')
            ->assertOk()
            ->assertDontSee('image/svg+xml', false);

        // 7. Content CMS supports FAQ and Glossary filter tabs.
        Content::query()->create([
            'type' => 'glossary',
            'title' => 'Glossary Entry',
            'slug' => 'glossary-entry-test',
            'body' => 'Term | Meaning',
            'status' => 'published',
            'robots_index' => true,
            'robots_follow' => true,
        ]);
        Content::query()->create([
            'type' => 'page',
            'title' => 'Ordinary Page',
            'slug' => 'ordinary-page-test',
            'body' => 'Body',
            'status' => 'published',
            'robots_index' => true,
            'robots_follow' => true,
        ]);

        $this->actingAs($admin)->get('/admin/content?type=glossary')
            ->assertOk()
            ->assertSee('Glossary')
            ->assertSee('FAQ')
            ->assertSee('Glossary Entry')
            ->assertDontSee('Ordinary Page');
    }

    public function test_pending_jobs_backlog_triggers_safe_backfill_alert(): void
    {
        $admin = $this->makeStaff('admin');
        $rows = [];
        $now = now()->timestamp;
        for ($i = 0; $i < 105; $i++) {
            $rows[] = [
                'queue' => 'default',
                'payload' => '{}',
                'attempts' => 0,
                'reserved_at' => null,
                'available_at' => $now,
                'created_at' => $now,
            ];
        }
        DB::table('jobs')->insert($rows);

        $this->actingAs($admin)->get('/admin')
            ->assertOk()
            ->assertSee('105 pending queue jobs')
            ->assertSee('safe backfill command');
    }

    public function test_match_events_are_deduplicated_and_funnel_pairs_match_level(): void
    {
        $admin = $this->makeStaff('admin');
        $a = User::factory()->create();
        $b = User::factory()->create();
        $today = now()->startOfDay()->addHours(9);

        $match = VideoMatch::query()->create([
            'user_one_id' => $a->id,
            'user_two_id' => $b->id,
            'user_one_token' => 'dedup-1',
            'user_two_token' => 'dedup-2',
            'status' => VideoMatch::ENDED,
            'created_at' => $today,
            'connected_at' => $today->copy()->addSeconds(5),
            'ended_at' => $today->copy()->addSeconds(45),
            'signal' => [],
        ]);

        // Duplicate peer signals for the SAME match must count as 1 connected, 1 failed.
        MatchEvent::write($match->id, $a->id, MatchEvent::CONNECTED);
        MatchEvent::write($match->id, $b->id, MatchEvent::CONNECTED);
        MatchEvent::write($match->id, $a->id, MatchEvent::FAILED);
        MatchEvent::write($match->id, $b->id, MatchEvent::FAILED);
        MatchEvent::write($match->id, $a->id, MatchEvent::FAILED);

        $diag = app(AdminMetrics::class)->matchingDiagnostics($today, $today);
        $this->assertSame(1, $diag['connected']);
        $this->assertSame(1, $diag['failed']);
        $this->assertSame(50.0, $diag['connect_rate']);

        // 2 participant match_found events + 1 call_connected event => 100% match-to-match connect rate.
        AnalyticsEvent::query()->create(['user_id' => $a->id, 'name' => 'match_found', 'created_at' => $today]);
        AnalyticsEvent::query()->create(['user_id' => $b->id, 'name' => 'match_found', 'created_at' => $today]);
        AnalyticsEvent::query()->create(['user_id' => $a->id, 'name' => 'call_connected', 'created_at' => $today]);

        // Repeated rollup calls must stay strictly idempotent.
        app(AnalyticsRollup::class)->day($today);
        app(AnalyticsRollup::class)->day($today);
        $this->assertSame(1, (int) DailyMetric::query()->whereDate('date', $today->toDateString())->where('metric', 'matches_paired')->value('value'));

        $this->actingAs($admin)->get('/admin/analytics/funnel?from='.$today->toDateString().'&to='.$today->toDateString())
            ->assertOk()
            ->assertSee('Unique matches paired')
            ->assertSee('2 participant match_found events')
            ->assertSee('100%');
    }

    public function test_multiday_overview_uses_avg_dau_and_skips_future_rollups(): void
    {
        $admin = $this->makeStaff('admin');
        $user = User::factory()->create();
        $yesterday = now()->subDay()->startOfDay()->addHours(12);
        $today = now()->startOfDay()->addHours(12);

        AnalyticsEvent::query()->create(['user_id' => $user->id, 'name' => 'login', 'created_at' => $yesterday]);
        AnalyticsEvent::query()->create(['user_id' => $user->id, 'name' => 'login', 'created_at' => $today]);

        app(AnalyticsRollup::class)->day($yesterday);
        app(AnalyticsRollup::class)->day($today);

        // Multi-day window shows Avg DAU (1), not summed user-days (2).
        $this->actingAs($admin)->get('/admin/analytics/overview?from='.$yesterday->toDateString().'&to='.$today->toDateString())
            ->assertOk()
            ->assertSee('Avg DAU')
            ->assertSee('<strong>1</strong>', false);

        // Future dates must not generate future daily_metrics rows.
        $future = now()->addDays(5)->toDateString();
        $this->actingAs($admin)->get('/admin/analytics/overview?from='.$today->toDateString().'&to='.$future)
            ->assertOk();

        $this->assertSame(0, DailyMetric::query()->whereDate('date', '>', $today->toDateString())->count());
    }

    public function test_zero_data_dashboard_and_analytics_render_cleanly(): void
    {
        $admin = $this->makeStaff('admin');

        $this->actingAs($admin)->get('/admin')
            ->assertOk()
            ->assertSee('—')
            ->assertDontSee('Low connect rate');

        foreach (['overview', 'traffic', 'funnel', 'calls', 'moderation'] as $section) {
            $this->actingAs($admin)->get('/admin/analytics/'.$section)
                ->assertOk()
                ->assertDontSee('NaN')
                ->assertDontSee('DivisionByZero');
        }
    }

    public function test_enabling_robots_disallow_all_requires_confirmation_and_fresh_google_step_up(): void
    {
        $admin = $this->makeStaff('admin');
        config(['services.google.client_id' => 'test-client']);

        $basePayload = [
            'site_name' => 'Koko Meet',
            'default_title' => 'Koko Meet',
            'default_description' => 'Safe default description',
            'theme_color' => '#7c3aed',
            'language' => 'en',
            'locale' => 'en_IN',
            'timezone' => 'UTC',
            'primary_color' => '#7c3aed',
            'secondary_color' => '#a78bfa',
        ];

        // 1. Ordinary SEO settings do NOT require Google step-up.
        $this->actingAs($admin)
            ->post('/admin/seo/settings', $basePayload)
            ->assertRedirect()
            ->assertSessionHas('status', 'Site settings saved.');

        // 2. Enabling robots_disallow_all without BLOCK SITE fails validation first.
        $this->actingAs($admin)
            ->post('/admin/seo/settings', $basePayload + ['robots_disallow_all' => '1'])
            ->assertSessionHasErrors('robots_confirm');
        $this->assertFalse((bool) SiteSetting::current()->robots_disallow_all);

        // 3. Enabling robots_disallow_all with BLOCK SITE but stale Google session redirects to step-up.
        $this->actingAs($admin)
            ->from('/admin/seo/settings')
            ->post('/admin/seo/settings', $basePayload + [
                'robots_disallow_all' => '1',
                'robots_confirm' => 'BLOCK SITE',
            ])
            ->assertRedirect(route('auth.google.stepup'));
        $this->assertSame(url('/admin/seo/settings'), session('url.intended'));
        $this->assertFalse((bool) SiteSetting::current()->fresh()->robots_disallow_all);

        // 4. Fresh Google session + BLOCK SITE succeeds.
        $this->actingAs($admin)
            ->withSession(['google_authenticated_at' => now()->getTimestamp()])
            ->post('/admin/seo/settings', $basePayload + [
                'robots_disallow_all' => '1',
                'robots_confirm' => 'BLOCK SITE',
            ])
            ->assertRedirect()
            ->assertSessionHas('status', 'Site settings saved.');
        $this->assertTrue((bool) SiteSetting::current()->fresh()->robots_disallow_all);

        // 5. Ordinary save while robots_disallow_all is already enabled does NOT force step-up again.
        $this->actingAs($admin)
            ->withSession(['google_authenticated_at' => now()->subDay()->getTimestamp()])
            ->post('/admin/seo/settings', array_merge($basePayload, [
                'default_title' => 'Updated Title',
                'robots_disallow_all' => '1',
                'robots_confirm' => 'BLOCK SITE',
            ]))
            ->assertRedirect()
            ->assertSessionHas('status', 'Site settings saved.');
        $this->assertSame('Updated Title', SiteSetting::current()->fresh()->default_title);

        // 6. Disabling robots_disallow_all does NOT require step-up or BLOCK SITE.
        $this->actingAs($admin)
            ->withSession(['google_authenticated_at' => now()->subDay()->getTimestamp()])
            ->post('/admin/seo/settings', $basePayload)
            ->assertRedirect()
            ->assertSessionHas('status', 'Site settings saved.');
        $this->assertFalse((bool) SiteSetting::current()->fresh()->robots_disallow_all);
    }

    public function test_analytics_rollup_respects_cache_lock_for_concurrent_runs(): void
    {
        $today = now()->startOfDay()->addHours(8);
        $dateString = $today->toDateString();

        $lock = Cache::lock('analytics.rollup.lock.'.$dateString, 30);
        $this->assertTrue($lock->get());

        try {
            app(AnalyticsRollup::class)->day($today);
            $this->assertSame(0, DailyMetric::query()->whereDate('date', $dateString)->count());
        } finally {
            $lock->release();
        }

        app(AnalyticsRollup::class)->day($today);
        $this->assertGreaterThan(0, DailyMetric::query()->whereDate('date', $dateString)->count());
    }
}
