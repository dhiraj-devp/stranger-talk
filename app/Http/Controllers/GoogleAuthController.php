<?php

namespace App\Http\Controllers;

use App\Services\AnalyticsRecorder;
use App\Services\GoogleAccountService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Laravel\Socialite\Facades\Socialite;
use RuntimeException;

class GoogleAuthController extends Controller
{
    public function redirect(): RedirectResponse
    {
        if (! config('services.google.client_id') || ! config('services.google.client_secret') || ! config('services.google.redirect')) {
            return redirect()->route('login')->withErrors([
                'google' => 'Google sign-in is not configured yet.',
            ]);
        }

        app(AnalyticsRecorder::class)->track(null, 'signup_started', ['path' => '/auth/google']);

        return Socialite::driver('google')->scopes(['openid', 'profile', 'email'])->redirect();
    }

    public function stepUp(): RedirectResponse
    {
        if (! config('services.google.client_id') || ! config('services.google.client_secret') || ! config('services.google.redirect')) {
            return back()->withErrors(['google' => 'Google sign-in is not configured yet.']);
        }

        $redirectUri = route('auth.google.stepup.callback');

        return Socialite::driver('google')
            ->redirectUrl($redirectUri)
            ->with(['prompt' => 'login'])
            ->scopes(['openid', 'profile', 'email'])
            ->redirect();
    }

    public function stepUpCallback(Request $request): RedirectResponse
    {
        try {
            $google = Socialite::driver('google')
                ->redirectUrl(route('auth.google.stepup.callback'))
                ->user();
        } catch (\Throwable) {
            Log::warning('Google step-up verification failed.');

            return redirect()->route('admin.dashboard')->withErrors([
                'google' => 'Google verification was cancelled or could not be completed.',
            ]);
        }

        $user = $request->user();
        if (! $user || ($user->google_id && ! hash_equals((string) $user->google_id, (string) $google->getId()))) {
            return redirect()->route('admin.dashboard')->withErrors([
                'google' => 'Verification must use the same Google account linked to your admin profile.',
            ]);
        }

        $request->session()->put('google_authenticated_at', now()->getTimestamp());

        return redirect()->intended(route('admin.dashboard'))->with('status', 'Identity verified.');
    }

    public function callback(GoogleAccountService $accounts): RedirectResponse
    {
        try {
            $google = Socialite::driver('google')->user();
            $user = $accounts->authenticate($google);
        } catch (RuntimeException $e) {
            return redirect()->route('login')->withErrors(['google' => $e->getMessage()]);
        } catch (\Throwable) {
            Log::warning('Google sign-in failed.');

            return redirect()->route('login')->withErrors([
                'google' => 'Google sign-in was cancelled or could not be completed.',
            ]);
        }

        // Preserve ban state — never overwrite banned status on re-login.
        if ($user->isBanned()) {
            Auth::login($user, false);
            request()->session()->regenerate();

            return redirect()->route('banned');
        }

        $remember = $user->staffRole() === 'member';
        Auth::login($user, $remember);
        request()->session()->regenerate();
        $user->forceFill(['status' => 'active', 'last_seen_at' => now()])->save();
        request()->session()->put('google_authenticated_at', now()->getTimestamp());
        app(AnalyticsRecorder::class)->track($user, 'login');
        $mailService = app(\App\Services\MailSettingsService::class);
        if ($user->wasRecentlyCreated) {
            app(AnalyticsRecorder::class)->track($user, 'signup_completed');
            $mailService->notifyNewRegistration($user, 'google');
            $mailService->notifyWelcome($user);
        } else {
            $mailService->notifyWelcomeBack($user);
        }

        if (! $user->profileComplete()) {
            return redirect()->route('profile.setup');
        }

        return redirect()->intended(route('home'));
    }
}
