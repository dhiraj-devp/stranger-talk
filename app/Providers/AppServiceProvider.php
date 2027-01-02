<?php

namespace App\Providers;

use App\Models\NavigationItem;
use App\Models\Report;
use App\Models\SiteSetting;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        if (! $this->app->environment('testing')) {
            try {
                $settings = Cache::remember('platform.settings.row', 60, fn () => \App\Models\PlatformSetting::query()->first());
                if ($settings) {
                    config(['features.preference_matching' => (bool) $settings->preference_matching]);
                    if (is_array($settings->limits)) {
                        config(['platform.limits' => array_merge(config('platform.limits'), $settings->limits)]);
                    }
                    app(\App\Services\MailSettingsService::class)->apply($settings);
                }
            } catch (\Throwable) {
            }
        }

        if ($this->app->environment('production')) {
            config(['app.debug' => false]);
        }
        if (! config('app.debug')) {
            ini_set('display_errors', '0');
            ini_set('display_startup_errors', '0');
        }

        Password::defaults(fn () => Password::min(8)->letters()->numbers());

        View::composer('*', function ($view) {
            $data = $view->getData();
            if (! array_key_exists('brand', $data)) {
                $view->with('brand', SiteSetting::current());
            }
            if (! array_key_exists('headerNav', $data)) {
                $view->with('headerNav', NavigationItem::placed('header'));
            }
            if (! array_key_exists('footerNav', $data)) {
                $view->with('footerNav', NavigationItem::placed('footer'));
            }
        });

        View::composer('layouts.admin', function ($view) {
            try {
                $view->with('pendingReports', Report::query()->where('status', Report::PENDING)->count());
            } catch (\Throwable) {
                $view->with('pendingReports', 0);
            }
        });

        foreach (['login', 'register', 'password' => 'password_reset', 'matchmaking', 'next', 'reports', 'blocks', 'signal', 'google', 'chat', 'chat_read', 'pulse', 'api'] as $name => $key) {
            if (is_int($name)) {
                $name = $key;
            }
            RateLimiter::for($name, function (Request $request) use ($key, $name) {
                $bucket = $request->user()?->id ?: strtolower((string) $request->input('email')).'|'.$request->ip();
                $default = match ($key) {
                    'chat_read', 'api' => 120,
                    'pulse' => 30,
                    default => 60,
                };

                return Limit::perMinute(max(1, (int) config('platform.limits.'.$key, $default)))->by($name.$bucket);
            });
        }
    }
}
