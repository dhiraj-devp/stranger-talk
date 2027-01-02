<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\RequiresFreshGoogle;
use App\Http\Controllers\Controller;
use App\Models\AnalyticsEvent;
use App\Models\AuditLog;
use App\Models\DailyMetric;
use App\Models\Ban;
use App\Models\MatchEvent;
use App\Models\Report;
use App\Models\User;
use App\Models\VideoMatch;
use App\Services\AdminMetrics;
use App\Services\EmailTemplateSanitizer;
use App\Services\MailSettingsService;
use App\Services\SafetyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

class PanelController extends Controller
{
    use RequiresFreshGoogle;
    public function dashboard(AdminMetrics $metrics): View
    {
        $stats = $metrics->dashboardStats();
        $health = app(\App\Http\Controllers\HealthController::class)()->getData(true);

        return view('admin.dashboard', [
            'stats' => $stats,
            'alerts' => $metrics->alerts($health, $stats),
            'growthTrend' => $metrics->growthTrend(7),
            'matching' => $metrics->matchingDiagnostics(now()->subDays(6), now()),
            'recentReports' => Report::query()->with(['reporter:id,name', 'reported:id,name'])->latest()->limit(5)->get(),
            'recentMatches' => VideoMatch::query()
                ->select(['id', 'user_one_id', 'user_two_id', 'status', 'end_reason', 'created_at'])
                ->with(['userOne:id,name', 'userTwo:id,name'])
                ->latest()
                ->limit(5)
                ->get(),
            'recentAudit' => AuditLog::query()->with('admin:id,name')->latest('id')->limit(5)->get(),
            'health' => $health,
            'needsReview' => (int) ($stats['needs_review'] ?? 0),
        ]);
    }

    public function live(): View
    {
        return view('admin.live', [
            'searching' => User::query()->where('status', User::SEARCHING)->latest('last_seen_at')->limit(50)->get(),
            'calls' => VideoMatch::query()
                ->select(['id', 'user_one_id', 'user_two_id', 'status', 'created_at'])
                ->with(['userOne:id,name', 'userTwo:id,name'])
                ->whereIn('status', [VideoMatch::CONNECTING, VideoMatch::CONNECTED])
                ->latest()
                ->limit(50)
                ->get(),
        ]);
    }

