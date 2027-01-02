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

    @if ($decryptFailed ?? false)
        <div class="errors" role="alert">
            <p><strong>Saved mail settings could not be decrypted</strong> (the stored value is corrupted or was encrypted with a different <code>APP_KEY</code>). Re-enter your SMTP settings and password below, then click <strong>Save settings</strong> to recover cleanly.</p>
        </div>
    @endif

    @if ($needsStepUp ?? false)
        <div class="gap-note card-actions">
            <span><strong>Google verification required to save:</strong> Verify your identity once before entering your SMTP password so the form isn't reset on redirect.</span>
            <a class="btn btn-sm" href="{{ route('auth.google.stepup') }}">Verify with Google</a>
        </div>
    @endif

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
            <span class="sub">Requires Google verification within 12h when enabled.</span>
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
@endsection
