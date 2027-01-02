@extends('layouts.admin')

@section('crumb', 'Mail settings')

@section('content')
    <div class="page-head">
        <div>
            <h1>Mail settings</h1>
            <p class="lead">SMTP credentials are encrypted with <code>APP_KEY</code> and never displayed. Emails send synchronously without a queue worker.</p>
        </div>
        <div class="pill-row">
            <span @class(['badge', 'ok' => $mail['mailer'] === 'smtp' && $mail['has_password'], 'warn' => $mail['mailer'] !== 'smtp' || ! $mail['has_password']])>
                {{ $mail['mailer'] === 'smtp' ? ($mail['has_password'] ? 'SMTP configured' : 'SMTP password missing') : 'Log mode' }}
            </span>
        </div>
    </div>

    <nav class="tabs" aria-label="Mail settings sections">
        <a href="{{ route('admin.mail') }}" @class(['is-on' => ($tab ?? 'smtp') === 'smtp'])>SMTP settings</a>
        <a href="{{ route('admin.mail', ['tab' => 'templates']) }}" @class(['is-on' => ($tab ?? 'smtp') === 'templates'])>Email templates</a>
    </nav>

    @if ($decryptFailed ?? false)
        <div class="errors" role="alert">
            <p><strong>Saved mail settings could not be decrypted</strong> (the stored value is corrupted or was encrypted with a different <code>APP_KEY</code>). Re-enter your SMTP settings and password below, then click <strong>Save settings</strong> to recover cleanly.</p>
        </div>
    @endif

    @if (($tab ?? 'smtp') === 'templates')
        <p class="hint mb">Customize the wording of automated user emails. Allowed HTML tags: <code>&lt;p&gt;</code>, <code>&lt;br&gt;</code>, <code>&lt;h2&gt;</code>, <code>&lt;h3&gt;</code>, <code>&lt;strong&gt;</code>, <code>&lt;em&gt;</code>, <code>&lt;ul&gt;</code>, <code>&lt;ol&gt;</code>, <code>&lt;li&gt;</code>, and safe <code>&lt;a href&gt;</code> links. Plain text paragraphs also work automatically.</p>

        <div class="stack tpl-list">
            @foreach ($templateDefs as $key => $def)
                @php
                    $tpl = $templates[$key];
                    $isOld = old('template_key') === $key;
                    $val = fn (string $field) => $isOld ? old($field, $tpl[$field]) : $tpl[$field];
                @endphp
                <section class="panel tpl-card" data-template-card data-preview-url="{{ route('admin.mail.templates.preview', ['template' => $key]) }}">
                    <div class="tpl-head">
                        <div>
                            <h2>{{ $def['label'] }}</h2>
                            <p class="hint">{{ $def['description'] }}</p>
                        </div>
                        <div class="pill-row">
                            <span class="badge warn" data-dirty-badge hidden>Unsaved changes</span>
                            <span @class(['badge', 'ok' => $tpl['is_custom'], 'neutral' => ! $tpl['is_custom']])>
                                {{ $tpl['is_custom'] ? 'Custom' : 'Default' }}
                            </span>
                        </div>
                    </div>

                    <div class="tpl-grid">
                        <div class="tpl-editor">
                            <div class="tpl-tokens" aria-label="Available placeholders">
                                <span class="tpl-tokens-label">Placeholders (click to copy):</span>
                                @foreach ($def['placeholders'] as $token => $meaning)
                                    <button type="button" class="tpl-token" data-copy-token="{{ $token }}" data-label="{{ $token }}" title="{{ $meaning }}">{{ $token }}</button>
                                @endforeach
                            </div>

                            <form class="stack" method="POST" action="{{ route('admin.mail.templates.update', ['template' => $key]) }}" data-template-form>
                                @csrf
                                <input type="hidden" name="template_key" value="{{ $key }}">

                                <label for="tpl-{{ $key }}-subject">Email subject
                                    <input id="tpl-{{ $key }}-subject" name="subject" type="text" required maxlength="140" value="{{ $val('subject') }}">
                                </label>

                                <label for="tpl-{{ $key }}-heading">Email heading
                                    <input id="tpl-{{ $key }}-heading" name="heading" type="text" required maxlength="160" value="{{ $val('heading') }}">
                                </label>

                                <label for="tpl-{{ $key }}-body">Email body
                                    <textarea id="tpl-{{ $key }}-body" name="body" rows="8" required maxlength="8000" class="tpl-textarea">{{ $val('body') }}</textarea>
                                </label>

                                <div class="grid-2">
                                    <label for="tpl-{{ $key }}-cta-text">CTA button text <span class="sub">(optional)</span>
                                        <input id="tpl-{{ $key }}-cta-text" name="cta_text" type="text" maxlength="60" value="{{ $val('cta_text') }}" placeholder="Leave blank to hide button">
                                    </label>
                                    <label for="tpl-{{ $key }}-cta-url">CTA button URL <span class="sub">(optional)</span>
                                        <input id="tpl-{{ $key }}-cta-url" name="cta_url" type="text" maxlength="255" value="{{ $val('cta_url') }}" placeholder="/home or https://kokomeet.live">
                                    </label>
                                </div>

                                <div class="tpl-actions">
                                    <button type="submit">Save changes</button>
                                </div>
                            </form>

                            <form class="tpl-reset-form" method="POST" action="{{ route('admin.mail.templates.reset', ['template' => $key]) }}" data-confirm="Restore the default {{ $def['label'] }}? Your custom wording will be replaced.">
                                @csrf
                                <button type="submit" class="secondary btn-sm">Restore default template</button>
                            </form>
                        </div>

                        <div class="tpl-preview">
                            <div class="tpl-preview-head">
                                <span class="tpl-preview-label">Live preview (sample recipient: Asha Patel)</span>
                                <p class="tpl-preview-subject"><strong>Subject:</strong> <span data-preview-subject>{{ $tpl['subject'] }}</span></p>
                            </div>
                            <iframe class="tpl-preview-frame" title="{{ $def['label'] }} preview" sandbox="" data-preview-frame></iframe>
                        </div>
                    </div>
                </section>
            @endforeach
        </div>

        <script src="{{ asset('js/mail-templates.js') }}?v={{ filemtime(public_path('js/mail-templates.js')) }}"></script>
    @else
        <form class="panel stack mb" method="POST" action="{{ route('admin.mail.update') }}" data-dirty data-confirm="Save mail settings?">
            @csrf

            <div class="grid-2">
                <label for="mailer">Delivery mode
                    <select id="mailer" name="mailer">
                        <option value="log" @selected(old('mailer', $mail['mailer']) === 'log')>Log</option>
                        <option value="smtp" @selected(old('mailer', $mail['mailer']) === 'smtp')>SMTP</option>
                    </select>
                </label>
                <label for="encryption">Encryption
                    <select id="encryption" name="encryption">
                        <option value="ssl" @selected(old('encryption', $mail['encryption']) === 'ssl')>SSL / TLS (Port 465)</option>
                        <option value="tls" @selected(old('encryption', $mail['encryption']) === 'tls')>STARTTLS (Port 587)</option>
                        <option value="none" @selected(old('encryption', $mail['encryption']) === 'none')>None</option>
                    </select>
                </label>
                <label for="host">SMTP host
                    <input id="host" name="host" required value="{{ old('host', $mail['host']) }}" placeholder="smtp.hostinger.com">
                </label>
                <label for="port">SMTP port
                    <input id="port" name="port" type="number" min="1" max="65535" required value="{{ old('port', $mail['port']) }}" placeholder="465">
                </label>
                <label for="username">SMTP username
                    <input id="username" name="username" autocomplete="off" value="{{ old('username', $mail['username']) }}" placeholder="support@kokomeet.live">
                </label>
                <label for="password">SMTP password
                    @if ($mail['has_password'])
                        <span class="badge ok">Saved</span>
                    @else
                        <span class="badge warn">Missing</span>
                    @endif
                    <input id="password" name="password" type="password" autocomplete="new-password" placeholder="{{ $mail['has_password'] ? 'Leave blank to keep saved password' : 'Enter SMTP password' }}">
                </label>
                <label for="from_address">From email
                    <input id="from_address" name="from_address" type="email" required value="{{ old('from_address', $mail['from_address']) }}" placeholder="support@kokomeet.live">
                </label>
                <label for="from_name">From name
                    <input id="from_name" name="from_name" required value="{{ old('from_name', $mail['from_name']) }}" placeholder="Koko Meet">
                </label>
                <label for="notify_email">Admin notification recipient
                    <input id="notify_email" name="notify_email" type="email" required value="{{ old('notify_email', $mail['notify_email']) }}" placeholder="support@kokomeet.live">
                </label>
            </div>

            @if ($mail['has_password'])
                <label class="check">
                    <input type="checkbox" name="clear_password" value="1">
                    Clear saved SMTP password
                </label>
            @endif

            <div class="card-actions">
                <button type="submit">Save settings</button>
            </div>
        </form>

        <form class="panel stack" method="POST" action="{{ route('admin.mail.test') }}">
            @csrf
            <h2>Send test email</h2>
            <div class="grid-2">
                <label for="test_email">Recipient
                    <input id="test_email" name="test_email" type="email" value="{{ old('test_email', $mail['notify_email']) }}" placeholder="support@kokomeet.live">
                </label>
                <label for="template">Email type
                    <select id="template" name="template">
                        <option value="smtp">Basic SMTP test</option>
                        <option value="registration_alert">Admin registration alert</option>
                        <option value="welcome">Welcome email</option>
                        <option value="welcome_back">Welcome back email</option>
                    </select>
                </label>
            </div>
            <div>
                <button type="submit" class="secondary">Send test email</button>
            </div>
        </form>
    @endif
@endsection
