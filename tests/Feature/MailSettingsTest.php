<?php

namespace Tests\Feature;

use App\Mail\NewUserRegisteredMail;
use App\Mail\UserGreetingMail;
use App\Models\AuditLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\MailSettingsService;
use Illuminate\Encryption\Encrypter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

class MailSettingsTest extends TestCase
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

    private function mockGoogle(array $map, array $raw = ['email_verified' => true]): void
    {
        config([
            'services.google.client_id' => 'test-client',
            'services.google.client_secret' => 'test-secret',
            'services.google.redirect' => 'http://127.0.0.1:8010/auth/google/callback',
        ]);

        $provider = \Mockery::mock(\Laravel\Socialite\Contracts\Provider::class);
        $provider->shouldReceive('scopes')->andReturnSelf();
        $provider->shouldReceive('user')->andReturn((new SocialiteUser)->setRaw($raw)->map($map));
        Socialite::shouldReceive('driver')->with('google')->andReturn($provider);
    }

    private function baseMailPayload(array $overrides = []): array
    {
        return array_merge([
            'mailer' => 'smtp',
            'host' => 'smtp.hostinger.com',
            'port' => 465,
            'encryption' => 'ssl',
            'username' => 'support@kokomeet.live',
            'password' => 'SuperSecretSmtpPass!99',
            'from_address' => 'support@kokomeet.live',
            'from_name' => 'Koko Meet',
            'notify_email' => 'support@kokomeet.live',
        ], $overrides);
    }

    public function test_mail_settings_routes_are_admin_only_and_show_simplified_ui(): void
    {
        $member = $this->makeStaff('member');
        $analyst = $this->makeStaff('analyst');
        $moderator = $this->makeStaff('moderator');
        $admin = $this->makeStaff('admin');

        $this->get('/admin/mail')->assertRedirect('/login');

        foreach ([$member, $analyst, $moderator] as $user) {
            $this->actingAs($user)->get('/admin/mail')->assertForbidden();
            $this->actingAs($user)->post('/admin/mail', [])->assertForbidden();
            $this->actingAs($user)->post('/admin/mail/test', [])->assertForbidden();
        }

        $this->actingAs($admin)->get('/admin/mail')
            ->assertOk()
            ->assertSee('Delivery mode')
            ->assertSee('SMTP host')
            ->assertSee('SMTP port')
            ->assertSee('Encryption')
            ->assertSee('SMTP username')
            ->assertSee('SMTP password')
            ->assertSee('From email')
            ->assertSee('From name')
            ->assertSee('Admin notification recipient')
            ->assertSee('Save settings')
            ->assertSee('Send test email')
            ->assertSee('Log mode')
            ->assertDontSee('name="welcome_subject"', false)
            ->assertDontSee('name="welcome_back_subject"', false)
            ->assertDontSee('style="', false);
    }

    public function test_mail_settings_require_fresh_google_encrypt_preserve_and_clear_password(): void
    {
        $admin = $this->makeStaff('admin');
        config(['services.google.client_id' => 'test-client']);

        $payload = $this->baseMailPayload();

        // Stale Google session redirects to step-up before saving.
        $this->actingAs($admin)
            ->from('/admin/mail')
            ->post('/admin/mail', $payload)
            ->assertRedirect(route('auth.google.stepup'))
            ->assertSessionHasErrors('google');

        // Fresh Google session saves encrypted password.
        $this->actingAs($admin)
            ->withSession(['google_authenticated_at' => now()->getTimestamp()])
            ->post('/admin/mail', $payload)
            ->assertRedirect()
            ->assertSessionHas('status', 'Mail settings saved.');

        // Raw DB value MUST NOT contain plaintext SMTP password and must match encrypted:array cast.
        $raw = (string) DB::table('platform_settings')->value('mail_settings');
        $this->assertNotEmpty($raw);
        $this->assertStringNotContainsString('SuperSecretSmtpPass!99', $raw);
        $this->assertSame('SuperSecretSmtpPass!99', PlatformSetting::current()->mail_settings['password']);

        // UI shows SMTP configured badge and never displays password.
        $this->actingAs($admin)->get('/admin/mail')
            ->assertOk()
            ->assertSee('SMTP configured')
            ->assertSee('Saved')
            ->assertDontSee('SuperSecretSmtpPass!99');

        // Audit log must NOT contain the password.
        $audit = AuditLog::query()->where('action', 'update_mail_settings')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('SuperSecretSmtpPass!99', json_encode($audit->metadata));

        // Blank password preserves existing password & existing greeting toggles/templates.
        $payload['password'] = '';
        $payload['from_name'] = 'Koko Meet Team';
        $this->actingAs($admin)
            ->withSession(['google_authenticated_at' => now()->getTimestamp()])
            ->post('/admin/mail', $payload)
            ->assertRedirect();
        $fresh = PlatformSetting::current()->fresh()->mail_settings;
        $this->assertSame('SuperSecretSmtpPass!99', $fresh['password']);
        $this->assertSame('Koko Meet Team', $fresh['from_name']);
        $this->assertTrue((bool) $fresh['welcome_enabled']);
        $this->assertTrue((bool) $fresh['welcome_back_enabled']);

        // Explicit clear removes password and flips status to SMTP password missing.
        $payload['clear_password'] = '1';
        $this->actingAs($admin)
            ->withSession(['google_authenticated_at' => now()->getTimestamp()])
            ->post('/admin/mail', $payload)
            ->assertRedirect();
        $this->assertSame('', PlatformSetting::current()->fresh()->mail_settings['password']);
        $this->actingAs($admin)->get('/admin/mail')
            ->assertOk()
            ->assertSee('SMTP password missing');
    }

    public function test_corrupted_payload_and_app_key_mismatch_recover_cleanly(): void
    {
        $admin = $this->makeStaff('admin');
        $service = app(MailSettingsService::class);
        PlatformSetting::current();

        // 1. Corrupted payload does not crash resolved() / apply() or /admin/mail.
        DB::table('platform_settings')->update(['mail_settings' => 'not-valid-encrypted-data']);
        $service->forgetCache();
        $service->apply(); // must not throw
        $this->assertTrue($service->resolved()['decrypt_failed']);

        $this->actingAs($admin)->get('/admin/mail')
            ->assertOk()
            ->assertSee('could not be decrypted');

        $this->actingAs($admin)
            ->post('/admin/mail', $this->baseMailPayload())
            ->assertRedirect()
            ->assertSessionHas('status', 'Mail settings saved.');
        $this->assertFalse($service->resolved()['decrypt_failed']);
        $this->assertSame('SuperSecretSmtpPass!99', PlatformSetting::current()->fresh()->mail_settings['password']);

        // 2. APP_KEY mismatch recovers cleanly without 500 error.
        $oldEncrypter = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $foreignCiphertext = $oldEncrypter->encryptString(json_encode($this->baseMailPayload()));
        DB::table('platform_settings')->update(['mail_settings' => $foreignCiphertext]);
        $service->forgetCache();

        $this->assertTrue($service->resolved()['decrypt_failed']);
        $this->actingAs($admin)->get('/admin/mail')
            ->assertOk()
            ->assertSee('could not be decrypted');

        $this->actingAs($admin)
            ->post('/admin/mail', $this->baseMailPayload(['password' => 'RotatedKeyPass!1']))
            ->assertRedirect()
            ->assertSessionHas('status', 'Mail settings saved.');
        $this->assertSame('RotatedKeyPass!1', json_decode(Crypt::decryptString((string) DB::table('platform_settings')->value('mail_settings')), true)['password']);
    }

    public function test_google_signup_and_login_succeed_even_when_smtp_fails(): void
    {
        $service = app(MailSettingsService::class);
        $service->saveRaw(PlatformSetting::current(), [
            'mailer' => 'smtp',
            'host' => 'smtp.hostinger.com',
            'port' => 465,
            'encryption' => 'ssl',
            'username' => 'support@kokomeet.live',
            'password' => 'TopSecretPass',
            'from_address' => 'support@kokomeet.live',
            'from_name' => 'Koko Meet',
            'notify_new_registration' => true,
            'notify_email' => 'support@kokomeet.live',
            'welcome_enabled' => true,
            'welcome_back_enabled' => true,
        ]);

        Mail::shouldReceive('purge')->andReturnNull();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP down for TopSecretPass'));

        // New registration still succeeds and authenticates.
        $this->mockGoogle([
            'id' => 'gid-outage-1',
            'email' => 'resilient@example.com',
            'name' => 'Resilient User',
        ]);
        $this->get('/auth/google/callback')->assertRedirect('/profile/setup');
        $this->assertAuthenticated();
        $user = User::query()->where('email', 'resilient@example.com')->first();
        $this->assertNotNull($user);

        // Complete profile and test returning login still succeeds when SMTP is down.
        $user->forceFill(['gender' => 'other', 'country_code' => 'IN'])->save();
        auth()->logout();
        $this->mockGoogle([
            'id' => 'gid-outage-1',
            'email' => 'resilient@example.com',
            'name' => 'Resilient User',
        ]);
        $this->get('/auth/google/callback')->assertRedirect('/home');
        $this->assertAuthenticatedAs($user);
    }

    public function test_google_signup_and_login_send_expected_instant_emails_and_escape_html(): void
    {
        Mail::fake();
        $service = app(MailSettingsService::class);
        $service->saveRaw(PlatformSetting::current(), [
            'mailer' => 'smtp',
            'host' => 'smtp.hostinger.com',
            'port' => 465,
            'encryption' => 'ssl',
            'username' => 'support@kokomeet.live',
            'password' => 'secret',
            'from_address' => 'support@kokomeet.live',
            'from_name' => 'Koko Meet',
            'notify_new_registration' => true,
            'notify_email' => 'support@kokomeet.live',
            'welcome_enabled' => true,
            'welcome_back_enabled' => true,
        ]);

        // 1. First-time signup sends admin alert + welcome synchronously.
        $this->mockGoogle([
            'id' => 'gid-mail-1',
            'email' => 'first@example.com',
            'name' => 'Asha Patel',
        ]);
        $this->get('/auth/google/callback')->assertRedirect('/profile/setup');

        Mail::assertSent(NewUserRegisteredMail::class, fn ($m) => $m->hasTo('support@kokomeet.live') && $m->user->email === 'first@example.com');
        Mail::assertSent(UserGreetingMail::class, fn ($m) => $m->hasTo('first@example.com') && str_contains($m->mailSubject, 'Welcome to Koko Meet'));
        Mail::assertSentCount(2);
        Mail::assertNotQueued(NewUserRegisteredMail::class);
        Mail::assertNotQueued(UserGreetingMail::class);

        // 2. Returning login sends welcome-back only.
        auth()->logout();
        Mail::fake();
        $this->mockGoogle([
            'id' => 'gid-mail-1',
            'email' => 'first@example.com',
            'name' => 'Asha Patel',
        ]);
        $this->get('/auth/google/callback')->assertRedirect('/profile/setup');

        Mail::assertNotSent(NewUserRegisteredMail::class);
        Mail::assertSent(UserGreetingMail::class, fn ($m) => $m->hasTo('first@example.com') && str_contains($m->mailSubject, 'Welcome back'));
        Mail::assertSentCount(1);

        // 3. XSS payloads and placeholder-like names stay escaped & single-pass.
        $evilUser = User::factory()->create(['name' => '<script>alert(1)</script> {email}', 'email' => 'safe@example.com']);
        $rendered = $service->buildGreetingMail($evilUser, 'Hi {name}', "Hello {name}\n\nWelcome!", 'Open', 'https://kokomeet.live/home')->render();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $rendered);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; {email}', $rendered);
    }

    public function test_test_emails_validate_recipients_target_intended_inbox_and_hide_smtp_errors(): void
    {
        $admin = $this->makeStaff('admin');
        $service = app(MailSettingsService::class);

        // Invalid recipient rejected.
        $this->actingAs($admin)
            ->post('/admin/mail/test', ['test_email' => 'not-an-email', 'template' => 'smtp'])
            ->assertSessionHasErrors('test_email');

        // All 4 test templates target the exact intended recipient.
        Mail::fake();
        $service->saveRaw(PlatformSetting::current(), $this->baseMailPayload());
        foreach (['smtp', 'registration_alert', 'welcome', 'welcome_back'] as $template) {
            $this->actingAs($admin)
                ->post('/admin/mail/test', [
                    'test_email' => 'verify@kokomeet.live',
                    'template' => $template,
                ])
                ->assertRedirect()
                ->assertSessionHas('status', 'Test email sent to verify@kokomeet.live.');
        }
        Mail::assertSent(NewUserRegisteredMail::class, fn ($m) => $m->hasTo('verify@kokomeet.live'));
        Mail::assertSent(UserGreetingMail::class, fn ($m) => $m->hasTo('verify@kokomeet.live'));
        $this->assertSame(4, AuditLog::query()->where('action', 'test_mail_settings')->count());

        // SMTP error never leaks raw exception text or credentials to the browser.
        Mail::shouldReceive('purge')->andReturnNull();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('AUTH FAILED for SuperSecretSmtpPass!99'));
        $this->actingAs($admin)
            ->post('/admin/mail/test', ['test_email' => 'verify@kokomeet.live', 'template' => 'welcome'])
            ->assertSessionHasErrors('test_email');
        $error = (string) session('errors')->first('test_email');
        $this->assertStringNotContainsString('SuperSecretSmtpPass!99', $error);
        $this->assertStringNotContainsString('AUTH FAILED', $error);
    }
}
