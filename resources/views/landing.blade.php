@extends('layouts.marketing')

@section('body-class', 'km-landing')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/landing.css') }}?v={{ filemtime(public_path('css/landing.css')) }}">
@endpush

@section('content')
    @include('partials.public-header')

    <main>
        {{-- A. Hero — Art-Directed Editorial Composition on Warm Ivory --}}
        <section class="km-hero">
            <div class="km-wrap km-hero-grid">
                <div class="km-hero-copy">
                    <p class="km-hero-seo-label">Random video chat · India</p>
                    <h1 class="km-display">
                        <span class="km-line">The next great</span>
                        <span class="km-line">conversation could</span>
                        <span class="km-line">start with a <em>stranger.</em></span>
                    </h1>
                    <p class="km-hero-tagline"><em>Be there for the hello.</em></p>
                    <p class="km-hero-lead">Meet new people through one-to-one video chat. No public rooms, no endless feeds. Just real-time conversations with someone new.</p>
                    <div class="km-hero-actions">
                        <a class="km-btn-primary" href="{{ route('auth.google') }}" rel="nofollow">Start Video Chat</a>
                        <a class="km-link-arrow" href="#how">Discover how it works <span class="km-arrow" aria-hidden="true">→</span></a>
                    </div>
                    <p class="km-hero-trust">18+ only <span aria-hidden="true">·</span> One-to-one video <span aria-hidden="true">·</span> Leave whenever you choose</p>
                    <p class="km-hero-disclaimer">@if (config('features.preference_matching')) Matching considers saved gender and country preferences when both users match, subject to availability and safety rules. @else Matches are random. Koko Meet does not currently guarantee a match by gender, city, state, country, or language. Saved gender and country preferences do not currently affect matching. @endif</p>
                </div>
                @include('partials.call-preview')
            </div>
        </section>

        {{-- B. Manifesto Band — Deep Ink Contrast --}}
        <section class="km-band-ink" aria-label="Product principles">
            <div class="km-wrap km-manifesto">
                <div>
                    <p class="km-kicker km-kicker--light">Modern social discovery</p>
                    <p class="km-manifesto-statement">One person at a time. <em>No public rooms, no feeds,</em> no audience — just a direct video conversation when someone is ready to talk.</p>
                </div>
                <ul class="km-manifesto-list">
                    <li>
                        <strong>Random 1-to-1 pairing</strong>
                        <span>One available person per call. If no one is waiting, you stay in queue until someone joins.</span>
                    </li>
                    <li>
                        <strong>Positioned for adults in India</strong>
                        <span>Built for spontaneous conversation online. Matching is random and not restricted to one city, state, or language.</span>
                    </li>
                    <li>
                        <strong>Account-based, not anonymous</strong>
                        <span>Google sign-in and a required profile help enforce community guidelines, blocks, and moderation.</span>
                    </li>
                </ul>
            </div>
        </section>

        {{-- C. Editorial Storytelling Split — Warm Ivory --}}
        <section class="km-band-ivory" aria-label="About conversations on Koko Meet">
            <div class="km-wrap km-story-grid">
                <div class="km-story-sticky">
                    <p class="km-kicker">The experience</p>
                    <h2 class="km-h2">Built for real conversations, not endless <em>scrolling.</em></h2>
                    <p>Every session pairs two people in a private browser room with simple controls and zero clutter.</p>
                </div>
                <div class="km-story-items">
                    <article class="km-story-item">
                        <span class="km-story-num">01</span>
                        <div>
                            <h3>Meet new people through random video chat</h3>
                            <p>Some of the most memorable conversations begin with someone outside your usual circle. Koko Meet offers a direct way to connect with another available person through live one-to-one video — say hello, share an interest, and hear a new perspective.</p>
                            <p>There are no group lobbies or algorithmic feeds competing for attention.</p>
                            <div class="km-inline-links">
                                <a href="/random-video-chat">Random video chat</a>
                                <a href="/free-video-chat">Free video chat</a>
                                <a href="/features">All features</a>
                            </div>
                        </div>
                    </article>

                    <article class="km-story-item">
                        <span class="km-story-num">02</span>
                        <div>
                            <h3>Talk to strangers online, one person at a time</h3>
                            <p>When another person is available, Koko Meet connects you directly with live video and optional in-call text chat. Stay as long as the conversation flows, tap Next to find someone new, or End the call immediately.</p>
                            <p>Looking for a straightforward browser-based experience? Explore our overview pages for more context.</p>
                            <div class="km-inline-links">
                                <a href="/talk-to-strangers">Talk to strangers</a>
                                <a href="/omegle-alternative">Omegle alternative</a>
                                <a href="/ometv-alternative">OmeTV alternative</a>
                            </div>
                        </div>
                    </article>

                    <article class="km-story-item">
                        <span class="km-story-num">03</span>
                        <div>
                            <h3>Meet people across India — with honest expectations</h3>
                            <p>India spans many languages, cultures, and everyday perspectives. Koko Meet is designed for adults in India who enjoy meeting new people online, while staying transparent: matching remains random and does not guarantee a partner from India or a specific state, city, or language.</p>
                            <p>It also does not include friend lists or re-matching with the same person.</p>
                            <div class="km-inline-links">
                                <a href="/meet-new-people-online">Meet new people online</a>
                                <a href="{{ route('tools.starters') }}">Conversation starters</a>
                                <a href="{{ route('tools.questions') }}">Random questions</a>
                            </div>
                        </div>
                    </article>
                </div>
            </div>
        </section>

        {{-- D. How It Works — Connected Editorial Timeline (Warm Stone) --}}
        <section id="how" class="km-band-stone">
            <div class="km-wrap">
                <div class="km-section-head">
                    <div>
                        <p class="km-kicker">How it works</p>
                        <h2 class="km-h2">From arrival to conversation in <em>four steps.</em></h2>
                    </div>
                    <p>No desktop downloads or complex room codes. Open Koko Meet in a modern browser and start when ready.</p>
                </div>
                <ol class="km-timeline">
                    <li>
                        <span class="km-step-node" aria-hidden="true"></span>
                        <span class="km-step-idx">01</span>
                        <h3>Sign in</h3>
                        <p>Continue with Google to access Koko Meet quickly and securely.</p>
                    </li>
                    <li>
                        <span class="km-step-node" aria-hidden="true"></span>
                        <span class="km-step-idx">02</span>
                        <h3>Set up your profile</h3>
                        <p>Complete your required profile details and confirm you are 18+.</p>
                    </li>
                    <li>
                        <span class="km-step-node" aria-hidden="true"></span>
                        <span class="km-step-idx">03</span>
                        <h3>Start matching</h3>
                        <p>Enter the queue and get paired with one available person at a time.</p>
                    </li>
                    <li>
                        <span class="km-step-node" aria-hidden="true"></span>
                        <span class="km-step-idx">04</span>
                        <h3>Start talking</h3>
                        <p>Connect through live video and in-call text chat with clear controls.</p>
                    </li>
                </ol>
            </div>
        </section>

        {{-- E. Features — Asymmetric Magazine Composition (Deep Ink) --}}
        <section class="km-band-ink" aria-label="Platform features">
            <div class="km-wrap">
                <div class="km-section-head">
                    <div>
                        <p class="km-kicker km-kicker--light">Capabilities</p>
                        <h2 class="km-h2 km-h2--light">Focused tools for live <em>1-to-1 video.</em></h2>
                    </div>
                    <p class="km-muted--light">Everything needed to pair, communicate, switch devices, and stay in control — nothing superfluous.</p>
                </div>

                <div class="km-features-top">
                    <article class="km-feat-panel">
                        <div>
                            <p class="km-kicker km-kicker--light">Core matching</p>
                            <h3>Random matching &amp; live browser video</h3>
                            <p>Get paired one-to-one with an available adult right in your browser. Peer-to-peer WebRTC carries live audio and video directly when networks permit, with TURN relay fallback when direct routing fails.</p>
                        </div>
                        <div class="km-flow-strip" aria-hidden="true">
                            <span class="km-flow-pill">Queue</span>
                            <span class="km-flow-sep">→</span>
                            <span class="km-flow-pill">Matched</span>
                            <span class="km-flow-sep">→</span>
                            <span class="km-flow-pill km-flow-pill--active">Connected (WebRTC)</span>
                        </div>
                    </article>

                    <div class="km-feat-stack">
                        <article class="km-feat-panel">
                            <div>
                                <h3>In-call text chat</h3>
                                <p>Send quick messages alongside live video during an active match. There is no separate text-only room.</p>
                            </div>
                        </article>
                        <article class="km-feat-panel">
                            <div>
                                <h3>No stored recordings</h3>
                                <p>Koko Meet does not record or save video or audio calls. A TURN relay transports media only while the call is active.</p>
                            </div>
                        </article>
                    </div>
                </div>

                <div class="km-feat-ledger">
                    <article>
                        <h3>Call controls</h3>
                        <p>Mute your microphone and switch camera or mic devices when your browser lists them.</p>
                    </article>
                    <article>
                        <h3>Move on with Next</h3>
                        <p>Leave the current match and immediately search for another available person.</p>
                    </article>
                    <article>
                        <h3>End anytime</h3>
                        <p>Close the session completely without re-entering the matching queue.</p>
                    </article>
                    <article>
                        <h3>Block &amp; report</h3>
                        <p>Block accounts to avoid future pairing and submit reports for moderation review.</p>
                    </article>
                    <article>
                        <h3>Browser setup help</h3>
                        <p>Having camera or mic trouble? Check our <a class="km-help-link" href="/help">troubleshooting guide</a>.</p>
                    </article>
                </div>
            </div>
        </section>

        {{-- F. Safety & Trust — Numbered Ledger (Warm Ivory) --}}
        <section id="safety" class="km-band-ivory">
            <div class="km-wrap km-safety-grid">
                <div class="km-safety-copy">
                    <p class="km-kicker">Safety &amp; trust</p>
                    <h2 class="km-h2">Your conversations, your <em>boundaries.</em></h2>
                    <p>You never have to stay in a conversation that feels uncomfortable. Koko Meet pairs straightforward in-call controls with clear moderation policies so you remain in charge of your time.</p>
                    <div class="km-inline-links">
                        <a href="/safety">Safety Center</a>
                        <a href="{{ route('guidelines') }}">Community Guidelines</a>
                        <a href="{{ route('privacy') }}">Privacy Policy</a>
                    </div>
                </div>

                <div class="km-ledger">
                    <div class="km-ledger-row">
                        <span class="km-ledger-ico" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9"></path></svg>
                        </span>
                        <div>
                            <h3>Leave immediately</h3>
                            <p>Tap End to stop completely, or Next to disconnect and search for another available person.</p>
                        </div>
                    </div>
                    <div class="km-ledger-row">
                        <span class="km-ledger-ico" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"></circle><path d="M5.6 5.6l12.8 12.8"></path></svg>
                        </span>
                        <div>
                            <h3>Block accounts</h3>
                            <p>Blocking prevents the matching queue from pairing you with that account again where supported.</p>
                        </div>
                    </div>
                    <div class="km-ledger-row">
                        <span class="km-ledger-ico" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M5 3v18M5 4h11l-2 4 2 4H5"></path></svg>
                        </span>
                        <div>
                            <h3>Report behavior</h3>
                            <p>Moderators review submitted report text and permitted account history. They do not receive recordings of calls.</p>
                        </div>
                    </div>
                    <div class="km-ledger-row">
                        <span class="km-ledger-ico" aria-hidden="true">
                            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><rect x="4" y="11" width="16" height="10" rx="2"></rect><path d="M8 11V7a4 4 0 0 1 8 0v4"></path></svg>
                        </span>
                        <div>
                            <h3>Protect personal details</h3>
                            <p>Never share your home address, phone number, financial details, passwords, school, workplace, or private accounts.</p>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- G. Privacy Transparency Band (Paper) --}}
        <section class="km-band-paper" aria-label="Privacy details">
            <div class="km-wrap km-privacy-grid">
                <div>
                    <p class="km-kicker">Privacy transparency</p>
                    <h2 class="km-h2">Plain facts about how your media &amp; data are <em>handled.</em></h2>
                </div>
                <div class="km-privacy-cols">
                    <div>
                        <h3>Video &amp; audio transport</h3>
                        <p>Koko Meet does not store video or audio recordings. Media travels directly between browsers when networks permit. When a direct connection cannot be established, a configured TURN relay carries media solely for the duration of the call — transport, not recording.</p>
                    </div>
                    <div>
                        <h3>Account &amp; platform records</h3>
                        <p>This is not an anonymous service. You sign in with Google and complete a profile. Account records, match metadata, reports, chat retention, analytics, and IP hashing are documented in the <a href="{{ route('privacy') }}">Privacy Policy</a>.</p>
                    </div>
                </div>
            </div>
        </section>

        {{-- H. FAQ — Dynamic Backend FAQs (Warm Ivory) --}}
        <section id="faq" class="km-band-ivory">
            <div class="km-wrap">
                <div class="km-faq-grid">
                    <div>
                        <p class="km-kicker">FAQ</p>
                        <h2 class="km-h2">Questions, <em>answered.</em></h2>
                        <p class="km-faq-intro">Clear answers on how matching, privacy, browsers, and safety work on {{ $brand->site_name }}.</p>
                    </div>
                    <div class="km-faq-list">
                        @foreach (\App\Services\SeoBuilder::faqs($brand->site_name) as $faq)
                            <details>
                                <summary>{{ $faq['q'] }}</summary>
                                <div class="km-faq-a"><p>{{ $faq['a'] }}</p></div>
                            </details>
                        @endforeach
                    </div>
                </div>

                <nav class="km-explore-strip" aria-label="More about Koko Meet">
                    <span class="km-explore-label">Explore</span>
                    <a href="/random-video-chat">Random video chat</a>
                    <a href="/free-video-chat">Free video chat</a>
                    <a href="/talk-to-strangers">Talk to strangers</a>
                    <a href="/meet-new-people-online">Meet new people</a>
                    <a href="/omegle-alternative">Omegle alternative</a>
                    <a href="/ometv-alternative">OmeTV alternative</a>
                    <a href="/features">Features</a>
                    <a href="{{ route('tools.starters') }}">Conversation starters</a>
                    <a href="{{ route('tools.questions') }}">Random questions</a>
                    <a href="{{ route('tools.rather') }}">Would you rather</a>
                    <a href="{{ route('tools.topics') }}">Topic generator</a>
                    <a href="/help">Camera &amp; mic help</a>
                    <a href="/safety">Safety</a>
                    <a href="{{ route('blog') }}">Blog</a>
                    <a href="{{ route('guides') }}">Guides</a>
                </nav>
            </div>
        </section>

        {{-- I. Closing Editorial CTA (Deep Ink) --}}
        <section class="km-closing">
            <div class="km-wrap km-closing-inner">
                <p class="km-kicker km-kicker--light">Ready when you are</p>
                <h2>Your next conversation could start right <em>here.</em></h2>
                <p>Open Koko Meet in your browser, sign in with Google, and connect one-to-one with whoever is available.</p>
                <a class="km-btn-dark" href="{{ route('auth.google') }}" rel="nofollow">Start Video Chat <span aria-hidden="true">→</span></a>
                <p class="km-closing-meta">18+ adults only · Browser-based video chat · Free to sign in with Google</p>
            </div>
        </section>
    </main>

    @include('partials.public-footer')
@endsection
