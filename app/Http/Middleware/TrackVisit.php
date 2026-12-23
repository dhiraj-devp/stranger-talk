<?php

namespace App\Http\Middleware;

use App\Models\PageView;
use App\Models\Visit;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class TrackVisit
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) $request->cookie('koko_vid', '');
        $needsCookie = ! preg_match('/^[A-Za-z0-9]{32}$/', $key);
        if ($needsCookie) {
            $key = Str::random(32);
        }

        $isCandidate = $this->shouldTrackRequest($request);
        if ($isCandidate && $needsCookie) {
            cookie()->queue(cookie('koko_vid', $key, 60 * 24, '/', null, $request->isSecure(), true, false, 'lax'));
        }

        $response = $next($request);

        if (! $isCandidate || $response->getStatusCode() >= 300) {
            return $response;
        }

        try {
            $ipHash = $this->anonymizedIp($request->ip());
            $visit = Visit::query()->firstOrCreate(
                ['key' => $key],
                [
                    'first_path' => $this->path($request),
                    'referrer_host' => $this->referrer($request),
                    'device' => $this->device($request),
                    'country' => $this->country($request),
                    'ip_address' => $ipHash,
                    'started_at' => now(),
                ]
            );
            if ($ipHash && $visit->ip_address === null) {
                $visit->forceFill(['ip_address' => $ipHash])->save();
            }

            PageView::query()->create([
                'visit_id' => $visit->id,
                'path' => $this->path($request),
                'duration' => 0,
                'entered_at' => now(),
            ]);
        } catch (\Throwable) {
            return $response;
        }

        return $response;
    }

    private function shouldTrackRequest(Request $request): bool
    {
        if (! $request->isMethod('GET') || $request->expectsJson()) {
            return false;
        }

        if ($request->is(
            'admin', 'admin/*', 'match/*', 'api/*', 'api/webrtc/*', 'up', 'health', 'webrtc.js',
            'analytics/*', 'sitemap.xml', 'robots.txt', 'site.webmanifest', 'favicon.ico', 'favicon.svg',
            'login', 'auth', 'auth/*'
        )) {
            return false;
        }

        $agent = strtolower((string) $request->userAgent());
        if ($agent !== '' && preg_match('/bot|crawl|spider|slurp|mediapartners|facebookexternalhit|lighthouse|headless|uptime|pingdom|curl|wget|python-requests/', $agent)) {
            return false;
        }

        return true;
    }

    private function anonymizedIp(?string $ip): ?string
    {
        if (! is_string($ip) || ! filter_var($ip, FILTER_VALIDATE_IP)) {
            return null;
        }

        $key = (string) config('app.key', 'kokomeet');

        return substr(hash_hmac('sha256', $ip, $key), 0, 32);
    }

    private function path(Request $request): string
    {
        return mb_substr('/'.ltrim($request->path(), '/'), 0, 190);
    }

    private function referrer(Request $request): ?string
    {
        $host = parse_url((string) $request->headers->get('referer'), PHP_URL_HOST);

        return is_string($host) && $host !== '' && $host !== $request->getHost()
            ? mb_substr($host, 0, 190)
            : null;
    }

    private function device(Request $request): string
    {
        $agent = strtolower((string) $request->userAgent());
        if (str_contains($agent, 'ipad') || str_contains($agent, 'tablet')) {
            return 'tablet';
        }
        if (str_contains($agent, 'mobile') || str_contains($agent, 'android') || str_contains($agent, 'iphone')) {
            return 'mobile';
        }

        return 'desktop';
    }

    private function country(Request $request): ?string
    {
        $code = strtoupper(substr((string) $request->headers->get('CF-IPCountry'), 0, 2));

        return preg_match('/^[A-Z]{2}$/', $code) ? $code : null;
    }
}
