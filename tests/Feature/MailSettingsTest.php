<?php

namespace Tests\Feature;

use App\Mail\NewUserRegisteredMail;
use App\Mail\UserGreetingMail;
use App\Models\AuditLog;
use App\Models\PlatformSetting;
use App\Models\User;
use App\Services\MailSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
            'notify_new_registration' => '1',
            'notify_email' => 'support@kokomeet.live',
            'welcome_enabled' => '1',
            'welcome_subject' => 'Welcome to {site_name}, {name}',
            'welcome_body' => "Hi {name},\n\nGlad to have you on {site_name}.",
            'welcome_back_enabled' => '1',
            'welcome_back_subject' => 'Welcome back, {name}',
            'welcome_back_body' => "Hi {name},\n\nSigned in at {time_ist}.",
        ], $overrides);
    }

    public function test_mail_settings_routes_are_admin_only(): void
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
            ->assertSee('Mail settings')
            ->assertSee('Welcome email (sent on signup)')
            ->assertSee('Welcome back email (sent on login)')
            ->assertSee('smtp.hostinger.com')
            ->assertSee('support@kokomeet.live')
            ->assertDontSee('style="', false);
    }

    public function test_mail_settings_encrypt_password_preserve_when_blank_and_require_step_up(): void
    {
        $admin = $this->makeStaff('admin');
        config(['services.google.client_id' => 'test-client']);

        $payload = $this->baseMailPayload();

        // Stale Google session redirects to step-up before saving.
        $this->actingAs($admin)
            ->from('/admin/mail')
            ->post('/admin/mail', $payload)
            ->assertRedirect(route('auth.google.stepup'));

        // Fresh Google session saves encrypted password and custom templates.
        $this->actingAs($admin)
            ->withSession(['google_authenticated_at' => now()->getTimestamp()])
            ->post('/admin/mail', $payload)
            ->assertRedirect()
            ->assertSessionHas('status', 'Mail settings saved.');

        // Raw database value MUST NOT contain plaintext SMTP password.
        $raw = (string) DB::table('platform_settings')->value('mail_settings');
        $this->assertNotEmpty($raw);
        $this->assertStringNotContainsString('SuperSecretSmtpPass!99', $raw);

        // Decrypted model value matches and HTML never echoes password.
        $saved = PlatformSetting::current()->mail_settings;
        $this->assertSame('SuperSecretSmtpPass!99', $saved['password']);
        $this->assertSame('Welcome to {site_name}, {name}', $saved['welcome_subject']);
        $this->assertSame('Welcome back, {name}', $saved['welcome_back_subject']);

        $this->actingAs($admin)->get('/admin/mail')
            ->assertOk()
            ->assertSee('Saved')
            ->assertDontSee('SuperSecretSmtpPass!99');

        // Audit log must NOT contain the password.
        $audit = AuditLog::query()->where('action', 'update_mail_settings')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('SuperSecretSmtpPass!99', json_encode($audit->metadata));

        // Saving with blank password keeps the saved password intact.
        $payload['password'] = '';
        $payload['from_name'] = 'Koko Meet Team';
        $this->actingAs($admin)
            ->withSession(['google_authenticated_at' => now()->getTimestamp()])
            ->post('/admin/mail', $payload)
            ->assertRedirect();
        $this->assertSame('SuperSecretSmtpPass!99', PlatformSetting::current()->fresh()->mail_settings['password']);
        $this->assertSame('Koko Meet Team', PlatformSetting::current()->fresh()->mail_settings['from_name']);

        // Clearing password removes it explicitly.
        $payload['clear_password'] = '1';
        $this->actingAs($admin)
            ->withSession(['google_authenticated_at' => now()->getTimestamp()])
            ->post('/admin/mail', $payload)
            ->assertRedirect();
        $this->assertSame('', PlatformSetting::current()->fresh()->mail_settings['password']);
    }

    public function test_google_signup_sends_admin_alert_and_welcome_while_login_sends_welcome_back(): void
    {
        Mail::fake();

        PlatformSetting::query()->create([
            'mail_settings' => [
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
                'welcome_subject' => 'Welcome to {site_name}, {name}',
                'welcome_body' => "Hi {name},\n\nWelcome to {site_name}.",
                'welcome_back_enabled' => true,
                'welcome_back_subject' => 'Welcome back, {name}',
                'welcome_back_body' => "Hi {name},\n\nSigned in at {time_ist}.",
            ],
        ]);
        app(MailSettingsService::class)->forgetCache();

        // 1. First-time Google signup sends admin alert + user welcome email synchronously (NO welcome back).
        $this->mockGoogle([
            'id' => 'gid-mail-1',
            'email' => 'first@example.com',
            'name' => 'Asha Patel',
        ]);
        $this->get('/auth/google/callback')->assertRedirect('/profile/setup');

        Mail::assertSent(NewUserRegisteredMail::class, function (NewUserRegisteredMail $mail) {
            return $mail->hasTo('support@kokomeet.live')
                && $mail->user->email === 'first@example.com'
                && $mail->source === 'google';
        });
        Mail::assertSent(UserGreetingMail::class, function (UserGreetingMail $mail) {
            return $mail->hasTo('first@example.com')
                && $mail->mailSubject === 'Welcome to Koko Meet, Asha Patel';
        });
        Mail::assertSentCount(2);
        Mail::assertNotQueued(NewUserRegisteredMail::class);
        Mail::assertNotQueued(UserGreetingMail::class);

        // 2. Repeat Google login sends ONLY welcome-back email to the user (no admin alert, no welcome).
        auth()->logout();
        Mail::fake();
        $this->mockGoogle([
            'id' => 'gid-mail-1',
            'email' => 'first@example.com',
            'name' => 'Asha Patel',
        ]);
        $this->get('/auth/google/callback')->assertRedirect('/profile/setup');

        Mail::assertNotSent(NewUserRegisteredMail::class);
        Mail::assertSent(UserGreetingMail::class, function (UserGreetingMail $mail) {
            return $mail->hasTo('first@example.com')
                && $mail->mailSubject === 'Welcome back, Asha Patel'
                && str_contains($mail->messageBody, 'IST');
        });
        Mail::assertSentCount(1);

        // 3. Banned user does NOT receive welcome-back email.
        User::query()->where('email', 'first@example.com')->update(['status' => User::BANNED, 'banned_until' => null]);
        auth()->logout();
        Mail::fake();
        $this->mockGoogle([
            'id' => 'gid-mail-1',
            'email' => 'first@example.com',
            'name' => 'Asha Patel',
        ]);
        $this->get('/auth/google/callback')->assertRedirect('/banned');
        Mail::assertNothingSent();
    }

    public function test_toggles_disable_emails_html_is_escaped_and_failures_never_block(): void
    {
        Mail::fake();
        $user = User::factory()->create(['name' => '<script>alert(1)</script>']);

        // Disabled toggles send nothing.
        PlatformSetting::query()->create([
            'mail_settings' => [
                'notify_new_registration' => false,
                'notify_email' => 'support@kokomeet.live',
                'welcome_enabled' => false,
                'welcome_back_enabled' => false,
            ],
        ]);
        $service = app(MailSettingsService::class);
        $service->forgetCache();
        $this->assertFalse($service->notifyNewRegistration($user, 'google'));
        $this->assertFalse($service->notifyWelcome($user));
        $this->assertFalse($service->notifyWelcomeBack($user));
        Mail::assertNothingSent();

        // Greeting email escapes HTML from user name.
        $mail = $service->buildGreetingMail($user, 'Hi {name}', "Hello {name}\n\nLine two", 'Start', 'https://kokomeet.live/home');
        $rendered = $mail->render();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $rendered);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $rendered);

        // Transport errors never throw.
        $setting = PlatformSetting::current();
        $setting->forceFill([
            'mail_settings' => [
                'notify_new_registration' => true,
                'notify_email' => 'support@kokomeet.live',
                'welcome_enabled' => true,
                'welcome_back_enabled' => true,
            ],
        ])->save();
        $service->forgetCache();

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('SMTP connection refused'));
        $this->assertFalse($service->notifyNewRegistration($user, 'google'));
        $this->assertFalse($service->notifyWelcome($user));
        $this->assertFalse($service->notifyWelcomeBack($user));
    }

    public function test_admin_can_send_preview_test_emails(): void
    {
        Mail::fake();
        $admin = $this->makeStaff('admin');

        foreach (['smtp', 'welcome', 'welcome_back', 'registration_alert'] as $template) {
            $this->actingAs($admin)
                ->post('/admin/mail/test', [
                    'test_email' => 'support@kokomeet.live',
                    'template' => $template,
                ])
                ->assertRedirect()
                ->assertSessionHas('status', 'Test email sent to support@kokomeet.live.');
        }

        Mail::assertSent(UserGreetingMail::class, 2);
        Mail::assertSent(NewUserRegisteredMail::class, 1);
        $this->assertSame(4, AuditLog::query()->where('action', 'test_mail_settings')->count());
    }

    public function test_update_mail_settings_overwrites_undecryptable_payload_cleanly(): void
    {
        $admin = $this->makeStaff('admin');
        PlatformSetting::current();
        DB::table('platform_settings')->update(['mail_settings' => 'not-valid-encrypted-payload-from-other-key']);

        $this->actingAs($admin)->get('/admin/mail')
            ->assertOk()
            ->assertSee('could not be decrypted');

        $this->actingAs($admin)
            ->post('/admin/mail', $this->baseMailPayload())
            ->assertRedirect()
            ->assertSessionHas('status', 'Mail settings saved.');

        $this->assertSame('SuperSecretSmtpPass!99', PlatformSetting::current()->fresh()->mail_settings['password']);
    }
}
