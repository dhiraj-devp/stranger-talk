<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AnalyticsEvent;
use App\Models\AuditLog;
use App\Models\DailyMetric;
use App\Models\Ban;
use App\Models\MatchEvent;
use App\Models\Report;
use App\Models\User;
use App\Models\VideoMatch;
use App\Services\SafetyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class PanelController extends Controller
{
    public function dashboard(): View
    {
        $stats = Cache::remember('admin.dashboard', 60, fn () => $this->stats());

        return view('admin.dashboard', [
            'stats' => $stats,
            'recentReports' => Report::query()->with(['reporter', 'reported'])->latest()->limit(5)->get(),
            'recentMatches' => VideoMatch::query()
                ->select(['id', 'user_one_id', 'user_two_id', 'status', 'end_reason', 'created_at'])
                ->with(['userOne:id,name', 'userTwo:id,name'])
                ->latest()
                ->limit(5)
                ->get(),
            'recentAudit' => AuditLog::query()->with('admin:id,name')->latest('id')->limit(5)->get(),
            'health' => app(\App\Http\Controllers\HealthController::class)()->getData(true),
            'needsReview' => Report::query()->select('reported_user_id')->where('status', Report::PENDING)->where('created_at', '>=', now()->subDay())->groupBy('reported_user_id')->havingRaw('count(*) >= 3')->count(),
            'visitTrend' => $this->visitTrend(),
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

        return view('admin.users', ['users' => $users, 'q' => $q, 'status' => $status, 'role' => $role, 'sort' => $sort, 'dir' => $dir]);
    }

    public function showUser(User $user): View
    {
        return view('admin.user', [
            'user' => $user,
            'reports' => Report::query()->where('reported_user_id', $user->id)->latest()->limit(20)->get(),
            'matches' => VideoMatch::query()->forUser($user->id)->latest()->limit(20)->get(),
            'audit' => AuditLog::query()->where('target_type', 'User')->where('target_id', $user->id)->latest('id')->limit(20)->get(),
        ]);
    }

    public function ban(Request $request, User $user, SafetyService $safety): RedirectResponse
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

        return back()->with('status', 'User banned.');
    }

    public function unban(Request $request, User $user, SafetyService $safety): RedirectResponse
    {
        if ($redirect = $this->freshGoogle($request)) {
            return $redirect;
        }
        $safety->unban($user, $request->user(), $request->ip());

        return back()->with('status', 'User unbanned.');
    }

    public function updateUser(Request $request, User $user, SafetyService $safety): RedirectResponse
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

        return back()->with('status', 'User updated.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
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

        $reports = Report::query()->with(['reporter', 'reported', 'moderator'])
            ->where('status', $status)
            ->when($reason !== '', fn ($query) => $query->where('reason', $reason))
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
            'hot' => $hot,
            'staff' => User::query()->where('is_admin', true)->orWhereIn('role', ['admin', 'moderator'])->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function updateReport(Request $request, Report $report): RedirectResponse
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

        return view('admin.bans', ['bans' => $bans, 'state' => $state, 'q' => $q]);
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

    public function reviseBan(Request $request, \App\Models\Ban $ban, SafetyService $safety): RedirectResponse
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

        return back()->with('status', 'Ban updated.');
    }

    public function settings(): View
    {
        return view('admin.settings', [
            'settings' => \App\Models\PlatformSetting::current(),
            'limits' => config('platform.limits'),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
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

        return back()->with('status', 'Settings saved.');
    }

    private function visitTrend()
    {
        try {
            $rows = DailyMetric::query()
                ->where('metric', 'visits')
                ->where('dimension', '')
                ->where('date', '>=', now()->subDays(6)->toDateString())
                ->orderBy('date')
                ->get()
                ->keyBy(fn ($row) => $row->date->toDateString());
        } catch (\Throwable) {
            return collect();
        }

        return collect(range(6, 0))->map(function (int $daysAgo) use ($rows) {
            $date = now()->subDays($daysAgo)->toDateString();

            return ['label' => $date, 'value' => (int) ($rows[$date]->value ?? 0)];
        });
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

    private function freshGoogle(Request $request): ?RedirectResponse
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

        return redirect()->route('auth.google.stepup');
    }

    private function stats(): array
    {
        $connected = MatchEvent::query()->where('type', MatchEvent::CONNECTED);
        $failed = MatchEvent::query()->where('type', MatchEvent::FAILED);
        $samples = VideoMatch::query()
            ->whereNotNull('connected_at')
            ->whereNotNull('ended_at')
            ->latest()
            ->limit(100)
            ->get(['connected_at', 'ended_at']);
        $avg = $samples->isEmpty()
            ? 0
            : (int) round($samples->avg(fn (VideoMatch $match) => $match->connected_at->diffInSeconds($match->ended_at, true)));

        return [
            'users' => User::query()->count(),
            'online' => User::query()->where('last_seen_at', '>=', now()->subMinutes(2))->count(),
            'searching' => User::query()->where('status', User::SEARCHING)->count(),
            'active_calls' => VideoMatch::query()->whereIn('status', [VideoMatch::CONNECTING, VideoMatch::CONNECTED])->count(),
            'calls_today' => VideoMatch::query()->where('created_at', '>=', now()->startOfDay())->count(),
            'successful' => (clone $connected)->count(),
            'failed' => (clone $failed)->count(),
            'avg_seconds' => $avg,
            'pending_reports' => Report::query()->where('status', Report::PENDING)->count(),
            'active_bans' => User::query()->where('status', User::BANNED)->count(),
            'dau' => AnalyticsEvent::query()->where('created_at', '>=', now()->subDay())->distinct()->count('user_id'),
            'mau' => AnalyticsEvent::query()->where('created_at', '>=', now()->subDays(30))->distinct()->count('user_id'),
            'registrations' => AnalyticsEvent::query()->whereIn('name', ['signup_completed', 'registration'])->where('created_at', '>=', now()->subDays(30))->count(),
        ];
    }
}
