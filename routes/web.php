<?php

use App\Http\Controllers\Admin\PanelController;
use App\Http\Controllers\Admin\SeoController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ContentController;
use App\Http\Controllers\GoogleAuthController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\IceServerController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\ManifestController;
use App\Http\Controllers\MatchController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RobotsController;
use App\Http\Controllers\SafetyController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\ToolController;
use App\Http\Controllers\VideoController;
use Illuminate\Support\Facades\Route;

if (app()->runningUnitTests()) {
    Route::get('/__exception', function () {
        throw new RuntimeException('database password hidden');
    });
}

Route::get('/', [PageController::class, 'landing'])->name('landing');
Route::get('/privacy', [PageController::class, 'privacy'])->name('privacy');
Route::get('/terms', [PageController::class, 'terms'])->name('terms');
Route::get('/guidelines', [PageController::class, 'guidelines'])->name('guidelines');
Route::redirect('/community-guidelines', '/guidelines', 301);
Route::redirect('/random-video-chat-india', '/', 301);
Route::redirect('/one-to-one-video-chat', '/random-video-chat', 301);
Route::redirect('/video-chat-with-strangers', '/talk-to-strangers', 301);
Route::redirect('/make-friends-online', '/meet-new-people-online', 301);
Route::redirect('/talk-to-girls-online', '/random-video-chat', 301);
Route::get('/health', HealthController::class)->name('health');
Route::post('/analytics/pulse', [\App\Http\Controllers\AnalyticsController::class, 'pulse'])->middleware('throttle:pulse')->name('analytics.pulse');
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('/robots.txt', RobotsController::class)->name('robots');
Route::get('/site.webmanifest', ManifestController::class)->name('manifest');
Route::get('/blog', [ContentController::class, 'blog'])->name('blog');
Route::get('/guides', [ContentController::class, 'guides'])->name('guides');
Route::get('/blog/{slug}', [ContentController::class, 'post'])->where('slug', '[a-z0-9\-]+')->name('blog.show');
Route::get('/guides/{slug}', [ContentController::class, 'guide'])->where('slug', '[a-z0-9\-]+')->name('guides.show');
Route::get('/conversation-starters', [ToolController::class, 'starters'])->name('tools.starters');
Route::get('/random-question-generator', [ToolController::class, 'questions'])->name('tools.questions');
Route::get('/would-you-rather', [ToolController::class, 'rather'])->name('tools.rather');
Route::get('/random-topic-generator', [ToolController::class, 'topics'])->name('tools.topics');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::get('/auth/google', [GoogleAuthController::class, 'redirect'])->name('auth.google')->middleware('throttle:google');
    Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])->name('auth.google.callback')->middleware('throttle:google');
});

Route::middleware('auth')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
    Route::post('/logout-all', [AuthController::class, 'logoutAll'])->name('logout.all');
    Route::get('/banned', [PageController::class, 'banned'])->name('banned');
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::get('/auth/google/step-up', [GoogleAuthController::class, 'stepUp'])->middleware('throttle:google')->name('auth.google.stepup');
    Route::get('/auth/google/step-up/callback', [GoogleAuthController::class, 'stepUpCallback'])->middleware('throttle:google')->name('auth.google.stepup.callback');
    Route::get('/profile/setup', [ProfileController::class, 'setup'])->name('profile.setup');
    Route::post('/profile/setup', [ProfileController::class, 'storeSetup'])->name('profile.setup.store');
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::post('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/preferences', [ProfileController::class, 'updatePreferences'])->name('preferences.update');
});

Route::middleware(['auth', 'active', 'profile'])->group(function () {
    Route::get('/home', [HomeController::class, 'index'])->name('home');
    Route::get('/blocks', [SafetyController::class, 'index'])->name('blocks');
    Route::delete('/blocks/{block}', [SafetyController::class, 'unblock'])->name('blocks.destroy');
    Route::get('/video', [VideoController::class, 'show'])->name('video');
    Route::get('/api/webrtc/ice-servers', [IceServerController::class, 'show'])
        ->middleware('throttle:30,1')
        ->name('webrtc.ice-servers');
    Route::get('/webrtc.js', function () {
        return response()->file(resource_path('js/webrtc.js'), [
            'Content-Type' => 'application/javascript; charset=UTF-8',
            'Cache-Control' => 'no-cache',
        ]);
    })->name('webrtc.script');

    Route::post('/match/find', [MatchController::class, 'find'])->middleware('throttle:matchmaking')->name('match.find');
    Route::get('/match/poll', [MatchController::class, 'poll'])->middleware('throttle:signal')->name('match.poll');
    Route::post('/match/signal', [MatchController::class, 'signal'])->middleware('throttle:signal')->name('match.signal');
    Route::post('/match/next', [MatchController::class, 'next'])->middleware('throttle:next')->name('match.next');
    Route::post('/match/end', [MatchController::class, 'end'])->name('match.end');
    Route::post('/match/leave', [MatchController::class, 'leave'])->name('match.leave');
    Route::get('/match/messages', [ChatController::class, 'index'])->middleware('throttle:chat_read')->name('match.messages');
    Route::post('/match/messages', [ChatController::class, 'store'])->middleware('throttle:chat')->name('match.messages.store');
    Route::post('/match/report', [SafetyController::class, 'report'])->middleware('throttle:reports')->name('match.report');
    Route::post('/match/block', [SafetyController::class, 'block'])->middleware('throttle:blocks')->name('match.block');
});

