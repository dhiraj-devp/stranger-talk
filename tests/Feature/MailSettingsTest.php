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

    public function test_mail_settings_encrypt_preserve_and_clear_password_without_google_step_up(): void
    {
        $admin = $this->makeStaff('admin');
        config(['services.google.client_id' => 'test-client']);

        $payload = $this->baseMailPayload();

        // Authenticated admin saves directly without Google step-up redirect.
        $this->actingAs($admin)
            ->from('/admin/mail')
            ->post('/admin/mail', $payload)
            ->assertRedirect('/admin/mail')
            ->assertSessionHas('status', 'Mail settings saved.');

        // Raw DB value MUST NOT contain plaintext SMTP password and must match encrypted:array cast.
        $raw = (string) DB::table('platform_settings')->value('mail_settings');
        $this->assertNotEmpty($raw);
        $this->assertStringNotContainsString('SuperSecretSmtpPass!99', $raw);
        $this->assertSame('SuperSecretSmtpPass!99', PlatformSetting::current()->mail_settings['password']);

        // UI shows SMTP configured badge, no Google verification banner, and never displays password.
        $this->actingAs($admin)->get('/admin/mail')
            ->assertOk()
            ->assertSee('SMTP configured')
            ->assertSee('Saved')
            ->assertDontSee('Google verification required')
            ->assertDontSee('Verify with Google')
            ->assertDontSee('SuperSecretSmtpPass!99');

        // Audit log must NOT contain the password.
        $audit = AuditLog::query()->where('action', 'update_mail_settings')->latest('id')->first();
        $this->assertNotNull($audit);
        $this->assertStringNotContainsString('SuperSecretSmtpPass!99', json_encode($audit->metadata));

        // Blank password preserves existing password & existing greeting toggles/templates.
        $payload['password'] = '';
        $payload['from_name'] = 'Koko Meet Team';
        $this->actingAs($admin)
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

    public function test_email_template_routes_are_admin_only_and_csp_safe(): void
    {
        $member = $this->makeStaff('member');
        $analyst = $this->makeStaff('analyst');
        $moderator = $this->makeStaff('moderator');
        $admin = $this->makeStaff('admin');

        $this->get('/admin/mail?tab=templates')->assertRedirect('/login');
        $this->post('/admin/mail/templates/welcome', [])->assertRedirect('/login');
        $this->post('/admin/mail/templates/welcome/reset')->assertRedirect('/login');
        $this->post('/admin/mail/templates/welcome/preview', [])->assertRedirect('/login');

        foreach ([$member, $analyst, $moderator] as $user) {
            $this->actingAs($user)->get('/admin/mail?tab=templates')->assertForbidden();
            $this->actingAs($user)->post('/admin/mail/templates/welcome', [])->assertForbidden();
            $this->actingAs($user)->post('/admin/mail/templates/welcome/reset')->assertForbidden();
            $this->actingAs($user)->post('/admin/mail/templates/welcome/preview', [])->assertForbidden();
            $this->actingAs($user)->post('/admin/mail/templates/login', [])->assertForbidden();
        }

        // Unknown template key returns 404.
        $this->actingAs($admin)->post('/admin/mail/templates/unknown', [])->assertNotFound();

        $this->actingAs($admin)->get('/admin/mail?tab=templates')
            ->assertOk()
            ->assertSee('Welcome Email')
            ->assertSee('Login Notification')
            ->assertSee('{{user_name}}', false)
            ->assertSee('{{user_email}}', false)
            ->assertSee('{{app_name}}', false)
            ->assertSee('{{login_time}}', false)
            ->assertSee('sandbox=""', false)
            ->assertSee('Restore default template')
            ->assertSee('mail-templates.js', false)
            ->assertDontSee('style="', false);
    }

    public function test_saving_resetting_templates_preserves_smtp_settings_and_vice_versa(): void
    {
        $admin = $this->makeStaff('admin');

        // Configure SMTP first.
        $this->actingAs($admin)
            ->post('/admin/mail', $this->baseMailPayload())
            ->assertRedirect();

        // Save custom welcome template.
        $this->actingAs($admin)
            ->post('/admin/mail/templates/welcome', [
                'subject' => 'Hey {{user_name}}, welcome to {{app_name}}',
                'heading' => 'Hello {{user_name}}!',
                'body' => '<h2>Getting started</h2><p>Your account <strong>{{user_email}}</strong> is active.</p><ul><li>Set up profile</li></ul><p><a href="https://kokomeet.live/safety">Safety guide</a></p>',
                'cta_text' => 'Start Chatting',
                'cta_url' => '/home',
            ])
            ->assertRedirect('/admin/mail?tab=templates')
            ->assertSessionHas('status', 'Welcome Email template saved.');

        $stored = PlatformSetting::current()->fresh()->mail_settings;
        $this->assertSame('smtp.hostinger.com', $stored['host']);
        $this->assertSame(465, $stored['port']);
        $this->assertSame('SuperSecretSmtpPass!99', $stored['password']);
        $this->assertSame('Hey {{user_name}}, welcome to {{app_name}}', $stored['templates']['welcome']['subject']);

        // Updating SMTP settings afterwards must NOT erase custom templates.
        $this->actingAs($admin)
            ->post('/admin/mail', $this->baseMailPayload(['password' => '', 'from_name' => 'Koko Meet Live']))
            ->assertRedirect();

        $afterSmtp = PlatformSetting::current()->fresh()->mail_settings;
        $this->assertSame('SuperSecretSmtpPass!99', $afterSmtp['password']);
        $this->assertSame('Koko Meet Live', $afterSmtp['from_name']);
        $this->assertSame('Hey {{user_name}}, welcome to {{app_name}}', $afterSmtp['templates']['welcome']['subject']);

        // Save custom login template too, then reset welcome only.
        $this->actingAs($admin)
            ->post('/admin/mail/templates/login', [
                'subject' => 'New login on {{app_name}}',
                'heading' => 'Signed in at {{login_time}}',
                'body' => '<p>Hi {{user_name}}, signed in as {{user_email}}.</p>',
                'cta_text' => '',
                'cta_url' => '',
            ])
            ->assertRedirect('/admin/mail?tab=templates');

        $this->actingAs($admin)
            ->post('/admin/mail/templates/welcome/reset')
            ->assertRedirect('/admin/mail?tab=templates')
            ->assertSessionHas('status', 'Welcome Email template restored to default.');

        $service = app(MailSettingsService::class);
        $this->assertFalse($service->getTemplate('welcome')['is_custom']);
        $this->assertTrue($service->getTemplate('login')['is_custom']);
        $this->assertSame('SuperSecretSmtpPass!99', PlatformSetting::current()->fresh()->mail_settings['password']);

        // Audit records never leak credentials.
        $audits = AuditLog::query()->whereIn('action', ['update_email_template', 'reset_email_template'])->get();
        $this->assertSame(3, $audits->count());
        $this->assertStringNotContainsString('SuperSecretSmtpPass!99', $audits->toJson());
    }

    public function test_template_validation_sanitization_escaping_no_blade_eval_and_preview_safety(): void
    {
        $admin = $this->makeStaff('admin');
        $service = app(MailSettingsService::class);
        $this->actingAs($admin)->post('/admin/mail', $this->baseMailPayload())->assertRedirect();

        // Reject unsafe CTA URL and cta_text without cta_url.
        $this->actingAs($admin)
            ->post('/admin/mail/templates/welcome', [
                'subject' => 'Hi',
                'heading' => 'Hi',
                'body' => '<p>Body</p>',
                'cta_text' => 'Click',
                'cta_url' => 'javascript:alert(1)',
            ])
            ->assertSessionHasErrors('cta_url');

        $this->actingAs($admin)
            ->post('/admin/mail/templates/welcome', [
                'subject' => 'Hi',
                'heading' => 'Hi',
                'body' => '<p>Body</p>',
                'cta_text' => 'Click',
                'cta_url' => '',
            ])
            ->assertSessionHasErrors('cta_url');

        // Reject body that becomes empty after stripping script tags.
        $this->actingAs($admin)
            ->post('/admin/mail/templates/welcome', [
                'subject' => 'Hi',
                'heading' => 'Hi',
                'body' => '<script>alert(1)</script><iframe src="https://evil.example"></iframe>',
                'cta_text' => '',
                'cta_url' => '',
            ])
            ->assertSessionHasErrors('body');

        // Valid body with disallowed markup, event handlers, javascript links, and Blade/PHP expressions.
        $this->actingAs($admin)
            ->post('/admin/mail/templates/login', [
                'subject' => 'Login alert {{user_name}}',
                'heading' => 'Signed in {{login_time}}',
                'body' => '<h2>Notice</h2><p onclick="alert(1)">Hello <strong>{{user_name}}</strong>! Literal: {{ 1+1 }} @php echo 999; @endphp <?php echo "boom"; ?></p>'
                    .'<script>alert("xss")</script><iframe src="https://evil.test"></iframe>'
                    .'<ul><li><a href="javascript:alert(2)">Bad</a></li><li><a href="https://kokomeet.live/help" onmouseover="x()">Good</a></li></ul>',
                'cta_text' => '',
                'cta_url' => '',
            ])
            ->assertRedirect('/admin/mail?tab=templates');

        $user = User::factory()->create([
            'name' => '<script>bad()</script> {{user_email}}',
            'email' => 'escape@example.com',
        ]);
        $rendered = $service->renderTemplate('login', $user)->render();

        $this->assertStringContainsString('<h2>Notice</h2>', $rendered);
        $this->assertStringContainsString('<strong>&lt;script&gt;bad()&lt;/script&gt; {{user_email}}</strong>', $rendered);
        $this->assertStringContainsString('{{ 1+1 }}', $rendered);
        $this->assertStringContainsString('@php echo 999; @endphp', $rendered);
        $this->assertStringContainsString('target="_blank" rel="noopener noreferrer"', $rendered);
        $this->assertStringNotContainsString('<script', $rendered);
        $this->assertStringNotContainsString('<iframe', $rendered);
        $this->assertStringNotContainsString('onclick=', $rendered);
        $this->assertStringNotContainsString('onmouseover=', $rendered);
        $this->assertStringNotContainsString('javascript:', $rendered);
        $this->assertStringNotContainsString('<?php', $rendered);
        $this->assertStringNotContainsString('boom', $rendered);
        // Optional CTA hidden cleanly when blank.
        $this->assertStringNotContainsString('class="km-cta"', $rendered);

        // Preview returns CSP-clean JSON without exposing SMTP credentials.
        $preview = $this->actingAs($admin)
            ->postJson('/admin/mail/templates/login/preview', [
                'subject' => 'Preview for {{user_name}}',
                'heading' => 'Hi {{user_name}}',
                'body' => '<p>Time: {{login_time}}</p><script>evil()</script>',
                'cta_text' => 'Open',
                'cta_url' => '/home',
            ])
            ->assertOk()
            ->assertJsonStructure(['subject', 'html']);

        $json = $preview->getContent();
        $this->assertSame('Preview for Asha Patel', $preview->json('subject'));
        $this->assertStringContainsString('email-preview.css', $preview->json('html'));
        $this->assertStringContainsString('IST', $preview->json('html'));
        $this->assertStringNotContainsString('<script', $preview->json('html'));
        $this->assertStringNotContainsString('style="', $preview->json('html'));
        $this->assertStringNotContainsString('SuperSecretSmtpPass!99', $json);
        $this->assertStringNotContainsString('smtp.hostinger.com', $json);
    }

    public function test_invalid_stored_template_falls_back_to_default_and_custom_templates_deliver_end_to_end(): void
    {
        $admin = $this->makeStaff('admin');
        $service = app(MailSettingsService::class);
        $settings = PlatformSetting::current();

        // Simulate corrupted/empty stored custom template -> falls back safely to defaults.
        $service->saveRaw($settings, array_merge($this->baseMailPayload(), [
            'templates' => [
                'welcome' => [
                    'subject' => '   ',
                    'heading' => '',
                    'body' => '<script>only_bad()</script>',
                    'cta_text' => 'Go',
                    'cta_url' => 'javascript:alert(1)',
                ],
            ],
        ]));
        $fallback = $service->getTemplate('welcome');
        $this->assertSame(MailSettingsService::DEFAULT_WELCOME_SUBJECT, $fallback['subject']);
        $this->assertSame(MailSettingsService::DEFAULT_WELCOME_HEADING, $fallback['heading']);
        $this->assertSame(MailSettingsService::DEFAULT_WELCOME_BODY, $fallback['body']);
        $this->assertSame('', $fallback['cta_url']);

        // Save valid custom welcome + login templates and verify real signup + login delivery.
        $this->actingAs($admin)->post('/admin/mail/templates/welcome', [
            'subject' => 'Custom Welcome {{user_name}}',
            'heading' => 'You are in, {{user_name}}',
            'body' => '<p>Registered with <strong>{{user_email}}</strong> on {{app_name}}.</p>',
            'cta_text' => 'Enter Lobby',
            'cta_url' => '/home',
        ])->assertRedirect('/admin/mail?tab=templates');

        $this->actingAs($admin)->post('/admin/mail/templates/login', [
            'subject' => 'Custom Login {{user_name}}',
            'heading' => 'Back again',
            'body' => '<p>Login detected at {{login_time}} for {{user_email}}.</p>',
            'cta_text' => '',
            'cta_url' => '',
        ])->assertRedirect('/admin/mail?tab=templates');

        auth()->logout();
        Mail::fake();
        $this->mockGoogle([
            'id' => 'gid-custom-tpl-1',
            'email' => 'custom@example.com',
            'name' => 'Riya Sen',
        ]);
        $this->get('/auth/google/callback')->assertRedirect('/profile/setup');
        Mail::assertSent(NewUserRegisteredMail::class, fn ($m) => $m->hasTo('support@kokomeet.live'));
        Mail::assertSent(UserGreetingMail::class, function (UserGreetingMail $m) {
            $html = $m->render();

            return $m->hasTo('custom@example.com')
                && $m->mailSubject === 'Custom Welcome Riya Sen'
                && str_contains($html, 'You are in, Riya Sen')
                && str_contains($html, 'Enter Lobby');
        });

        auth()->logout();
        Mail::fake();
        $this->mockGoogle([
            'id' => 'gid-custom-tpl-1',
            'email' => 'custom@example.com',
            'name' => 'Riya Sen',
        ]);
        $this->get('/auth/google/callback')->assertRedirect('/profile/setup');
        Mail::assertNotSent(NewUserRegisteredMail::class);
        Mail::assertSent(UserGreetingMail::class, function (UserGreetingMail $m) {
            $html = $m->render();

            return $m->hasTo('custom@example.com')
                && $m->mailSubject === 'Custom Login Riya Sen'
                && str_contains($html, 'IST')
                && ! str_contains($html, 'class="km-cta"');
        });
    }
}
