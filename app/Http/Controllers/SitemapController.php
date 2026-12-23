<?php

namespace App\Http\Controllers;

use App\Models\Content;
use App\Models\SeoRedirect;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\File;

class SitemapController extends Controller
{
    public function __invoke()
    {
        $site = SiteSetting::current();
        $urls = [
            [$site->absolute('/'), $this->mtime(resource_path('views/landing.blade.php'))],
            [$site->absolute('/privacy'), $this->mtime(resource_path('views/legal/privacy.blade.php'))],
            [$site->absolute('/terms'), $this->mtime(resource_path('views/legal/terms.blade.php'))],
            [$site->absolute('/guidelines'), $this->mtime(resource_path('views/legal/guidelines.blade.php'))],
            [$site->absolute('/blog'), null],
            [$site->absolute('/guides'), null],
            [$site->absolute('/conversation-starters'), $this->mtime(app_path('Support/ConversationPrompts.php'))],
            [$site->absolute('/random-question-generator'), $this->mtime(app_path('Support/ConversationPrompts.php'))],
            [$site->absolute('/would-you-rather'), $this->mtime(app_path('Support/ConversationPrompts.php'))],
            [$site->absolute('/random-topic-generator'), $this->mtime(app_path('Support/ConversationPrompts.php'))],
        ];

        if (! $site->robots_disallow_all) {
            try {
                $baseHost = parse_url($site->absolute('/'), PHP_URL_HOST);
                $consolidated = [
                    '/community-guidelines',
                    '/random-video-chat-india',
                    '/one-to-one-video-chat',
                    '/video-chat-with-strangers',
                    '/make-friends-online',
                    '/talk-to-girls-online',
                ];
                $redirected = array_merge($consolidated, SeoRedirect::map()->keys()->all());

                Content::query()->public()
                    ->where('robots_index', true)
                    ->whereIn('type', ['page', 'post', 'guide', 'faq', 'glossary'])
                    ->orderBy('id')
                    ->each(function (Content $content) use (&$urls, $site, $baseHost, $redirected) {
                        $path = $content->publicPath();
                        if (in_array($path, $redirected, true)) {
                            return;
                        }
                        if ($this->canonicalOverridesSelf($content->canonical, $path, $baseHost)) {
                            return;
                        }
                        $urls[] = [$site->absolute($path), optional($content->updated_at)->toAtomString()];
                    });
            } catch (\Throwable) {
                // Static pages still ship if the content table is unavailable.
            }
        }

        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
        foreach ($urls as [$loc, $lastmod]) {
            $xml .= '<url><loc>'.e($loc).'</loc>';
            if ($lastmod) {
                $xml .= '<lastmod>'.e($lastmod).'</lastmod>';
            }
            $xml .= '</url>';
        }
        $xml .= '</urlset>';

        return response($xml, 200, [
            'Content-Type' => 'application/xml; charset=UTF-8',
            'Cache-Control' => 'public, max-age=300',
        ]);
    }

    private function canonicalOverridesSelf(?string $canonical, string $publicPath, ?string $baseHost): bool
    {
        if (! $canonical) {
            return false;
        }
        if (str_starts_with($canonical, 'http')) {
            $host = parse_url($canonical, PHP_URL_HOST);
            if (is_string($host) && is_string($baseHost) && strcasecmp($host, $baseHost) !== 0) {
                return true;
            }
            $path = rtrim((string) parse_url($canonical, PHP_URL_PATH), '/') ?: '/';

            return $path !== $publicPath;
        }

        $path = rtrim($canonical, '/') ?: '/';

        return $path !== $publicPath;
    }

    private function mtime(string $path): ?string
    {
        return File::exists($path) ? date(DATE_ATOM, File::lastModified($path)) : null;
    }
}