Route::middleware(['auth', 'active'])->prefix('admin')->name('admin.')->group(function () {
    Route::middleware('staff:moderator')->group(function () {
        Route::get('/', [PanelController::class, 'dashboard'])->name('dashboard');
        Route::get('/live', [PanelController::class, 'live'])->name('live');
        Route::get('/users', [PanelController::class, 'users'])->name('users');
        Route::get('/users/{user}', [PanelController::class, 'showUser'])->name('users.show');
        Route::post('/users/{user}/ban', [PanelController::class, 'ban'])->name('users.ban');
        Route::post('/users/{user}/unban', [PanelController::class, 'unban'])->name('users.unban');
        Route::get('/bans', [PanelController::class, 'bans'])->name('bans');
        Route::post('/bans/{ban}', [PanelController::class, 'reviseBan'])->name('bans.revise');
        Route::get('/matches', [PanelController::class, 'matches'])->name('matches');
        Route::get('/matches/{match}', [PanelController::class, 'showMatch'])->name('matches.show');
        Route::get('/reports', [PanelController::class, 'reports'])->name('reports');
        Route::post('/reports/{report}', [PanelController::class, 'updateReport'])->name('reports.update');
    });
    Route::middleware('staff:analyst,moderator')->group(function () {
        Route::get('/analytics/{section?}', [\App\Http\Controllers\Admin\AnalyticsController::class, 'show'])->name('analytics');
        Route::get('/analytics/{section}/export', [\App\Http\Controllers\Admin\AnalyticsController::class, 'export'])->name('analytics.export');
    });
    Route::middleware('admin')->group(function () {
    Route::post('/users/{user}', [PanelController::class, 'updateUser'])->name('users.update');
    Route::delete('/users/{user}', [PanelController::class, 'destroy'])->name('users.destroy');
    Route::get('/settings', [PanelController::class, 'settings'])->name('settings');
    Route::post('/settings', [PanelController::class, 'updateSettings'])->name('settings.update');
    Route::get('/mail', [PanelController::class, 'mailSettings'])->name('mail');
    Route::post('/mail', [PanelController::class, 'updateMailSettings'])->name('mail.update');
    Route::post('/mail/test', [PanelController::class, 'sendTestMail'])->name('mail.test');
    Route::post('/mail/templates/{template}', [PanelController::class, 'updateMailTemplate'])
        ->whereIn('template', ['welcome', 'login'])
        ->name('mail.templates.update');
    Route::post('/mail/templates/{template}/reset', [PanelController::class, 'resetMailTemplate'])
        ->whereIn('template', ['welcome', 'login'])
        ->name('mail.templates.reset');
    Route::post('/mail/templates/{template}/preview', [PanelController::class, 'previewMailTemplate'])
        ->whereIn('template', ['welcome', 'login'])
        ->name('mail.templates.preview');
    Route::get('/audit', [PanelController::class, 'audit'])->name('audit');
    Route::get('/audit/export', [PanelController::class, 'exportAudit'])->name('audit.export');
    Route::get('/health', [PanelController::class, 'health'])->name('health');
    Route::get('/seo', [SeoController::class, 'overview'])->name('seo');
    Route::get('/seo/settings', [SeoController::class, 'settings'])->name('seo.edit');
    Route::post('/seo/settings', [SeoController::class, 'updateSettings'])->name('seo.settings');
    Route::get('/content', [SeoController::class, 'contents'])->name('content');
    Route::get('/content/create', [SeoController::class, 'createContent'])->name('content.create');
    Route::post('/content', [SeoController::class, 'storeContent'])->name('content.store');
    Route::get('/content/{content}/edit', [SeoController::class, 'editContent'])->name('content.edit');
    Route::put('/content/{content}', [SeoController::class, 'updateContent'])->name('content.update');
    Route::delete('/content/{content}', [SeoController::class, 'destroyContent'])->name('content.destroy');
    Route::post('/categories', [SeoController::class, 'storeCategory'])->name('categories.store');
    Route::post('/tags', [SeoController::class, 'storeTag'])->name('tags.store');
    Route::post('/authors', [SeoController::class, 'storeAuthor'])->name('authors.store');
    Route::get('/media', [SeoController::class, 'media'])->name('media');
    Route::post('/media', [SeoController::class, 'storeMedia'])->name('media.store');
    Route::delete('/media/{medium}', [SeoController::class, 'destroyMedia'])->name('media.destroy');
    Route::get('/redirects', [SeoController::class, 'redirects'])->name('redirects');
    Route::post('/redirects', [SeoController::class, 'storeRedirect'])->name('redirects.store');
    Route::delete('/redirects/{redirect}', [SeoController::class, 'destroyRedirect'])->name('redirects.destroy');
    Route::get('/navigation', [SeoController::class, 'navigation'])->name('navigation');
    Route::post('/navigation', [SeoController::class, 'storeNavigation'])->name('navigation.store');
    Route::delete('/navigation/{item}', [SeoController::class, 'destroyNavigation'])->name('navigation.destroy');
    });
});

Route::get('/{slug}', [ContentController::class, 'page'])->where('slug', '[a-z0-9\-]+')->name('content.page');
