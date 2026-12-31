@extends('layouts.admin')

@section('crumb', 'Match')

@section('content')
    <h1>Match #{{ $match->id }}</h1>
    <p class="lead">{{ $match->status }} · {{ $match->end_reason ?: 'open' }} · {{ $seconds }}s elapsed. Media and chat transcripts are not stored here.</p>

    <section class="panel mb">
        <p>@if ($match->userOne)<a href="{{ route('admin.users.show', $match->userOne) }}"><strong>{{ $match->userOne->name }}</strong></a> <span class="sub">{{ $match->userOne->email }}</span>@else User @endif</p>
        <p>@if ($match->userTwo)<a href="{{ route('admin.users.show', $match->userTwo) }}"><strong>{{ $match->userTwo->name }}</strong></a> <span class="sub">{{ $match->userTwo->email }}</span>@else Waiting for partner @endif</p>
        <p class="hint">Started {{ $match->created_at }}@if ($match->connected_at) · Connected {{ $match->connected_at }}@endif@if ($match->ended_at) · Ended {{ $match->ended_at }}@endif</p>
    </section>

    <section class="panel">
        <h2>Event timeline</h2>
        <table>
            <tbody>
            @forelse ($events as $event)
                <tr>
                    <td><code>{{ $event->type }}</code></td>
                    <td class="num sub">{{ $event->created_at }}</td>
                </tr>
            @empty
                <tr><td class="empty" colspan="2">No events recorded.</td></tr>
            @endforelse
            </tbody>
        </table>
    </section>
@endsection
