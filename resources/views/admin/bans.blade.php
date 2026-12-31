@extends('layouts.admin')

@section('crumb', 'Bans')

@section('content')
    <h1>Bans</h1>

    <section class="metrics" aria-label="Ban summary">
        <article><span>Active</span><strong>{{ number_format($summary['active']) }}</strong></article>
        <article><span>Permanent</span><strong>{{ number_format($summary['permanent']) }}</strong></article>
        <article><span>Expired</span><strong>{{ number_format($summary['expired']) }}</strong></article>
        <article><span>Lifted</span><strong>{{ number_format($summary['lifted']) }}</strong></article>
    </section>

    <form class="filters" method="GET">
        <div><label for="q">Search</label><input id="q" name="q" value="{{ $q }}" placeholder="Name or email"></div>
        <div>
            <label for="state">State</label>
            <select id="state" name="state">
                <option value="">Any</option>
                @foreach (['active' => 'Active', 'expired' => 'Expired', 'permanent' => 'Permanent', 'lifted' => 'Lifted'] as $value => $label)
                    <option value="{{ $value }}" @selected($state === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </div>
        <button type="submit">Filter</button>
    </form>

    <section class="panel">
        <table>
            <thead><tr><th>User</th><th>Reason</th><th>Until</th><th>Remaining</th><th>By</th><th>State / Action</th></tr></thead>
            <tbody>
            @forelse ($bans as $ban)
                <tr>
                    <td>@if ($ban->user)<a href="{{ route('admin.users.show', $ban->user) }}">{{ $ban->user->name }}</a>@else Removed @endif</td>
                    <td>{{ $ban->reason }}</td>
                    <td class="nowrap sub">{{ $ban->permanent ? 'Permanent' : ($ban->banned_until?->toDayDateTimeString() ?: '—') }}</td>
                    <td class="nowrap sub">{{ $ban->lifted_at ? '—' : ($ban->permanent ? 'Permanent' : ($ban->banned_until?->isFuture() ? $ban->banned_until->diffForHumans() : 'Expired')) }}</td>
                    <td>{{ $ban->admin->name ?? '—' }}</td>
                    <td>
                        <span @class(['badge', 'ok' => $ban->lifted_at, 'bad' => ! $ban->lifted_at])>{{ $ban->lifted_at ? 'Lifted' : 'Active' }}</span>
                        @if (! $ban->lifted_at)
                            <form class="inline-form mt-sm" method="POST" action="{{ route('admin.bans.revise', $ban) }}" data-confirm="Change this ban?">
                                @csrf
                                <input name="hours" type="number" min="1" max="8760" value="24" aria-label="Hours remaining">
                                <button type="submit" class="btn-sm">Update hrs</button>
                                <button type="submit" name="lift" value="1" class="secondary btn-sm">Lift</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td class="empty" colspan="6">No bans recorded.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="pager">{{ $bans->links() }}</div>
    </section>
@endsection
