@extends('layouts.admin')

@section('crumb', 'Overview')

@section('content')
    <div class="page-head">
        <div>
            <h1>Overview</h1>
            <p class="lead">Operational snapshot for {{ $brand->site_name }}. Cached up to 60 seconds.</p>
        </div>
        <div class="pill-row">
            @foreach ($health as $name => $value)
                <span @class(['badge', 'ok' => in_array($value, ['ok', 'configured'], true), 'warn' => in_array($value, ['disabled', 'not_configured'], true), 'bad' => $value === 'unavailable'])>{{ $name }}: {{ $value }}</span>
            @endforeach
        </div>
    </div>

    <section class="metrics metrics-primary" aria-label="Primary KPIs">
        <article>
            <span>Users</span>
            <strong>{{ number_format($stats['users']) }}</strong>
            <small>+{{ number_format($stats['new_users_today']) }} today · {{ number_format($stats['online']) }} online</small>
        </article>
        <article>
            <span>DAU (24h)</span>
            <strong>{{ number_format($stats['dau']) }}</strong>
            <small>{{ number_format($stats['mau']) }} MAU (30d) · UTC dates</small>
        </article>
        <article>
            <span>New users (7d)</span>
            <strong>{{ number_format($stats['new_users_7d']) }}</strong>
            <small>Previous 7d: {{ number_format($stats['new_users_prev_7d']) }}</small>
        </article>
        <article>
            <span>Active calls</span>
            <strong>{{ number_format($stats['active_calls']) }}</strong>
            <small>{{ number_format($stats['searching']) }} searching</small>
        </article>
        <article>
            <span>Calls today</span>
            <strong>{{ number_format($stats['calls_today']) }}</strong>
            <small>Yesterday: {{ number_format($stats['calls_yesterday']) }}</small>
        </article>
        <article>
            <span>Connect rate</span>
            <strong>{{ $stats['connect_rate'] !== null ? $stats['connect_rate'].'%' : '—' }}</strong>
            <small>{{ number_format($stats['successful']) }} connected · {{ number_format($stats['failed']) }} failed</small>
        </article>
        <article>
            <span>Pending reports</span>
            <strong>{{ number_format($stats['pending_reports']) }}</strong>
            <small>{{ number_format($needsReview) }} urgent review</small>
        </article>
        <article>
            <span>Active bans</span>
            <strong>{{ number_format($stats['active_bans']) }}</strong>
            <small>Avg call: {{ number_format($stats['avg_seconds']) }}s</small>
        </article>
    </section>

    <section class="panel mb" aria-label="Actionable alerts">
        <div class="section-head">
            <h2>Alert center</h2>
            <span class="sub">{{ count($alerts) }} {{ count($alerts) === 1 ? 'item' : 'items' }}</span>
        </div>
        @if ($alerts === [])
            <p class="alert-ok">All monitored checks are healthy. No action required.</p>
        @else
            <div class="alerts">
                @foreach ($alerts as $alert)
                    <div @class(['alert-row', 'sev-'.$alert['severity']])>
                        <div class="alert-body">
                            <strong>{{ $alert['title'] }}</strong>
                            <span>{{ $alert['detail'] }}</span>
                        </div>
                        <a class="btn btn-sm" href="{{ $alert['action_url'] }}">{{ $alert['action_label'] }}</a>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <div class="split mb">
        <section class="panel">
            <div class="section-head">
                <h2>Growth trend (7 days)</h2>
                <a href="{{ route('admin.analytics', ['section' => 'traffic']) }}">Open traffic</a>
            </div>
            @php $maxVisits = max(1, (int) $growthTrend->max('visits')); @endphp
            <div class="bars" aria-label="Visits and signups by day">
                @foreach ($growthTrend as $point)
                    <div class="bar-row">
                        <span>{{ substr($point['label'], 5) }}</span>
                        <progress class="bar" max="{{ $maxVisits }}" value="{{ $point['visits'] }}">{{ $point['visits'] }}</progress>
                        <strong>{{ number_format($point['visits']) }}</strong>
                    </div>
                @endforeach
            </div>
            <p class="hint mt-sm">Visits from daily rollup. New accounts (7d): <strong>{{ number_format($growthTrend->sum('signups')) }}</strong></p>
        </section>

        <section class="panel">
            <div class="section-head">
                <h2>Matching performance (7 days)</h2>
                <a href="{{ route('admin.analytics', ['section' => 'calls']) }}">Diagnostics</a>
            </div>
            <div class="bars">
                <div class="bar-row">
                    <span>Connect rate</span>
                    <progress @class(['bar', 'ok' => ($matching['connect_rate'] ?? 0) >= 80, 'warn' => ($matching['connect_rate'] ?? 100) < 80 && ($matching['connect_rate'] ?? 100) >= 60, 'bad' => ($matching['connect_rate'] ?? 100) < 60]) max="100" value="{{ (int) round($matching['connect_rate'] ?? 0) }}"></progress>
                    <strong>{{ $matching['connect_rate'] !== null ? $matching['connect_rate'].'%' : '—' }}</strong>
                </div>
                <div class="bar-row">
                    <span>Queue abandon</span>
                    <progress @class(['bar', 'warn' => ($matching['abandon_rate'] ?? 0) >= 40]) max="100" value="{{ (int) round($matching['abandon_rate'] ?? 0) }}"></progress>
                    <strong>{{ $matching['abandon_rate'] !== null ? $matching['abandon_rate'].'%' : '—' }}</strong>
                </div>
            </div>
            <table class="mt-sm">
                <tbody>
                    <tr><td>Connected / Failed</td><td class="num">{{ number_format($matching['connected']) }} / {{ number_format($matching['failed']) }}</td></tr>
                    <tr><td>Avg time to connect</td><td class="num">{{ number_format($matching['avg_connect_seconds']) }}s</td></tr>
                    <tr><td>Avg connected duration</td><td class="num">{{ number_format($matching['avg_call_seconds']) }}s</td></tr>
                    <tr><td>Stale open matches (&gt;5m)</td><td class="num">{{ number_format($matching['stale_open']) }}</td></tr>
                </tbody>
            </table>
        </section>
    </div>

    <div class="split">
        <section class="panel">
            <div class="section-head">
                <h2>Latest reports</h2>
                <a href="{{ route('admin.reports') }}">View queue</a>
            </div>
            <table>
                <tbody>
                @forelse ($recentReports as $report)
                    <tr>
                        <td><a href="{{ route('admin.reports', ['status' => $report->status]) }}">{{ $report->reason }}</a></td>
                        <td>{{ $report->reported->name ?? 'User' }}</td>
                        <td class="num"><span @class(['badge', 'bad' => $report->reason === 'underage', 'warn' => $report->status === 'pending' && $report->reason !== 'underage', 'neutral' => $report->status !== 'pending'])>{{ $report->status }}</span></td>
                    </tr>
                @empty
                    <tr><td class="empty">No reports yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>

        <section class="panel">
            <div class="section-head">
                <h2>Latest matches</h2>
                <a href="{{ route('admin.matches') }}">Match history</a>
            </div>
            <table>
                <tbody>
                @forelse ($recentMatches as $match)
                    <tr>
                        <td><a href="{{ route('admin.matches.show', $match) }}">#{{ $match->id }}</a></td>
                        <td>{{ $match->userOne->name ?? 'User' }}@if ($match->userTwo) / {{ $match->userTwo->name }}@endif</td>
                        <td class="num"><span class="badge neutral">{{ $match->status }}</span></td>
                    </tr>
                @empty
                    <tr><td class="empty">No matches yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
    </div>

    <section class="panel mt">
        <div class="section-head">
            <h2>Recent administrative actions</h2>
            @if (auth()->user()->staffRole() === 'admin')
                <a href="{{ route('admin.audit') }}">Audit trail</a>
            @endif
        </div>
        <table>
            <tbody>
            @forelse ($recentAudit as $log)
                <tr>
                    <td class="nowrap sub">{{ $log->created_at?->diffForHumans() }}</td>
                    <td>{{ $log->admin->name ?? '—' }}</td>
                    <td><span class="badge neutral">{{ $log->action }}</span></td>
                    <td class="num sub">{{ trim(($log->target_type ?? '').' '.($log->target_id ?? '')) ?: '—' }}</td>
                </tr>
            @empty
                <tr><td class="empty">No audit entries.</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>
@endsection
