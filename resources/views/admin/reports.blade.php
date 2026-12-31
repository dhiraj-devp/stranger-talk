@extends('layouts.admin')

@section('crumb', 'Reports')

@section('content')
    <div class="page-head">
        <div>
            <h1>Report queue</h1>
            <p class="lead">Accounts with 3+ pending reports in 24 hours are prioritized as Needs review (no automatic bans).</p>
        </div>
    </div>

    <nav class="tabs" aria-label="Report status">
        @foreach (['pending', 'reviewing', 'resolved', 'rejected'] as $tab)
            <a href="{{ route('admin.reports', array_merge(request()->except('page'), ['status' => $tab])) }}" @class(['is-on' => $status === $tab])>{{ ucfirst($tab) }} <b>{{ number_format((int) ($statusCounts[$tab] ?? 0)) }}</b></a>
        @endforeach
    </nav>

    <form class="filters" method="GET">
        <input type="hidden" name="status" value="{{ $status }}">
        <div>
            <label for="reason">Reason</label>
            <select id="reason" name="reason">
                <option value="">Any</option>
                @foreach ($reasons as $option)
                    <option value="{{ $option }}" @selected($reason === $option)>{{ ucfirst($option) }}</option>
                @endforeach
            </select>
        </div>
        <div><label for="from">From</label><input id="from" type="date" name="from" value="{{ request('from') }}"></div>
        <div><label for="to">To</label><input id="to" type="date" name="to" value="{{ request('to') }}"></div>
        <button type="submit">Filter</button>
    </form>

    <div class="stack">
        @forelse ($reports as $report)
            <form class="panel stack" method="POST" action="{{ route('admin.reports.update', $report) }}">
                @csrf
                <div class="section-head">
                    <div>
                        <span @class(['badge', 'bad' => $report->reason === 'underage', 'warn' => $report->reason !== 'underage'])>{{ $report->reason }}</span>
                        @if ($hot->contains($report->reported_user_id))
                            <span class="badge bad">Needs review</span>
                        @endif
                        <span class="sub">· {{ $report->created_at?->diffForHumans() }}</span>
                    </div>
                    <div class="card-actions">
                        @if ($report->match_id)
                            <a class="btn btn-sm" href="{{ route('admin.matches.show', $report->match_id) }}">Match #{{ $report->match_id }}</a>
                        @endif
                        @if ($report->reported)
                            <a class="btn btn-sm" href="{{ route('admin.users.show', $report->reported) }}">Open account</a>
                        @endif
                    </div>
                </div>
                <p class="note">
                    @if ($report->reporter)<a href="{{ route('admin.users.show', $report->reporter) }}">{{ $report->reporter->name }}</a>@else Reporter @endif
                    reported
                    @if ($report->reported)<a href="{{ route('admin.users.show', $report->reported) }}"><strong>{{ $report->reported->name }}</strong></a>@else user @endif
                    @if ($report->reported?->isBanned()) <span class="badge bad">Banned</span> @endif
                </p>
                @if ($report->description)<p class="note">{{ $report->description }}</p>@endif
                <div class="grid-2">
                    <label for="status-{{ $report->id }}">Status
                        <select id="status-{{ $report->id }}" name="status">
                            @foreach (['pending', 'reviewing', 'resolved', 'rejected'] as $option)
                                <option value="{{ $option }}" @selected($report->status === $option)>{{ ucfirst($option) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label for="owner-{{ $report->id }}">Assignee
                        <select id="owner-{{ $report->id }}" name="moderator_id">
                            <option value="">Unassigned</option>
                            @foreach ($staff as $person)
                                <option value="{{ $person->id }}" @selected($report->moderator_id === $person->id)>{{ $person->name }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <label for="notes-{{ $report->id }}">Moderator notes <textarea id="notes-{{ $report->id }}" name="moderator_notes">{{ $report->moderator_notes }}</textarea></label>
                <div><button type="submit">Save triage</button></div>
            </form>
        @empty
            <section class="panel"><p class="empty">No reports in this queue.</p></section>
        @endforelse
    </div>

    <div class="pager">{{ $reports->links() }}</div>
@endsection
