@extends('layouts.admin')

@section('crumb', 'Users')

@section('content')
    <div class="page-head">
        <div>
            <h1>All users</h1>
            <p class="lead">Search, filter, and inspect accounts. Click any name to manage access or review history.</p>
        </div>
    </div>

    <section class="metrics" aria-label="User summary">
        <article><span>Total</span><strong>{{ number_format($summary['total']) }}</strong></article>
        <article><span>Online (2m)</span><strong>{{ number_format($summary['online']) }}</strong></article>
        <article><span>Searching</span><strong>{{ number_format($summary['searching']) }}</strong></article>
        <article><span>Banned</span><strong>{{ number_format($summary['banned']) }}</strong></article>
    </section>

    <nav class="tabs" aria-label="Quick status filters">
        @foreach (['' => 'All', 'active' => 'Active', 'searching' => 'Searching', 'in_call' => 'In call', 'banned' => 'Banned'] as $val => $label)
            <a href="{{ route('admin.users', array_filter(['status' => $val, 'role' => $role, 'q' => $q])) }}" @class(['is-on' => $status === $val])>{{ $label }}</a>
        @endforeach
    </nav>

    <form class="filters" method="GET" action="{{ route('admin.users') }}">
        <div><label for="q">Search</label><input id="q" name="q" value="{{ $q }}" placeholder="Name, email, or ID"></div>
        <div>
            <label for="status">Status</label>
            <select id="status" name="status">
                <option value="">Any</option>
                @foreach (['active', 'offline', 'searching', 'in_call', 'banned'] as $option)
                    <option value="{{ $option }}" @selected($status === $option)>{{ $option }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="role">Role</label>
            <select id="role" name="role">
                <option value="">Any</option>
                @foreach (['member', 'analyst', 'moderator', 'admin'] as $option)
                    <option value="{{ $option }}" @selected($role === $option)>{{ $option }}</option>
                @endforeach
            </select>
        </div>
        <div><label for="country">Country</label><input id="country" name="country" maxlength="2" value="{{ request('country') }}" placeholder="IN"></div>
        <div>
            <label for="gender">Gender</label>
            <select id="gender" name="gender">
                <option value="">Any</option>
                @foreach (['male', 'female', 'other', 'undisclosed'] as $option)
                    <option value="{{ $option }}" @selected(request('gender') === $option)>{{ $option }}</option>
                @endforeach
            </select>
        </div>
        <div><label for="from">Registered from</label><input id="from" type="date" name="from" value="{{ request('from') }}"></div>
        <button type="submit">Filter</button>
    </form>

    <section class="panel">
        <table>
            <thead>
                <tr>
                    @foreach (['name' => 'Name', 'email' => 'Email', 'status' => 'Status', 'last_seen_at' => 'Last seen', 'created_at' => 'Joined'] as $column => $label)
                        <th><a href="{{ route('admin.users', array_merge(request()->query(), ['sort' => $column, 'dir' => $sort === $column && $dir === 'asc' ? 'desc' : 'asc'])) }}">{{ $label }}</a></th>
                    @endforeach
                    <th class="num">Reports</th>
                    <th>Role</th>
                </tr>
            </thead>
            <tbody>
            @forelse ($users as $user)
                <tr>
                    <td>
                        <a href="{{ route('admin.users.show', $user) }}"><strong>{{ $user->name }}</strong></a>
                        <div class="sub">#{{ $user->id }}@if ($user->country_code) · {{ $user->country_code }}@endif</div>
                    </td>
                    <td>{{ $user->email }}</td>
                    <td><span @class(['badge', 'bad' => $user->status === 'banned', 'ok' => $user->status === 'active', 'warn' => in_array($user->status, ['searching', 'in_call'], true), 'neutral' => $user->status === 'offline'])>{{ $user->status }}</span></td>
                    <td class="nowrap sub">{{ $user->last_seen_at?->diffForHumans() ?: '—' }}</td>
                    <td class="nowrap sub">{{ $user->created_at?->toDateString() }}</td>
                    <td class="num">
                        @if ($user->reports_received_count > 0)
                            <span class="badge warn">{{ $user->reports_received_count }}</span>
                        @else
                            <span class="sub">0</span>
                        @endif
                    </td>
                    <td><span @class(['badge', 'neutral' => $user->staffRole() === 'member'])>{{ $user->staffRole() }}</span></td>
                </tr>
            @empty
                <tr><td class="empty" colspan="7">No users match these filters.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="pager">{{ $users->links() }}</div>
    </section>
@endsection
