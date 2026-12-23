@extends('layouts.marketing')

@section('content')
    @include('partials.public-header')
    <main class="doc">
        @include('partials.breadcrumbs')
        <article class="card wide legal">
        <h1>Community Guidelines</h1>
        <p>These rules apply to every video call and text chat on Koko Meet. Breaking them can lead to a temporary suspension or a permanent account ban.</p>

        <h2>Minimum Age</h2>
        <p>Koko Meet is strictly for adults aged 18 and above. Users self-confirm their age during profile setup; we do not verify age with an identity document. Do not use the service if you are under 18.</p>

        <h2>Prohibited Behaviour</h2>
        <ul>
            <li>Harassment, bullying, threats, hate speech, spam, scams, or impersonation.</li>
            <li>Explicit sexual content, nudity, or any sexual content involving minors.</li>
            <li>Doxxing, coercion, stalking, or pressuring someone for private contact or financial details.</li>
            <li>Capturing, recording, screenshotting, or sharing another person’s video or audio without permission.</li>
        </ul>

        <h2>Enforcement</h2>
        <p>Moderators review submitted reports and relevant account history. Accounts that violate these guidelines may be temporarily suspended or permanently banned without notice. For practical call-safety advice, visit the <a href="/safety">Safety Center</a>.</p>
        </article>
    </main>
    @include('partials.public-footer')
@endsection
