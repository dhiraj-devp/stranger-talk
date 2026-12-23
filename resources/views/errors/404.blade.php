@extends('layouts.app', ['title' => 'Page not found — '.($brand->site_name ?? 'Koko Meet')])
@section('content')
    <section class="card">
        <h1>Page not found</h1>
        <p>That address does not exist or may have moved.</p>
        <p class="switch">
            <a href="{{ url('/') }}">Home</a>
            <a href="/random-video-chat">Random Video Chat</a>
            <a href="{{ route('tools.starters') }}">Conversation Starters</a>
            <a href="/help">Help</a>
        </p>
    </section>
@endsection
