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

    public const DEFAULT_WELCOME_SUBJECT = 'Welcome to {site_name}';

    public const DEFAULT_WELCOME_BODY = "Hi {name},\n\nWelcome to {site_name}. Your account is ready.\n\nComplete your profile and start meeting new people through one-to-one browser video chat. You can leave, block, or report at any time.";

    public const DEFAULT_WELCOME_BACK_SUBJECT = 'Welcome back to {site_name}';

    public const DEFAULT_WELCOME_BACK_BODY = "Hi {name},\n\nWelcome back to {site_name}. You signed in at {time_ist}.\n\nIf this wasn't you, please sign out from all devices and contact support@kokomeet.live.";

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
            'welcome_subject' => (string) ($stored['welcome_subject'] ?? self::DEFAULT_WELCOME_SUBJECT),
            'welcome_body' => (string) ($stored['welcome_body'] ?? self::DEFAULT_WELCOME_BODY),
            'welcome_back_enabled' => array_key_exists('welcome_back_enabled', $stored) ? (bool) $stored['welcome_back_enabled'] : true,
            'welcome_back_subject' => (string) ($stored['welcome_back_subject'] ?? self::DEFAULT_WELCOME_BACK_SUBJECT),
            'welcome_back_body' => (string) ($stored['welcome_back_body'] ?? self::DEFAULT_WELCOME_BACK_BODY),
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

        return $this->sendGreeting(
            $user,
            (string) $cfg['welcome_subject'],
            (string) $cfg['welcome_body'],
            'Start Video Chat',
            $user->profileComplete() ? route('home') : route('profile.setup'),
            'Welcome to your account',
            'welcome'
        );
    }

    /**
     * Send an instant welcome-back email to a returning user on login.
     * Never throws so mail outages never block login.
     */
    public function notifyWelcomeBack(User $user): bool
    {
        $cfg = $this->resolved();
        if (! $cfg['welcome_back_enabled']) {
            return false;
        }

        return $this->sendGreeting(
            $user,
            (string) $cfg['welcome_back_subject'],
            (string) $cfg['welcome_back_body'],
            'Open Koko Meet',
            route('home'),
            'Sign-in confirmation',
            'welcome_back'
        );
    }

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

    private function sendGreeting(
        User $user,
        string $subjectTemplate,
        string $bodyTemplate,
        string $ctaLabel,
        string $ctaUrl,
        string $subtitle,
        string $type,
    ): bool {
        $recipient = trim((string) $user->email);
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        try {
            $this->apply();
            $mail = $this->buildGreetingMail($user, $subjectTemplate, $bodyTemplate, $ctaLabel, $ctaUrl, $subtitle);
            Mail::to($recipient)->send($mail);

            return true;
        } catch (\Throwable $e) {
            Log::warning('User greeting email failed.', [
                'user_id' => $user->id,
                'type' => $type,
                'error_type' => $e::class,
                'error_code' => $e->getCode(),
            ]);

            return false;
        }
    }

    public function forgetCache(): void
    {
        Cache::forget('platform.settings.row');
    }
}