    public function users(Request $request): View
    {
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $role = (string) $request->query('role', '');
        $sort = in_array($request->query('sort'), ['name', 'email', 'created_at', 'last_seen_at', 'status'], true) ? $request->query('sort') : 'created_at';
        $dir = $request->query('dir') === 'asc' ? 'asc' : 'desc';
        $users = User::query()
            ->withCount('reportsReceived')
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($query) use ($q) {
                    $query->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%");
                    if (ctype_digit($q)) {
                        $query->orWhere('id', (int) $q);
                    }
                });
            })
            ->when(in_array($status, [User::ACTIVE, User::OFFLINE, User::SEARCHING, User::IN_CALL, User::BANNED], true), fn ($query) => $query->where('status', $status))
            ->when(in_array($role, ['member', 'analyst', 'moderator', 'admin'], true), function ($query) use ($role) {
                $role === 'admin'
                    ? $query->where(fn ($query) => $query->where('is_admin', true)->orWhere('role', 'admin'))
                    : $query->where('role', $role)->where('is_admin', false);
            })
            ->when($request->filled('country'), fn ($query) => $query->where('country_code', strtoupper((string) $request->query('country'))))
            ->when(in_array($request->query('gender'), User::GENDERS, true), fn ($query) => $query->where('gender', $request->query('gender')))
            ->when($request->filled('from'), fn ($query) => $query->where('created_at', '>=', $request->date('from')))
            ->orderBy($sort, $dir)
            ->paginate(20)
            ->withQueryString();

        $summary = [
            'total' => User::query()->count(),
            'online' => User::query()->where('last_seen_at', '>=', now()->subMinutes(2))->count(),
            'searching' => User::query()->where('status', User::SEARCHING)->count(),
            'banned' => User::query()->where('status', User::BANNED)->count(),
        ];

        return view('admin.users', [
            'users' => $users,
            'q' => $q,
            'status' => $status,
            'role' => $role,
            'sort' => $sort,
            'dir' => $dir,
            'summary' => $summary,
        ]);
    }

    public function showUser(User $user): View
    {
        return view('admin.user', [
            'user' => $user,
            'reports' => Report::query()->with('reporter:id,name')->where('reported_user_id', $user->id)->latest()->limit(20)->get(),
            'matches' => VideoMatch::query()->select(['id', 'user_one_id', 'user_two_id', 'status', 'end_reason', 'connected_at', 'ended_at', 'created_at'])->forUser($user->id)->latest()->limit(20)->get(),
            'audit' => AuditLog::query()->with('admin:id,name')->where('target_type', 'User')->where('target_id', $user->id)->latest('id')->limit(20)->get(),
            'counts' => [
                'reports' => Report::query()->where('reported_user_id', $user->id)->count(),
                'matches' => VideoMatch::query()->forUser($user->id)->count(),
                'bans' => Ban::query()->where('user_id', $user->id)->count(),
            ],
        ]);
    }

    public function ban(Request $request, User $user, SafetyService $safety, AdminMetrics $metrics): RedirectResponse
    {
        if ($redirect = $this->freshGoogle($request)) {
            return $redirect;
        }
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'permanent' => ['nullable', 'boolean'],
        ]);

        $until = $request->boolean('permanent') ? null : now()->addHours((int) ($data['hours'] ?? 24));
        $safety->ban($user, $request->user(), $data['reason'], $until, $data['notes'] ?? null, $request->ip());
        $metrics->forgetDashboardCache();

        return back()->with('status', 'User banned.');
    }

    public function unban(Request $request, User $user, SafetyService $safety, AdminMetrics $metrics): RedirectResponse
    {
        if ($redirect = $this->freshGoogle($request)) {
            return $redirect;
        }
        $safety->unban($user, $request->user(), $request->ip());
        $metrics->forgetDashboardCache();

        return back()->with('status', 'User unbanned.');
    }

    public function updateUser(Request $request, User $user, SafetyService $safety, AdminMetrics $metrics): RedirectResponse
    {
        if ($redirect = $this->freshGoogle($request)) {
            return $redirect;
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'gender' => ['nullable', 'in:male,female,other,undisclosed'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'role' => ['required', 'in:member,analyst,moderator,admin'],
            'status' => ['required', 'in:active,offline,searching,in_call,banned'],
        ]);
        if ($user->is($request->user()) && $data['role'] !== 'admin') {
            return back()->withErrors(['role' => 'You cannot remove your own admin access.']);
        }
        $adminCount = User::query()->where('is_admin', true)->orWhere('role', 'admin')->count();
        if ($user->staffRole() === 'admin' && $data['role'] !== 'admin' && $adminCount <= 1) {
            return back()->withErrors(['role' => 'The last administrator cannot be demoted.']);
        }
        $wasBanned = $user->isBanned();
        $user->forceFill([
            'name' => $data['name'],
            'gender' => ($data['gender'] ?? null) ?: null,
            'country_code' => ! empty($data['country_code']) ? strtoupper($data['country_code']) : null,
            'role' => $data['role'],
            'status' => $data['status'],
            'is_admin' => $data['role'] === 'admin',
        ])->save();
        if ($data['status'] === User::BANNED && ! $wasBanned) {
            $safety->ban($user, $request->user(), 'Banned via user edit', null, null, $request->ip());
        } elseif ($data['status'] !== User::BANNED && $wasBanned) {
            $safety->unban($user, $request->user(), $request->ip());
        }
        \App\Models\AuditLog::write($request->user(), 'update_user', $user, ['role' => $data['role'], 'status' => $data['status']], $request->ip());
        $metrics->forgetDashboardCache();

        return back()->with('status', 'User updated.');
    }

    public function destroy(Request $request, User $user, AdminMetrics $metrics): RedirectResponse
    {
        if ($redirect = $this->freshGoogle($request)) {
            return $redirect;
        }
        $data = $request->validate(['confirm_email' => ['required', 'email']]);
        if ($user->id === $request->user()->id || strcasecmp($data['confirm_email'], $user->email) !== 0) {
            return back()->withErrors(['confirm_email' => 'Type the user email to confirm deletion.']);
        }
        $admins = User::query()->where(fn ($query) => $query->where('is_admin', true)->orWhere('role', 'admin'))->count();
        if ($user->staffRole() === 'admin' && $admins <= 1) {
            return back()->withErrors(['confirm_email' => 'The last administrator cannot be deleted.']);
        }

        \App\Models\AuditLog::write($request->user(), 'delete_user', $user, [], $request->ip());
        $user->tokens()->delete();
        $user->delete();
        $metrics->forgetDashboardCache();

        return redirect()->route('admin.users')->with('status', 'User deleted.');
    }

    public function reports(Request $request): View
    {
        $status = (string) $request->query('status', Report::PENDING);
        if (! in_array($status, [Report::PENDING, Report::REVIEWING, Report::RESOLVED, Report::REJECTED], true)) {
            $status = Report::PENDING;
        }
        $reason = (string) $request->query('reason', '');
        $hot = Report::query()
            ->select('reported_user_id')
            ->where('status', Report::PENDING)
            ->where('created_at', '>=', now()->subDay())
            ->groupBy('reported_user_id')
            ->havingRaw('count(*) >= 3')
            ->pluck('reported_user_id');

        $statusCounts = Report::query()
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $reports = Report::query()->with(['reporter:id,name', 'reported:id,name,status', 'moderator:id,name'])
            ->where('status', $status)
            ->when(in_array($reason, Report::REASONS, true), fn ($query) => $query->where('reason', $reason))
            ->when($request->filled('from'), fn ($query) => $query->where('created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($query) => $query->where('created_at', '<=', $request->date('to')->endOfDay()))
            ->when($status === Report::PENDING && $hot->isNotEmpty(), function ($query) use ($hot) {
                $placeholders = implode(',', array_fill(0, $hot->count(), '?'));
                $query->orderByRaw("case when reported_user_id in ({$placeholders}) then 0 else 1 end", $hot->all());
            })
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return view('admin.reports', [
            'reports' => $reports,
            'status' => $status,
            'reason' => $reason,
            'reasons' => Report::REASONS,
            'statusCounts' => $statusCounts,
            'hot' => $hot,
            'staff' => User::query()->where('is_admin', true)->orWhereIn('role', ['admin', 'moderator'])->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function updateReport(Request $request, Report $report, AdminMetrics $metrics): RedirectResponse
    {
        $this->authorize('update', $report);
        $data = $request->validate([
            'status' => ['required', 'in:pending,reviewing,resolved,rejected'],
            'moderator_notes' => ['nullable', 'string', 'max:1000'],
            'moderator_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        if (! empty($data['moderator_id'])) {
            $assignee = User::query()->find($data['moderator_id']);
            if (! $assignee || ! in_array($assignee->staffRole(), ['admin', 'moderator'], true)) {
                return back()->withErrors(['moderator_id' => 'Assignee must be a moderator or administrator.']);
            }
        }
        $report->fill([
            'status' => $data['status'],
            'moderator_notes' => $data['moderator_notes'] ?? $report->moderator_notes,
            'moderator_id' => $data['moderator_id'] ?? $request->user()->id,
        ])->save();

        $action = $data['status'] === Report::RESOLVED ? 'resolve_report' : ($data['status'] === Report::REJECTED ? 'reject_report' : 'review_report');
        \App\Models\AuditLog::write($request->user(), $action, $report, ['status' => $data['status']], $request->ip());
        $metrics->forgetDashboardCache();

        return back()->with('status', 'Report updated.');
    }

    public function bans(Request $request): View
    {
        $state = (string) $request->query('state', '');
        $q = trim((string) $request->query('q', ''));
        $bans = Ban::query()->with(['user:id,name,email', 'admin:id,name'])
            ->when($q !== '', fn ($query) => $query->whereHas('user', fn ($query) => $query->where('name', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")))
            ->when($state === 'lifted', fn ($query) => $query->whereNotNull('lifted_at'))
            ->when($state === 'permanent', fn ($query) => $query->whereNull('lifted_at')->where('permanent', true))
            ->when($state === 'active', fn ($query) => $query->whereNull('lifted_at')->where(fn ($query) => $query->where('permanent', true)->orWhere('banned_until', '>', now())->orWhereNull('banned_until')))
            ->when($state === 'expired', fn ($query) => $query->whereNull('lifted_at')->where('permanent', false)->where('banned_until', '<', now()))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        $summary = [
            'active' => Ban::query()->whereNull('lifted_at')->where(fn ($query) => $query->where('permanent', true)->orWhere('banned_until', '>', now())->orWhereNull('banned_until'))->count(),
            'permanent' => Ban::query()->whereNull('lifted_at')->where('permanent', true)->count(),
            'expired' => Ban::query()->whereNull('lifted_at')->where('permanent', false)->where('banned_until', '<', now())->count(),
            'lifted' => Ban::query()->whereNotNull('lifted_at')->count(),
        ];

        return view('admin.bans', ['bans' => $bans, 'state' => $state, 'q' => $q, 'summary' => $summary]);
    }

    public function matches(Request $request): View
    {
        $status = (string) $request->query('status', '');
        $reason = (string) $request->query('end_reason', '');
        $matches = VideoMatch::query()
            ->select(['id', 'user_one_id', 'user_two_id', 'status', 'end_reason', 'created_at', 'updated_at', 'ended_at'])
            ->with(['userOne:id,name', 'userTwo:id,name'])
            ->when(in_array($status, ['waiting', 'connecting', 'connected', 'ended', 'failed', 'expired'], true), fn ($query) => $query->where('status', $status))
            ->when(in_array($reason, ['end', 'next', 'disconnect'], true), fn ($query) => $query->where('end_reason', $reason))
            ->when($request->filled('from'), fn ($query) => $query->where('created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($query) => $query->where('created_at', '<=', $request->date('to')->endOfDay()))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('admin.matches', compact('matches', 'status', 'reason'));
    }

    public function audit(Request $request): View
    {
        return view('admin.audit', [
            'logs' => $this->auditQuery($request)->paginate(30)->withQueryString(),
            'action' => (string) $request->query('action', ''),
            'q' => trim((string) $request->query('q', '')),
        ]);
    }

    public function exportAudit(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        AuditLog::write($request->user(), 'export_audit', null, [], $request->ip());

        return response()->streamDownload(function () use ($request) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['When', 'Admin', 'Action', 'Target', 'IP']);
            $this->auditQuery($request)->limit(5000)->get()->each(function (AuditLog $log) use ($out) {
                fputcsv($out, [
                    $log->created_at,
                    AnalyticsController::safeCsv($log->admin->name ?? ''),
                    AnalyticsController::safeCsv($log->action),
                    AnalyticsController::safeCsv(trim($log->target_type.' '.$log->target_id)),
                    AnalyticsController::safeCsv($log->ip_address),
                ]);
            });
            fclose($out);
        }, 'audit.csv', ['Content-Type' => 'text/csv']);
    }

    public function health(): View
    {
        return view('admin.health', ['health' => app(\App\Http\Controllers\HealthController::class)()->getData(true)]);
    }

    public function showMatch(VideoMatch $match): View
    {
        $match->load(['userOne:id,name,email', 'userTwo:id,name,email']);
        $seconds = ($match->created_at && ($match->ended_at || $match->updated_at))
            ? $match->created_at->diffInSeconds($match->ended_at ?: $match->updated_at)
            : 0;

        return view('admin.match', [
            'match' => $match,
            'seconds' => (int) $seconds,
            'events' => \App\Models\MatchEvent::query()->where('match_id', $match->id)->orderBy('id')->get(),
        ]);
    }

    public function reviseBan(Request $request, \App\Models\Ban $ban, SafetyService $safety, AdminMetrics $metrics): RedirectResponse
    {
        if ($redirect = $this->freshGoogle($request)) {
            return $redirect;
        }
        $data = $request->validate([
            'hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'lift' => ['nullable', 'boolean'],
        ]);
        if ($request->boolean('lift')) {
            if ($ban->user) {
                $safety->unban($ban->user, $request->user(), $request->ip());
            } else {
                $ban->forceFill(['lifted_at' => now()])->save();
            }
        } else {
            $safety->reviseBan($ban, $request->user(), now()->addHours((int) ($data['hours'] ?? 24)), $request->ip());
        }
        $metrics->forgetDashboardCache();

        return back()->with('status', 'Ban updated.');
    }

    public function settings(): View
    {
        return view('admin.settings', [
            'settings' => \App\Models\PlatformSetting::current(),
            'limits' => config('platform.limits'),
        ]);
    }

    public function updateSettings(Request $request, AdminMetrics $metrics): RedirectResponse
    {
        if ($redirect = $this->freshGoogle($request)) {
            return $redirect;
        }
        $limits = [];
        foreach (array_keys(config('platform.limits')) as $key) {
            $limits[$key] = min(10000, max(1, (int) $request->input('limits.'.$key, config('platform.limits.'.$key))));
        }
        $settings = \App\Models\PlatformSetting::current();
        $settings->fill([
            'preference_matching' => $request->boolean('preference_matching'),
            'limits' => $limits,
        ])->save();
        config([
            'features.preference_matching' => $settings->preference_matching,
            'platform.limits' => $limits,
        ]);
        \App\Models\AuditLog::write($request->user(), 'update_settings', $settings, [
            'preference_matching' => $settings->preference_matching,
        ], $request->ip());
        Cache::forget('platform.settings.row');
        $metrics->forgetDashboardCache();

        return back()->with('status', 'Settings saved.');
    }

    public function mailSettings(Request $request, MailSettingsService $mailSettings): View
    {
        $mail = $mailSettings->resolved();
        $tab = $request->query('tab') === 'templates' ? 'templates' : 'smtp';
        $templateDefs = $mailSettings->templateDefinitions();
        $templates = [];
        foreach (array_keys($templateDefs) as $key) {
            $templates[$key] = $mailSettings->getTemplate($key);
        }

        return view('admin.mail', [
            'mail' => $mail,
            'decryptFailed' => (bool) ($mail['decrypt_failed'] ?? false),
            'tab' => $tab,
            'templateDefs' => $templateDefs,
            'templates' => $templates,
        ]);
    }

    public function updateMailSettings(Request $request, MailSettingsService $mailSettings): RedirectResponse
    {
        $data = $request->validate([
            'mailer' => ['required', 'in:smtp,log'],
            'host' => ['required', 'string', 'max:255'],
            'port' => ['required', 'integer', 'min:1', 'max:65535'],
            'encryption' => ['required', 'in:ssl,tls,none'],
            'username' => ['nullable', 'string', 'max:255'],
            'password' => ['nullable', 'string', 'max:255'],
            'clear_password' => ['nullable', 'boolean'],
            'from_address' => ['required', 'email', 'max:255'],
            'from_name' => ['required', 'string', 'max:120'],
            'notify_email' => ['required', 'email', 'max:255'],
        ]);

        $settings = \App\Models\PlatformSetting::current();
        $existing = $mailSettings->readRaw()['data'];

        $password = (string) ($existing['password'] ?? '');
        if ($request->boolean('clear_password')) {
            $password = '';
        } elseif (($data['password'] ?? '') !== '') {
            $password = (string) $data['password'];
        }

        $newMailConfig = [
            'mailer' => $data['mailer'],
            'host' => trim($data['host']),
            'port' => (int) $data['port'],
            'encryption' => $data['encryption'],
            'username' => trim((string) ($data['username'] ?? '')),
            'password' => $password,
            'from_address' => trim($data['from_address']),
            'from_name' => trim($data['from_name']),
            'notify_new_registration' => array_key_exists('notify_new_registration', $existing) ? (bool) $existing['notify_new_registration'] : true,
            'notify_email' => trim($data['notify_email']),
            'welcome_enabled' => array_key_exists('welcome_enabled', $existing) ? (bool) $existing['welcome_enabled'] : true,
            'welcome_subject' => (string) ($existing['welcome_subject'] ?? MailSettingsService::DEFAULT_WELCOME_SUBJECT),
            'welcome_body' => (string) ($existing['welcome_body'] ?? MailSettingsService::DEFAULT_WELCOME_BODY),
            'welcome_back_enabled' => array_key_exists('welcome_back_enabled', $existing) ? (bool) $existing['welcome_back_enabled'] : true,
            'welcome_back_subject' => (string) ($existing['welcome_back_subject'] ?? MailSettingsService::DEFAULT_WELCOME_BACK_SUBJECT),
            'welcome_back_body' => (string) ($existing['welcome_back_body'] ?? MailSettingsService::DEFAULT_WELCOME_BACK_BODY),
        ];
        if (is_array($existing['templates'] ?? null)) {
            $newMailConfig['templates'] = $existing['templates'];
        }

        $mailSettings->saveRaw($settings, $newMailConfig);
        $mailSettings->apply();

        AuditLog::write($request->user(), 'update_mail_settings', $settings, [
            'mailer' => $data['mailer'],
            'host' => trim($data['host']),
            'port' => (int) $data['port'],
            'encryption' => $data['encryption'],
            'notify_email' => trim($data['notify_email']),
            'password_changed' => $request->boolean('clear_password') || (($data['password'] ?? '') !== ''),
        ], $request->ip());

        return back()->with('status', 'Mail settings saved.');
    }

    public function sendTestMail(Request $request, MailSettingsService $mailSettings): RedirectResponse
    {
        $cfg = $mailSettings->resolved();
        $data = $request->validate([
            'test_email' => ['nullable', 'email', 'max:255'],
            'template' => ['nullable', 'in:smtp,welcome,welcome_back,registration_alert'],
        ]);
        $recipient = trim((string) ($data['test_email'] ?: $cfg['notify_email']));
        if (! filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return back()->withErrors(['test_email' => 'Enter a valid recipient email address.']);
        }
        $template = (string) ($data['template'] ?? 'smtp');

        try {
            $mailSettings->apply();
            $user = $request->user();
            if ($template === 'welcome') {
                $mail = $mailSettings->renderTemplate('welcome', $user);
                Mail::to($recipient)->send($mail);
            } elseif ($template === 'welcome_back') {
                $mail = $mailSettings->renderTemplate('login', $user);
                Mail::to($recipient)->send($mail);
            } elseif ($template === 'registration_alert') {
                Mail::to($recipient)->send(new \App\Mail\NewUserRegisteredMail($user, 'test'));
            } else {
                Mail::raw(
                    "This is a test email from Koko Meet Admin.\n\nIf you received this message, SMTP settings are working correctly.",
                    function ($message) use ($recipient) {
                        $message->to($recipient)->subject('Koko Meet — SMTP test email');
                    }
                );
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Admin test email failed.', [
                'admin_id' => $request->user()?->id,
                'template' => $template,
                'error_type' => $e::class,
                'error_code' => $e->getCode(),
            ]);

            return back()->withErrors([
                'test_email' => 'Could not send test email. Check SMTP host, port, encryption, username, and password.',
            ]);
        }

        AuditLog::write($request->user(), 'test_mail_settings', null, [
            'recipient' => $recipient,
            'template' => $template,
            'mailer' => config('mail.default'),
        ], $request->ip());

        if (config('mail.default') === 'log') {
            return back()->withErrors([
                'test_email' => 'Mailer driver is set to "Log only" — message was written to the log, NOT sent to '.$recipient.'. Switch Delivery mode to SMTP, save, and test again.',
            ]);
        }

        return back()->with('status', "Test email sent to {$recipient}.");
    }

    public function updateMailTemplate(
        Request $request,
        string $template,
        MailSettingsService $mailSettings,
        EmailTemplateSanitizer $sanitizer,
    ): RedirectResponse {
        $defs = $mailSettings->templateDefinitions();
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:140'],
            'heading' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'max:8000'],
            'cta_text' => ['nullable', 'string', 'max:60'],
            'cta_url' => ['nullable', 'string', 'max:255'],
        ]);

        $ctaText = trim((string) ($data['cta_text'] ?? ''));
        $ctaUrl = trim((string) ($data['cta_url'] ?? ''));
        if ($ctaUrl !== '' && $sanitizer->sanitizeUrl($ctaUrl, true) === null) {
            return back()->withInput()->withErrors([
                'cta_url' => 'Enter a valid https://, http://, mailto:, or relative /path URL.',
            ]);
        }
        if ($ctaText !== '' && $ctaUrl === '') {
            return back()->withInput()->withErrors([
                'cta_url' => 'Enter a button URL when button text is provided.',
            ]);
        }
        if ($sanitizer->sanitizeHtml($data['body']) === '') {
            return back()->withInput()->withErrors([
                'body' => 'Email body cannot be empty after removing unsupported HTML.',
            ]);
        }

        $settings = \App\Models\PlatformSetting::current();
        $mailSettings->saveTemplate($settings, $template, $data);

        AuditLog::write($request->user(), 'update_email_template', $settings, [
            'template' => $template,
        ], $request->ip());

        $label = $defs[$template]['label'] ?? ucfirst($template);

        return redirect()
            ->route('admin.mail', ['tab' => 'templates'])
            ->with('status', "{$label} template saved.");
    }

    public function resetMailTemplate(
        Request $request,
        string $template,
        MailSettingsService $mailSettings,
    ): RedirectResponse {
        $defs = $mailSettings->templateDefinitions();
        $settings = \App\Models\PlatformSetting::current();
        $mailSettings->resetTemplate($settings, $template);

        AuditLog::write($request->user(), 'reset_email_template', $settings, [
            'template' => $template,
        ], $request->ip());

        $label = $defs[$template]['label'] ?? ucfirst($template);

        return redirect()
            ->route('admin.mail', ['tab' => 'templates'])
            ->with('status', "{$label} template restored to default.");
    }

    public function previewMailTemplate(
        Request $request,
        string $template,
        MailSettingsService $mailSettings,
    ): JsonResponse {
        $data = $request->validate([
            'subject' => ['nullable', 'string', 'max:140'],
            'heading' => ['nullable', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:8000'],
            'cta_text' => ['nullable', 'string', 'max:60'],
            'cta_url' => ['nullable', 'string', 'max:255'],
        ]);

        $sample = new User([
            'name' => 'Asha Patel',
            'email' => 'asha@example.com',
        ]);

        $mail = $mailSettings->renderTemplate($template, $sample, [
            'subject' => (string) ($data['subject'] ?? ''),
            'heading' => (string) ($data['heading'] ?? ''),
            'body' => (string) ($data['body'] ?? ''),
            'cta_text' => (string) ($data['cta_text'] ?? ''),
            'cta_url' => (string) ($data['cta_url'] ?? ''),
        ]);

        $html = view('emails.user-greeting', array_merge($mail->content()->with, [
            'previewCssUrl' => asset('css/email-preview.css').'?v='.filemtime(public_path('css/email-preview.css')),
        ]))->render();

        return response()->json([
            'subject' => $mail->envelope()->subject,
            'html' => $html,
        ]);
    }

    private function auditQuery(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $action = (string) $request->query('action', '');

        return AuditLog::query()->with('admin:id,name')
            ->when($action !== '', fn ($query) => $query->where('action', $action))
            ->when($q !== '', function ($query) use ($q) {
                $query->where(function ($query) use ($q) {
                    $query->where('action', 'like', "%{$q}%")->orWhere('target_type', 'like', "%{$q}%");
                    if (ctype_digit($q)) {
                        $query->orWhere('target_id', (int) $q)->orWhere('admin_id', (int) $q);
                    }
                });
            })
            ->when($request->filled('from'), fn ($query) => $query->where('created_at', '>=', $request->date('from')))
            ->when($request->filled('to'), fn ($query) => $query->where('created_at', '<=', $request->date('to')->endOfDay()))
            ->latest('id');
    }
}
