@extends('layouts.app', ['title' => 'Page removed — '.($brand->site_name ?? 'Koko Meet')])
@section('content')
    <section class="card">
        <h1>Page removed</h1>
        <p>This page was retired and is not coming back.</p>
        <p class="switch">
            <a href="{{ url('/') }}">Home</a>
            <a href="/random-video-chat">Random Video Chat</a>
            <a href="/help">Help</a>
        </p>
    </section>
@endsection
