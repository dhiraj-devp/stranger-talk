<?php

namespace App\Http\Controllers\Admin\Concerns;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

trait RequiresFreshGoogle
{
    protected function freshGoogle(Request $request): ?RedirectResponse
    {
        if (! app()->environment('production') && ! config('services.google.client_id')) {
            return null;
        }

        $at = (int) $request->session()->get('google_authenticated_at', 0);
        if ($at >= now()->subHours(12)->getTimestamp()) {
            return null;
        }

        $previous = url()->previous();
        $prevHost = parse_url($previous, PHP_URL_HOST);
        $intended = ($prevHost && strcasecmp($prevHost, $request->getHost()) === 0)
            ? $previous
            : route('admin.dashboard');
        $request->session()->put('url.intended', $intended);

        return redirect()->route('auth.google.stepup')->withErrors([
            'google' => 'Please verify your identity with Google first, then submit the form again.',
        ]);
    }
}
