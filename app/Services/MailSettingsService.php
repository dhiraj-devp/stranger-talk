<?php

namespace App\Services;

use App\Mail\NewUserRegisteredMail;
use App\Mail\UserGreetingMail;
use App\Models\PlatformSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class MailSettingsService
{
    public const DEFAULT_ALERT_EMAIL = 'support@kokomeet.live';

    /**
     * Resolved mail settings with safe Hostinger defaults (never throws if column is missing).
     *
     * @return array<string, mixed>
     */
    public function resolved(?PlatformSetting $settings = null): array
    {
        $stored = [];
        try {
            $row = $settings ?? Cache::remember('platform.settings.row', 60, fn () => PlatformSetting::query()->first());
            if ($row && is_array($row->mail_settings)) {
                $stored = $row->mail_settings;
            }
        } catch (\Throwable) {
            $stored = [];
        }

        $envMailer = (string) config('mail.default', 'log');
        $envScheme = (string) (config('mail.mailers.smtp.scheme') ?? '');
        $envPort = (int) (config('mail.mailers.smtp.port') ?: 465);
        $defaultEncryption = match ($envScheme) {
            'smtps' => 'ssl',
            'smtp' => $envPort === 465 ? 'ssl' : 'tls',
            default => $envPort === 465 ? 'ssl' : 'tls',
        };

        return [
            'mailer' => (string) ($stored['mailer'] ?? ($envMailer === 'smtp' ? 'smtp' : 'log')),
            'host' => (string) ($stored['host'] ?? (config('mail.mailers.smtp.host') !== '127.0.0.1' ? config('mail.mailers.smtp.host') : 'smtp.hostinger.com')),
            'port' => (int) ($stored['port'] ?? ($envPort ?: 465)),
            'encryption' => (string) ($stored['encryption'] ?? $defaultEncryption),
            'username' => (string) ($stored['username'] ?? (string) config('mail.mailers.smtp.username')),
            'password' => (string) ($stored['password'] ?? (string) config('mail.mailers.smtp.password')),
            'has_password' => ! empty($stored['password']) || ! empty(config('mail.mailers.smtp.password')),
            'from_address' => (string) ($stored['from_address'] ?? (config('mail.from.address') !== 'hello@example.com' ? config('mail.from.address') : self::DEFAULT_ALERT_EMAIL)),
            'from_name' => (string) ($stored['from_name'] ?? (config('mail.from.name') !== 'Example' ? config('mail.from.name') : 'Koko Meet')),
            'notify_new_registration' => array_key_exists('notify_new_registration', $stored) ? (bool) $stored['notify_new_registration'] : true,
            'notify_email' => (string) ($stored['notify_email'] ?? self::DEFAULT_ALERT_EMAIL),
            'welcome_enabled' => array_key_exists('welcome_enabled', $stored) ? (bool) $stored['welcome_enabled'] : true,
            'welcome_subject' => (string) ($stored['welcome_subject'] ?? 'Welcome to {site_name}'),
            'welcome_body' => (string) ($stored['welcome_body'] ?? "Hi {name},\n\nWelcome to {site_name}. Your account is ready.\n\nComplete your profile and start meeting new people through one-to-one browser video chat. You can leave, block, or report at any time."),
            'welcome_back_enabled' => array_key_exists('welcome_back_enabled', $stored) ? (bool) $stored['welcome_back_enabled'] : true,
            'welcome_back_subject' => (string) ($stored['welcome_back_subject'] ?? 'Welcome back to {site_name}'),
            'welcome_back_body' => (string) ($stored['welcome_back_body'] ?? "Hi {name},\n\nWelcome back to {site_name}. You signed in at {time_ist}.\n\nIf this wasn't you, please sign out from all devices and contact support@kokomeet.live."),
        ];
    }

    /**
     * Apply stored mail settings to runtime config (skipped in testing unless explicitly forced).
     */
    public function apply(?PlatformSetting $settings = null, bool $force = false): void
    {
        if (app()->environment('testing') && ! $force) {
            return;
        }

        $cfg = $this->resolved($settings);
        $hasDbConfig = false;
        try {
            $row = $settings ?? Cache::remember('platform.settings.row', 60, fn () => PlatformSetting::query()->first());
            $hasDbConfig = $row && is_array($row->mail_settings) && $row->mail_settings !== [];
        } catch (\Throwable) {
            $hasDbConfig = false;
        }

        if (! $hasDbConfig && ! $force) {
            return;
        }

        $scheme = $cfg['encryption'] === 'ssl' ? 'smtps' : 'smtp';
        $updates = [
            'mail.default' => $cfg['mailer'],
            'mail.mailers.smtp.scheme' => $scheme,
            'mail.mailers.smtp.host' => $cfg['host'],
            'mail.mailers.smtp.port' => $cfg['port'],
            'mail.mailers.smtp.username' => $cfg['username'] ?: null,
            'mail.mailers.smtp.password' => $cfg['password'] ?: null,
            'mail.mailers.smtp.timeout' => 10,
            'mail.from.address' => $cfg['from_address'],
            'mail.from.name' => $cfg['from_name'],
        ];

        config($updates);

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
                'error' => mb_substr($e->getMessage(), 0, 200),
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

        $subject = str_replace(array_keys($vars), array_values($vars), $subjectTemplate);
        $body = str_replace(array_keys($vars), array_values($vars), $bodyTemplate);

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
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);

            return false;
        }
    }

    public function forgetCache(): void
    {
        Cache::forget('platform.settings.row');
    }
}
