<?php

namespace App\Services;

use App\Mail\NewUserRegisteredMail;
use App\Mail\UserGreetingMail;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class MailSettingsService
{
    public const DEFAULT_ALERT_EMAIL = 'support@kokomeet.live';

    public const DEFAULT_WELCOME_SUBJECT = 'Welcome to {{app_name}}';

    public const DEFAULT_WELCOME_HEADING = 'Welcome to {{app_name}}, {{user_name}}';

    public const DEFAULT_WELCOME_BODY = "<p>Hi {{user_name}},</p>\n<p>Welcome to <strong>{{app_name}}</strong>. Your account (<strong>{{user_email}}</strong>) is ready.</p>\n<ul>\n<li>Complete your profile and confirm you are 18+.</li>\n<li>Connect one-to-one through live browser video chat.</li>\n<li>Use Next, End, Block, or Report anytime.</li>\n</ul>";

    public const DEFAULT_WELCOME_BACK_SUBJECT = 'Welcome back to {{app_name}}';

    public const DEFAULT_WELCOME_BACK_HEADING = 'Good to see you again, {{user_name}}';

    public const DEFAULT_WELCOME_BACK_BODY = "<p>Hi {{user_name}},</p>\n<p>Your account (<strong>{{user_email}}</strong>) signed in to <strong>{{app_name}}</strong> at <strong>{{login_time}}</strong>.</p>\n<p>If this was not you, sign out from all devices and contact <a href=\"mailto:support@kokomeet.live\">support@kokomeet.live</a>.</p>";

    public function __construct(private ?EmailTemplateSanitizer $sanitizer = null)
    {
        $this->sanitizer = $sanitizer ?? new EmailTemplateSanitizer;
    }

    /**
     * Metadata and strictly supported placeholders for editable email templates.
     *
     * @return array<string, array{label: string, description: string, subtitle: string, placeholders: array<string, string>, defaults: array{subject: string, heading: string, body: string, cta_text: string, cta_url: string}}>
     */
    public function templateDefinitions(): array
    {
        return [
            'welcome' => [
                'label' => 'Welcome Email',
                'description' => 'Sent immediately after a new user registers.',
                'subtitle' => 'Welcome to your account',
                'placeholders' => [
                    '{{user_name}}' => 'User display name',
                    '{{user_email}}' => 'User email address',
                    '{{app_name}}' => 'Application / sender name',
                ],
                'defaults' => [
                    'subject' => self::DEFAULT_WELCOME_SUBJECT,
                    'heading' => self::DEFAULT_WELCOME_HEADING,
                    'body' => self::DEFAULT_WELCOME_BODY,
                    'cta_text' => 'Start Video Chat',
                    'cta_url' => '/home',
                ],
            ],
            'login' => [
                'label' => 'Login Notification',
                'description' => 'Sent immediately after a returning user logs in (never on signup or banned accounts).',
                'subtitle' => 'Sign-in confirmation',
                'placeholders' => [
                    '{{user_name}}' => 'User display name',
                    '{{user_email}}' => 'User email address',
                    '{{app_name}}' => 'Application / sender name',
                    '{{login_time}}' => 'Timestamp of the login (IST)',
                ],
                'defaults' => [
                    'subject' => self::DEFAULT_WELCOME_BACK_SUBJECT,
                    'heading' => self::DEFAULT_WELCOME_BACK_HEADING,
                    'body' => self::DEFAULT_WELCOME_BACK_BODY,
                    'cta_text' => 'Open Koko Meet',
                    'cta_url' => '/home',
                ],
            ],
        ];
    }

    /**
     * @return array{subject: string, heading: string, body: string, cta_text: string, cta_url: string, is_custom: bool}
     */
    public function getTemplate(string $key): array
    {
        $defs = $this->templateDefinitions();
        if (! isset($defs[$key])) {
            throw new \InvalidArgumentException("Unknown email template: {$key}");
        }

        $defaults = $defs[$key]['defaults'];
        $storedAll = $this->readRaw()['data'];
        $custom = is_array($storedAll['templates'][$key] ?? null) ? $storedAll['templates'][$key] : null;
        $isCustom = $custom !== null;

        // Backward-compatible fallback for previously saved welcome_* / welcome_back_* keys.
        if ($custom === null && $key === 'welcome' && (isset($storedAll['welcome_subject']) || isset($storedAll['welcome_body']))) {
            $custom = [
                'subject' => $this->upgradeLegacyPlaceholders((string) ($storedAll['welcome_subject'] ?? '')),
                'heading' => $defaults['heading'],
                'body' => $this->upgradeLegacyPlaceholders((string) ($storedAll['welcome_body'] ?? '')),
                'cta_text' => $defaults['cta_text'],
                'cta_url' => $defaults['cta_url'],
            ];
            $isCustom = true;
        } elseif ($custom === null && $key === 'login' && (isset($storedAll['welcome_back_subject']) || isset($storedAll['welcome_back_body']))) {
            $custom = [
                'subject' => $this->upgradeLegacyPlaceholders((string) ($storedAll['welcome_back_subject'] ?? '')),
                'heading' => $defaults['heading'],
                'body' => $this->upgradeLegacyPlaceholders((string) ($storedAll['welcome_back_body'] ?? '')),
                'cta_text' => $defaults['cta_text'],
                'cta_url' => $defaults['cta_url'],
            ];
            $isCustom = true;
        }

        $subject = trim((string) ($custom['subject'] ?? ''));
        $heading = trim((string) ($custom['heading'] ?? ''));
        $rawBody = (string) ($custom['body'] ?? '');
        $sanitizedBody = $this->sanitizer->sanitizeHtml($rawBody);

        $ctaText = is_array($custom) && array_key_exists('cta_text', $custom)
            ? trim((string) ($custom['cta_text'] ?? ''))
            : $defaults['cta_text'];
        $rawCtaUrl = is_array($custom) && array_key_exists('cta_url', $custom)
            ? trim((string) ($custom['cta_url'] ?? ''))
            : $defaults['cta_url'];
        $ctaUrl = $rawCtaUrl !== '' ? ($this->sanitizer->sanitizeUrl($rawCtaUrl, true) ?? '') : '';

        return [
            'subject' => $subject !== '' ? $subject : $defaults['subject'],
            'heading' => $heading !== '' ? $heading : $defaults['heading'],
            'body' => $sanitizedBody !== '' ? $sanitizedBody : $defaults['body'],
            'cta_text' => $ctaText,
            'cta_url' => $ctaUrl,
            'is_custom' => $isCustom,
        ];
    }

    /**
     * Persist a single sanitized email template without altering SMTP settings or other templates.
     *
     * @param  array{subject: string, heading: string, body: string, cta_text?: ?string, cta_url?: ?string}  $input
     */
    public function saveTemplate(PlatformSetting $settings, string $key, array $input): array
    {
        $defs = $this->templateDefinitions();
        if (! isset($defs[$key])) {
            throw new \InvalidArgumentException("Unknown email template: {$key}");
        }

        $existing = $this->readRaw()['data'];
        $templates = is_array($existing['templates'] ?? null) ? $existing['templates'] : [];

        $ctaUrl = $this->sanitizer->sanitizeUrl($input['cta_url'] ?? null, true) ?? '';
        $clean = [
            'subject' => trim(preg_replace('/[\r\n]+/', ' ', $input['subject']) ?? ''),
            'heading' => trim(preg_replace('/[\r\n]+/', ' ', $input['heading']) ?? ''),
            'body' => $this->sanitizer->sanitizeHtml($input['body']),
            'cta_text' => trim((string) ($input['cta_text'] ?? '')),
            'cta_url' => $ctaUrl,
        ];

        $templates[$key] = $clean;
        $existing['templates'] = $templates;

        $this->saveRaw($settings, $existing);

        return $clean;
    }

    public function resetTemplate(PlatformSetting $settings, string $key): void
    {
        $defs = $this->templateDefinitions();
        if (! isset($defs[$key])) {
            throw new \InvalidArgumentException("Unknown email template: {$key}");
        }

        $existing = $this->readRaw()['data'];
        if (is_array($existing['templates'] ?? null)) {
            unset($existing['templates'][$key]);
        }
        if ($key === 'welcome') {
            unset($existing['welcome_subject'], $existing['welcome_body']);
        } elseif ($key === 'login') {
            unset($existing['welcome_back_subject'], $existing['welcome_back_body']);
        }

        $this->saveRaw($settings, $existing);
    }

    /**
     * Render a template safely: sanitize HTML FIRST, then single-pass replace with escaped user values.
     * Never evaluates Blade or PHP expressions.
     *
     * @param  array{subject?: string, heading?: string, body?: string, cta_text?: ?string, cta_url?: ?string}|null  $override
     */
    public function renderTemplate(string $key, User $user, ?array $override = null): UserGreetingMail
    {
        $defs = $this->templateDefinitions();
        if (! isset($defs[$key])) {
            throw new \InvalidArgumentException("Unknown email template: {$key}");
        }

        $defaults = $defs[$key]['defaults'];
        $template = $override ?? $this->getTemplate($key);
        $cfg = $this->resolved();
        $appName = trim((string) ($cfg['from_name'] ?: config('app.name', 'Koko Meet')));

        $plainVars = [
            '{{user_name}}' => trim((string) ($user->name ?: 'there')),
            '{{user_email}}' => (string) $user->email,
            '{{app_name}}' => $appName,
        ];
        if ($key === 'login') {
            $plainVars['{{login_time}}'] = now()->setTimezone('Asia/Kolkata')->format('Y-m-d h:i A').' IST';
        }

        $escapedVars = array_map(fn (string $v) => e($v), $plainVars);

        $subjectRaw = trim(preg_replace('/[\r\n]+/', ' ', (string) ($template['subject'] ?? '')) ?? '');
        $subject = strtr($subjectRaw !== '' ? $subjectRaw : $defaults['subject'], $plainVars);
        $subject = trim(preg_replace('/[\r\n]+/', ' ', $subject) ?? 'Koko Meet');

        $headingRaw = trim(preg_replace('/[\r\n]+/', ' ', (string) ($template['heading'] ?? '')) ?? '');
        $heading = strtr($headingRaw !== '' ? $headingRaw : $defaults['heading'], $plainVars);

        $sanitizedBody = $this->sanitizer->sanitizeHtml((string) ($template['body'] ?? ''));
        if ($sanitizedBody === '') {
            $sanitizedBody = $this->sanitizer->sanitizeHtml($defaults['body']);
        }

        $bodyHtml = strtr($sanitizedBody, $escapedVars);
        $bodyText = strtr($this->sanitizer->toPlainText($sanitizedBody), $plainVars);

        $ctaText = trim((string) ($template['cta_text'] ?? ''));
        $ctaUrl = $this->sanitizer->sanitizeUrl($template['cta_url'] ?? null, true);
        if ($ctaUrl !== null && str_starts_with($ctaUrl, '/')) {
            $ctaUrl = rtrim((string) config('app.url'), '/').$ctaUrl;
        }
        if ($ctaText === '' || $ctaUrl === null) {
            $ctaText = null;
            $ctaUrl = null;
        }

        return new UserGreetingMail(
            user: $user,
            mailSubject: $subject,
            messageBody: $bodyText,
            ctaLabel: $ctaText,
            ctaUrl: $ctaUrl,
            subtitle: $defs[$key]['subtitle'],
            heading: $heading,
            bodyHtml: $bodyHtml,
            bodyText: $bodyText,
        );
    }

    /**
     * Read and decrypt raw mail_settings column directly without triggering Eloquent's cast.
     *
     * @return array{data: array<string, mixed>, decrypt_failed: bool, has_raw: bool}
     */
    public function readRaw(): array
    {
        try {
            $raw = DB::table('platform_settings')->value('mail_settings');
        } catch (\Throwable) {
            return ['data' => [], 'decrypt_failed' => false, 'has_raw' => false];
        }

        if ($raw === null || $raw === '') {
            return ['data' => [], 'decrypt_failed' => false, 'has_raw' => false];
        }

        try {
            $decrypted = Crypt::decryptString((string) $raw);
            $decoded = json_decode($decrypted, true, 512, JSON_THROW_ON_ERROR);

            if (! is_array($decoded)) {
                return ['data' => [], 'decrypt_failed' => true, 'has_raw' => true];
            }

            return ['data' => $decoded, 'decrypt_failed' => false, 'has_raw' => true];
        } catch (\Throwable) {
            return ['data' => [], 'decrypt_failed' => true, 'has_raw' => true];
        }
    }

    /**
     * Resolved mail settings with safe Hostinger defaults (never throws on boot or decrypt errors).
     *
     * @return array<string, mixed>
     */
    public function resolved(?PlatformSetting $settings = null): array
    {
        $rawState = $this->readRaw();
        $stored = $rawState['data'];

        $envMailer = (string) config('mail.default', 'log');
        $envScheme = (string) (config('mail.mailers.smtp.scheme') ?? '');
        $envPort = (int) (config('mail.mailers.smtp.port') ?: 465);
        $defaultEncryption = match ($envScheme) {
            'smtps' => 'ssl',
            'smtp' => $envPort === 465 ? 'ssl' : 'tls',
            default => $envPort === 465 ? 'ssl' : 'tls',
        };

        $password = (string) ($stored['password'] ?? (string) config('mail.mailers.smtp.password'));

        return [
            'mailer' => (string) ($stored['mailer'] ?? ($envMailer === 'smtp' ? 'smtp' : 'log')),
            'host' => (string) ($stored['host'] ?? (config('mail.mailers.smtp.host') !== '127.0.0.1' ? config('mail.mailers.smtp.host') : 'smtp.hostinger.com')),
            'port' => (int) ($stored['port'] ?? ($envPort ?: 465)),
            'encryption' => (string) ($stored['encryption'] ?? $defaultEncryption),
            'username' => (string) ($stored['username'] ?? (string) config('mail.mailers.smtp.username')),
            'password' => $password,
            'has_password' => $password !== '',
            'from_address' => (string) ($stored['from_address'] ?? (config('mail.from.address') !== 'hello@example.com' ? config('mail.from.address') : self::DEFAULT_ALERT_EMAIL)),
            'from_name' => (string) ($stored['from_name'] ?? (config('mail.from.name') !== 'Example' ? config('mail.from.name') : 'Koko Meet')),
            'notify_new_registration' => array_key_exists('notify_new_registration', $stored) ? (bool) $stored['notify_new_registration'] : true,
            'notify_email' => (string) ($stored['notify_email'] ?? self::DEFAULT_ALERT_EMAIL),
            'welcome_enabled' => array_key_exists('welcome_enabled', $stored) ? (bool) $stored['welcome_enabled'] : true,
            'welcome_back_enabled' => array_key_exists('welcome_back_enabled', $stored) ? (bool) $stored['welcome_back_enabled'] : true,
            'decrypt_failed' => $rawState['decrypt_failed'],
        ];
    }

    /**
     * Encrypt and persist mail settings via raw query so APP_KEY mismatch or corruption recovers cleanly.
     *
     * @param  array<string, mixed>  $data
     */
    public function saveRaw(PlatformSetting $settings, array $data): void
    {
        $encrypted = Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR));

        DB::table('platform_settings')->where('id', $settings->id)->update([
            'mail_settings' => $encrypted,
            'updated_at' => now(),
        ]);

        $this->forgetCache();
    }

    /**
     * Apply stored mail settings to runtime config (skipped in testing unless explicitly forced).
     */
    public function apply(?PlatformSetting $settings = null, bool $force = false): void
    {
        if (app()->environment('testing') && ! $force) {
            return;
        }

        $rawState = $this->readRaw();
        if (! $rawState['has_raw'] || $rawState['decrypt_failed']) {
            if (! $force) {
                return;
            }
        }

        $cfg = $this->resolved($settings);
        $scheme = $cfg['encryption'] === 'ssl' ? 'smtps' : 'smtp';

        config([
            'mail.default' => $cfg['mailer'],
            'mail.mailers.smtp.scheme' => $scheme,
            'mail.mailers.smtp.host' => $cfg['host'],
            'mail.mailers.smtp.port' => $cfg['port'],
            'mail.mailers.smtp.username' => $cfg['username'] ?: null,
            'mail.mailers.smtp.password' => $cfg['password'] ?: null,
            'mail.mailers.smtp.timeout' => 5,
            'mail.from.address' => $cfg['from_address'],
            'mail.from.name' => $cfg['from_name'],
        ]);

        if (config('mail.default') === 'smtp') {
            Mail::purge('smtp');
        }
    }

    /**
     * Instantly notify support@kokomeet.live (or configured address) on new registration.
     * Never throws so mail outages never block user sign-up.
     */
    public function notifyNewRegistration(User $user, string $source = 'google'): bool
    {
        $cfg = $this->resolved();
        if (! $cfg['notify_new_registration']) {
            return false;
        }

        $recipient = trim((string) $cfg['notify_email']);
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        try {
            $this->apply();
            Mail::to($recipient)->send(new NewUserRegisteredMail($user, $source));

            return true;
        } catch (\Throwable $e) {
            Log::warning('New registration notification email failed.', [
                'user_id' => $user->id,
                'source' => $source,
                'error_type' => $e::class,
                'error_code' => $e->getCode(),
            ]);

            return false;
        }
    }

    /**
     * Send an instant welcome email to a newly registered user.
     * Never throws so mail outages never block sign-up.
     */
    public function notifyWelcome(User $user): bool
    {
        $cfg = $this->resolved();
        if (! $cfg['welcome_enabled']) {
            return false;
        }

        return $this->sendTemplateEmail($user, 'welcome');
    }

    /**
     * Send an instant login notification email to a returning user on login.
     * Never throws so mail outages never block login.
     */
    public function notifyWelcomeBack(User $user): bool
    {
        $cfg = $this->resolved();
        if (! $cfg['welcome_back_enabled']) {
            return false;
        }

        return $this->sendTemplateEmail($user, 'login');
    }

    /**
     * Legacy helper kept for backward compatibility.
     */
    public function buildGreetingMail(
        User $user,
        string $subjectTemplate,
        string $bodyTemplate,
        string $ctaLabel,
        string $ctaUrl,
        string $subtitle = '',
    ): UserGreetingMail {
        $siteName = (string) ($this->resolved()['from_name'] ?: 'Koko Meet');
        $now = now();
        $vars = [
            '{name}' => trim((string) ($user->name ?: 'there')),
            '{email}' => (string) $user->email,
            '{site_name}' => $siteName,
            '{time_ist}' => $now->copy()->setTimezone('Asia/Kolkata')->format('Y-m-d h:i A').' IST',
            '{time_utc}' => $now->copy()->utc()->format('Y-m-d H:i').' UTC',
        ];

        $subject = strtr($subjectTemplate, $vars);
        $body = strtr($bodyTemplate, $vars);

        return new UserGreetingMail($user, $subject, $body, $ctaLabel, $ctaUrl, $subtitle);
    }

    private function sendTemplateEmail(User $user, string $key): bool
    {
        $recipient = trim((string) $user->email);
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        try {
            $this->apply();
            $mail = $this->renderTemplate($key, $user);
            Mail::to($recipient)->send($mail);

            return true;
        } catch (\Throwable $e) {
            Log::warning('User greeting email failed.', [
                'user_id' => $user->id,
                'type' => $key,
                'error_type' => $e::class,
                'error_code' => $e->getCode(),
            ]);

            return false;
        }
    }

    private function upgradeLegacyPlaceholders(string $value): string
    {
        return strtr($value, [
            '{name}' => '{{user_name}}',
            '{email}' => '{{user_email}}',
            '{site_name}' => '{{app_name}}',
            '{time_ist}' => '{{login_time}}',
        ]);
    }

    public function forgetCache(): void
    {
        Cache::forget('platform.settings.row');
    }
}
