@extends('layouts.admin')

@section('crumb', 'User')

@section('content')
    <div class="page-head">
        <div>
            <h1>{{ $user->name }}</h1>
            <p class="lead">{{ $user->email }} · {{ $user->country_code ?: 'No country' }} · {{ $user->gender ?: 'No gender' }}</p>
        </div>
        <div class="pill-row">
            <span @class(['badge', 'bad' => $user->isBanned(), 'ok' => ! $user->isBanned() && $user->status === 'active', 'neutral' => ! $user->isBanned() && $user->status !== 'active'])>{{ $user->status }}</span>
            <span class="badge">{{ $user->staffRole() }}</span>
        </div>
    </div>

    @if ($user->ban_reason)
        <p class="errors">Active ban reason: <strong>{{ $user->ban_reason }}</strong> {{ $user->banned_until ? '· Until '.$user->banned_until->toDayDateTimeString() : '· Permanent' }}</p>
    @endif

    <section class="metrics" aria-label="Account summary">
        <article><span>Joined</span><strong>{{ $user->created_at?->toDateString() ?: '—' }}</strong></article>
        <article><span>Last seen</span><strong>{{ $user->last_seen_at?->diffForHumans() ?: '—' }}</strong></article>
        <article><span>Matches</span><strong>{{ number_format($counts['matches']) }}</strong></article>
        <article><span>Reports received</span><strong>{{ number_format($counts['reports']) }}</strong><small>{{ number_format($counts['bans']) }} ban records</small></article>
    </section>

    @if (auth()->user()->staffRole() === 'admin')
        <form class="panel stack mb" method="POST" action="{{ route('admin.users.update', $user) }}" data-confirm="Save this account, including the selected role?">
            @csrf
            <h2>Account settings</h2>
            <div class="grid-2">
                <label for="name">Name <input id="name" name="name" value="{{ $user->name }}" required></label>
                <label for="country_code">Country code <input id="country_code" name="country_code" maxlength="2" value="{{ $user->country_code }}"></label>
                <label for="gender">Gender
                    <select id="gender" name="gender">
                        <option value="">Unset</option>
                        @foreach (['male', 'female', 'other', 'undisclosed'] as $gender)
                            <option value="{{ $gender }}" @selected($user->gender === $gender)>{{ $gender }}</option>
                        @endforeach
                    </select>
                </label>
                <label for="role">Role
                    <select id="role" name="role">
                        @foreach (['member', 'analyst', 'moderator', 'admin'] as $role)
                            <option value="{{ $role }}" @selected($user->staffRole() === $role)>{{ $role }}</option>
                        @endforeach
                    </select>
                </label>
                <label for="status">Status
                    <select id="status" name="status">
                        @foreach (['active', 'offline', 'searching', 'in_call', 'banned'] as $status)
                            <option value="{{ $status }}" @selected($user->status === $status)>{{ $status }}</option>
                        @endforeach
                    </select>
                </label>
            </div>
            <div class="card-actions">
                <button type="submit">Save user</button>
                <span class="sub">Sensitive actions require Google re-authentication within 12h when enabled.</span>
            </div>
        </form>
    @endif

    <div class="split mb">
        <form class="panel stack" method="POST" action="{{ route('admin.users.ban', $user) }}" data-confirm="Ban this user and end their active matches?">
            @csrf
            <h2>Ban user</h2>
            <label for="reason">Reason <input id="reason" name="reason" required maxlength="255"></label>
            <div class="grid-2">
                <label for="hours">Duration (hours) <input id="hours" name="hours" type="number" min="1" max="8760" value="24"></label>
                <label class="check"><input type="checkbox" name="permanent" value="1"> Permanent ban</label>
            </div>
            <label for="notes">Moderator notes <textarea id="notes" name="notes" maxlength="1000"></textarea></label>
            <button type="submit" class="danger">Ban user</button>
        </form>

        <form class="panel stack" method="POST" action="{{ route('admin.users.unban', $user) }}" data-confirm="Lift this ban?">
            @csrf
            <h2>Restore access</h2>
            <p class="lead">Clears the active ban and lets this account enter matching again.</p>
            <div><button type="submit" class="secondary">Unban user</button></div>
        </form>
    </div>

    <div class="split">
        <section class="panel">
            <h2>Reports against this user</h2>
            <table>
                <tbody>
                @forelse ($reports as $report)
                    <tr>
                        <td><a href="{{ route('admin.reports', ['status' => $report->status]) }}"><strong>{{ $report->reason }}</strong></a><div class="sub">by {{ $report->reporter->name ?? 'User' }}</div></td>
                        <td class="num"><span @class(['badge', 'bad' => $report->reason === 'underage', 'warn' => $report->status === 'pending' && $report->reason !== 'underage', 'neutral' => $report->status !== 'pending'])>{{ $report->status }}</span></td>
                    </tr>
                @empty
                    <tr><td class="empty">No reports recorded.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>

        <section class="panel">
            <h2>Recent matches</h2>
            <table>
                <tbody>
                @forelse ($matches as $match)
                    <tr>
                        <td><a href="{{ route('admin.matches.show', $match) }}">#{{ $match->id }}</a> <span class="sub">{{ $match->end_reason ?: 'open' }}</span></td>
                        <td class="nowrap sub">{{ $match->created_at?->diffForHumans() }}</td>
                        <td class="num"><span class="badge neutral">{{ $match->status }}</span></td>
                    </tr>
                @empty
                    <tr><td class="empty">No matches recorded.</td></tr>
                @endforelse
                </tbody>
            </table>
        </section>
    </div>

    <section class="panel mt">
        <h2>Audit history</h2>
        <table>
            <tbody>
            @forelse ($audit as $row)
                <tr>
                    <td class="nowrap sub">{{ $row->created_at }}</td>
                    <td>{{ $row->admin->name ?? '—' }}</td>
                    <td><span class="badge neutral">{{ $row->action }}</span></td>
                </tr>
            @empty
                <tr><td class="empty">No audit entries for this user.</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>

    @if (auth()->user()->staffRole() === 'admin' && auth()->id() !== $user->id)
        <form class="panel stack mt" method="POST" action="{{ route('admin.users.destroy', $user) }}" data-confirm="Delete this account permanently?">
            @csrf
            @method('DELETE')
            <h2>Delete account</h2>
            <p class="lead">Permanent and irreversible. Revokes all active tokens.</p>
            <label for="confirm_email">Type <strong>{{ $user->email }}</strong> to confirm <input id="confirm_email" name="confirm_email" type="email" required></label>
            <div><button type="submit" class="danger">Delete user</button></div>
        </form>
    @endif
@endsection
