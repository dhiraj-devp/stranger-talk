@extends('layouts.admin')

@section('crumb', 'Analytics')

@section('content')
    <div class="page-head">
        <div>
            <h1>{{ $sections[$section] ?? ucfirst($section) }}</h1>
            <p class="lead">
                @if ($section === 'traffic')
                    Page views include signed-out visitors. Unique addresses are HMAC-hashed IPs. Hourly chart covers {{ $traffic['day'] }} (UTC).
                @elseif ($section === 'funnel')
                    Activation funnel, first-session vs returning signed-in users, and cohort retention ({{ $from }} to {{ $to }}, UTC).
                @elseif ($section === 'calls')
                    Match lifecycle, deduplicated connect rate, queue abandonment, and failure diagnostics ({{ $from }} to {{ $to }}, UTC).
                @elseif ($section === 'moderation')
                    Reports, blocks, and ban activity ({{ $from }} to {{ $to }}, UTC).
                @else
                    Cookie visits are separate from signed-in events. {{ $from }} to {{ $to }} (UTC) compared with the preceding {{ $rangeDays }}-day window.
                @endif
            </p>
        </div>
        <div class="preset-row" aria-label="Quick date ranges">
            @foreach ([7 => '7d', 14 => '14d', 30 => '30d'] as $presetDays => $presetLabel)
                <a href="{{ route('admin.analytics', ['section' => $section, 'from' => now()->subDays($presetDays - 1)->toDateString(), 'to' => now()->toDateString()]) }}" @class(['is-on' => $rangeDays === $presetDays && $to === now()->toDateString()])>{{ $presetLabel }}</a>
            @endforeach
        </div>
    </div>

    <nav class="tabs" aria-label="Analytics sections">
        @foreach ($sections as $key => $label)
            <a href="{{ route('admin.analytics', ['section' => $key, 'from' => $from, 'to' => $to]) }}" @class(['is-on' => $section === $key])>{{ $label }}</a>
        @endforeach
    </nav>

    <form class="filters" method="GET">
        <label>From <input type="date" name="from" value="{{ $from }}"></label>
        <label>To <input type="date" name="to" value="{{ $to }}"></label>
        <button type="submit">Apply</button>
        <a class="btn" href="{{ route('admin.analytics.export', ['section' => $requestedSection, 'from' => $from, 'to' => $to]) }}">Export CSV</a>
    </form>

    <section class="metrics">
        @foreach ($cards as $label => $value)
            <article>
                <span>{{ $label }}</span>
                <strong>{{ number_format($value) }}</strong>
                @if (array_key_exists($label, $previous))
                    <small>Prev {{ number_format($previous[$label]) }}</small>
                @endif
            </article>
        @endforeach
    </section>

    @if ($section === 'overview')
        @if ($series->isNotEmpty())
            <section class="panel mb">
                <h2>Visits by day</h2>
                @php $max = max(1, (int) $series->max('value')); @endphp
                <div class="bars" aria-label="Visits by day">
                    @foreach ($series as $point)
                        <div class="bar-row">
                            <span>{{ substr($point['label'], 5) }}</span>
                            <progress class="bar" max="{{ $max }}" value="{{ $point['value'] }}">{{ $point['value'] }}</progress>
                            <strong>{{ number_format($point['value']) }}</strong>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        @if ($retention)
            <section class="panel mb">
                <div class="section-head">
                    <h2>Retention snapshot</h2>
                    <a href="{{ route('admin.analytics', ['section' => 'funnel', 'from' => $from, 'to' => $to]) }}">View cohorts</a>
                </div>
                <div class="metrics">
                    @foreach (['d1' => 'D1 retention', 'd7' => 'D7 retention', 'd30' => 'D30 retention'] as $rKey => $rLabel)
                        @php $r = $retention['summary'][$rKey]; @endphp
                        <article>
                            <span>{{ $rLabel }}</span>
                            <strong>{{ $r['rate'] !== null ? $r['rate'].'%' : '—' }}</strong>
                            <small>{{ number_format($r['retained']) }} / {{ number_format($r['cohort']) }} cohort</small>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        <section class="panel">
            <h2>Top pages</h2>
            <table>
                <thead><tr><th>Path</th><th class="num">Views</th></tr></thead>
                <tbody>
                @forelse ($table as $row)
                    <tr><td>{{ $row['label'] }}</td><td class="num">{{ number_format($row['value']) }}</td></tr>
                @empty
                    <tr><td class="empty" colspan="2">No recorded page views in this range.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>

        <p class="gap-note"><strong>Tracking note:</strong> First-session and returning counts reflect signed-in users only. Anonymous cross-day returning visitors are not tracked because <code>koko_vid</code> expires after 24 hours.</p>

    @elseif ($section === 'traffic')
        <h2>Page views by day</h2>
        @include('admin.partials.xy-chart', [
            'label' => 'Page views by day',
            'points' => array_map(fn (array $point) => ['label' => $point['label'], 'views' => $point['value'], 'uniques' => $point['uniques']], $traffic['days']),
        ])
        <h2>Hours on {{ $traffic['day'] }}</h2>
        @include('admin.partials.xy-chart', [
            'label' => 'Page views by hour',
            'points' => $traffic['hours'],
        ])

        <div class="split">
            @foreach ($breakdowns as $heading => $items)
                <section class="panel">
                    <h2>{{ $heading }}</h2>
                    <table>
                        <thead><tr><th>Detail</th><th class="num">Count</th></tr></thead>
                        <tbody>
                        @forelse (array_slice($items, 0, 15) as $row)
                            <tr><td>{{ $row['label'] }}</td><td class="num">{{ number_format($row['value']) }}</td></tr>
                        @empty
                            <tr><td class="empty" colspan="2">No rows in this range.</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </section>
            @endforeach
        </div>

    @elseif ($section === 'funnel')
        <section class="panel mb">
            <h2>Activation funnel</h2>
            <div class="funnel-list">
                @foreach ($funnel as $step)
                    <div class="funnel-step">
                        <div>
                            <strong>{{ $step['label'] }}</strong>
                            @if ($step['note'])
                                <div class="sub">{{ $step['note'] }}</div>
                            @endif
                        </div>
                        <progress class="bar" max="100" value="{{ $step['bar_pct'] }}">{{ $step['value'] }}</progress>
                        <div class="funnel-meta">
                            <strong>{{ number_format($step['value']) }}</strong>
                            <span>{{ $step['step_rate'] !== null ? $step['step_rate'].'%' : '—' }}</span>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        <div class="split mb">
            <section class="panel">
                <h2>First-session vs returning (signed-in)</h2>
                <div class="bars">
                    @php $cohortTotal = max(1, (int) $cohortSplit['total']); @endphp
                    <div class="bar-row">
                        <span>First-session</span>
                        <progress class="bar" max="{{ $cohortTotal }}" value="{{ $cohortSplit['first_session'] }}"></progress>
                        <strong>{{ number_format($cohortSplit['first_session']) }}</strong>
                    </div>
                    <div class="bar-row">
                        <span>Returning</span>
                        <progress class="bar ok" max="{{ $cohortTotal }}" value="{{ $cohortSplit['returning'] }}"></progress>
                        <strong>{{ number_format($cohortSplit['returning']) }}</strong>
                    </div>
                </div>
                <p class="hint mt-sm">Returning share: <strong>{{ $cohortSplit['returning_rate'] !== null ? $cohortSplit['returning_rate'].'%' : '—' }}</strong></p>
            </section>

            <section class="panel">
                <h2>Cohort retention (D1 / D7 / D30)</h2>
                <div class="metrics">
                    @foreach (['d1' => 'D1', 'd7' => 'D7', 'd30' => 'D30'] as $rKey => $rLabel)
                        @php $r = $retention['summary'][$rKey]; @endphp
                        <article>
                            <span>{{ $rLabel }}</span>
                            <strong>{{ $r['rate'] !== null ? $r['rate'].'%' : '—' }}</strong>
                            <small>{{ number_format($r['retained']) }} / {{ number_format($r['cohort']) }}</small>
                        </article>
                    @endforeach
                </div>
            </section>
        </div>

        <section class="panel">
            <h2>Daily retention cohorts</h2>
            <table>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th class="num">D1</th>
                        <th class="num">D7</th>
                        <th class="num">D30</th>
                    </tr>
                </thead>
                <tbody>
                @forelse ($retention['daily'] as $day)
                    <tr>
                        <td class="nowrap">{{ $day['date'] }}</td>
                        <td class="num">{{ $day['d1_cohort'] > 0 ? round(($day['d1_retained'] / $day['d1_cohort']) * 100, 1).'%' : '—' }} <span class="sub">({{ $day['d1_retained'] }}/{{ $day['d1_cohort'] }})</span></td>
                        <td class="num">{{ $day['d7_cohort'] > 0 ? round(($day['d7_retained'] / $day['d7_cohort']) * 100, 1).'%' : '—' }} <span class="sub">({{ $day['d7_retained'] }}/{{ $day['d7_cohort'] }})</span></td>
                        <td class="num">{{ $day['d30_cohort'] > 0 ? round(($day['d30_retained'] / $day['d30_cohort']) * 100, 1).'%' : '—' }} <span class="sub">({{ $day['d30_retained'] }}/{{ $day['d30_cohort'] }})</span></td>
                    </tr>
                @empty
                    <tr><td class="empty" colspan="4">No retention cohorts recorded in this range.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>

        <p class="gap-note"><strong>Tracking gaps:</strong> <code>signup_started</code> is only recorded on Google sign-in start (not email registration). <code>match_found</code> fires once per participant (2 events per match), while <code>call_connected</code> fires once per match. Anonymous cross-day returning visits are not tracked (24h <code>koko_vid</code> cookie).</p>

    @elseif ($section === 'calls')
        <section class="panel mb">
            <h2>Connection &amp; queue health</h2>
            <div class="bars">
                <div class="bar-row">
                    <span>Connect rate</span>
                    <progress @class(['bar', 'ok' => ($diagnostics['connect_rate'] ?? 0) >= 80, 'warn' => ($diagnostics['connect_rate'] ?? 100) < 80 && ($diagnostics['connect_rate'] ?? 100) >= 60, 'bad' => ($diagnostics['connect_rate'] ?? 100) < 60]) max="100" value="{{ (int) round($diagnostics['connect_rate'] ?? 0) }}"></progress>
                    <strong>{{ $diagnostics['connect_rate'] !== null ? $diagnostics['connect_rate'].'%' : '—' }}</strong>
                </div>
                <div class="bar-row">
                    <span>Failure rate</span>
                    <progress @class(['bar', 'bad' => ($diagnostics['fail_rate'] ?? 0) >= 30, 'warn' => ($diagnostics['fail_rate'] ?? 0) >= 15 && ($diagnostics['fail_rate'] ?? 0) < 30]) max="100" value="{{ (int) round($diagnostics['fail_rate'] ?? 0) }}"></progress>
                    <strong>{{ $diagnostics['fail_rate'] !== null ? $diagnostics['fail_rate'].'%' : '—' }}</strong>
                </div>
                <div class="bar-row">
                    <span>Queue abandon</span>
                    <progress @class(['bar', 'warn' => ($diagnostics['abandon_rate'] ?? 0) >= 40]) max="100" value="{{ (int) round($diagnostics['abandon_rate'] ?? 0) }}"></progress>
                    <strong>{{ $diagnostics['abandon_rate'] !== null ? $diagnostics['abandon_rate'].'%' : '—' }}</strong>
                </div>
            </div>
            <p class="hint mt-sm">Stale open matches (&gt;5m): <strong>{{ number_format($diagnostics['stale_open']) }}</strong> · Timeouts: <strong>{{ number_format($diagnostics['timeouts']) }}</strong> · Disconnects: <strong>{{ number_format($diagnostics['disconnects']) }}</strong></p>
        </section>

        <div class="split mb">
            <section class="panel">
                <h2>Match status breakdown</h2>
                <table>
                    <thead><tr><th>Status</th><th class="num">Matches</th></tr></thead>
                    <tbody>
                    @foreach ($diagnostics['statuses'] as $row)
                        <tr><td><span class="badge neutral">{{ $row['label'] }}</span></td><td class="num">{{ number_format($row['value']) }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </section>

            <section class="panel">
                <h2>End reasons</h2>
                <table>
                    <thead><tr><th>Reason</th><th class="num">Matches</th></tr></thead>
                    <tbody>
                    @foreach ($diagnostics['end_reasons'] as $row)
                        <tr><td>{{ $row['label'] }}</td><td class="num">{{ number_format($row['value']) }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            </section>
        </div>

        <section class="panel">
            <h2>Lifecycle &amp; failure diagnostics</h2>
            <table>
                <thead><tr><th>Event</th><th class="num">Count</th></tr></thead>
                <tbody>
                @foreach ($diagnostics['events'] as $row)
                    <tr><td><code>{{ $row['label'] }}</code></td><td class="num">{{ number_format($row['value']) }}</td></tr>
                @endforeach
                </tbody>
            </table>
        </section>

        <p class="gap-note"><strong>Tracking gap:</strong> WebRTC ICE failure sub-reasons (STUN/TURN relay timeout, NAT symmetry, camera/microphone permission denial) are not persisted in <code>match_events.meta</code> yet. Duration measures connected calls only (<code>connected_at → ended_at</code>), excluding queue exits.</p>

    @else
        <div class="split">
            <section class="panel">
                <h2>Moderation actions</h2>
                <table>
                    <thead><tr><th>Event</th><th class="num">Count</th></tr></thead>
                    <tbody>
                    @forelse ($table as $row)
                        <tr><td>{{ $row['label'] }}</td><td class="num">{{ number_format($row['value']) }}</td></tr>
                    @empty
                        <tr><td class="empty" colspan="2">No moderation events in this range.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </section>

            <section class="panel">
                <h2>Reports by reason</h2>
                <table>
                    <thead><tr><th>Reason</th><th class="num">Reports</th></tr></thead>
                    <tbody>
                    @forelse ($reportReasons as $row)
                        <tr><td><span @class(['badge', 'bad' => $row['label'] === 'underage', 'neutral' => $row['label'] !== 'underage'])>{{ $row['label'] }}</span></td><td class="num">{{ number_format($row['value']) }}</td></tr>
                    @empty
                        <tr><td class="empty" colspan="2">No reports filed in this range.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </section>
        </div>
    @endif
@endsection
