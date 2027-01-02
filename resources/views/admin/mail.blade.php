@extends('layouts.admin')

@section('crumb', 'Mail settings')

@section('content')
    <div class="page-head">
        <div>
            <h1>Mail settings</h1>
            <p class="lead">Configure outgoing SMTP, instant admin registration alerts, and user welcome / welcome-back emails. Passwords are stored encrypted with <code>APP_KEY</code> and never displayed.</p>
        </div>
        <div class="pill-row">
            <span @class(['badge', 'ok' => $mail['mailer'] === 'smtp' && $mail['has_password'], 'warn' => $mail['mailer'] !== 'smtp' || ! $mail['has_password']])>
                {{ $mail['mailer'] === 'smtp' ? ($mail['has_password'] ? 'SMTP configured' : 'SMTP password missing') : 'Log mode (no email sent)' }}
            </span>
        </div>
    </div>

    @if ($decryptFailed ?? false)
        <div class="errors" role="alert">
            <p><strong>Saved mail settings could not be decrypted</strong> (the stored value was likely encrypted with a different <code>APP_KEY</code>). Re-enter your SMTP settings and password below, then click <strong>Save mail settings</strong> to overwrite it cleanly.</p>
        </div>
    @endif

    @if ($needsStepUp ?? false)
        <div class="gap-note card-actions">
            <span><strong>Google verification required to save:</strong> Verify your identity once before entering your SMTP password so the form isn't reset on redirect.</span>
            <a class="btn btn-sm" href="{{ route('auth.google.stepup') }}">Verify with Google</a>
        </div>
    @endif

    <form class="panel stack mb" method="POST" action="{{ route('admin.mail.update') }}" data-dirty data-confirm="Save mail settings and email templates?">
        @csrf

        <div class="group">
            <h2>Admin registration alert</h2>
            <p class="hint">Sends an email immediately when a brand-new user completes registration (no queue worker required).</p>
            <label class="check">
                <input type="checkbox" name="notify_new_registration" value="1" @checked(old('notify_new_registration', $mail['notify_new_registration']))>
                Send instant email when a new user registers
            </label>
            <div class="mt-sm">
                <label for="notify_email">Alert recipient email
                    <input id="notify_email" name="notify_email" type="email" required value="{{ old('notify_email', $mail['notify_email']) }}" placeholder="support@kokomeet.live">
                </label>
            </div>
        </div>

        <div class="group">
            <h2>Welcome email (sent on signup)</h2>
            <p class="hint">Sent instantly to new users after registration. Placeholders: <code>{name}</code>, <code>{email}</code>, <code>{site_name}</code>. Blank lines start a new paragraph. HTML is escaped.</p>
            <label class="check">
                <input type="checkbox" name="welcome_enabled" value="1" @checked(old('welcome_enabled', $mail['welcome_enabled']))>
                Send welcome email on new signup
            </label>
            <div class="stack mt-sm">
                <label for="welcome_subject">Subject
                    <input id="welcome_subject" name="welcome_subject" maxlength="140" required value="{{ old('welcome_subject', $mail['welcome_subject']) }}">
                </label>
                <label for="welcome_body">Message body
                    <textarea id="welcome_body" name="welcome_body" rows="5" maxlength="4000" required>{{ old('welcome_body', $mail['welcome_body']) }}</textarea>
                </label>
            </div>
        </div>

        <div class="group">
            <h2>Welcome back email (sent on login)</h2>
            <p class="hint">Sent instantly to returning users after sign-in (never on new signup or banned accounts). Extra placeholders: <code>{time_ist}</code>, <code>{time_utc}</code>.</p>
            <label class="check">
                <input type="checkbox" name="welcome_back_enabled" value="1" @checked(old('welcome_back_enabled', $mail['welcome_back_enabled']))>
                Send welcome-back email on login
            </label>
            <div class="stack mt-sm">
                <label for="welcome_back_subject">Subject
                    <input id="welcome_back_subject" name="welcome_back_subject" maxlength="140" required value="{{ old('welcome_back_subject', $mail['welcome_back_subject']) }}">
                </label>
                <label for="welcome_back_body">Message body
                    <textarea id="welcome_back_body" name="welcome_back_body" rows="5" maxlength="4000" required>{{ old('welcome_back_body', $mail['welcome_back_body']) }}</textarea>
                </label>
            </div>
        </div>

        <div class="group">
            <h2>Outgoing mail server (Hostinger SMTP)</h2>
            <p class="hint">For Hostinger Email: host <code>smtp.hostinger.com</code>, port <code>465</code>, encryption <strong>SSL / TLS</strong>, username <code>support@kokomeet.live</code>.</p>
            <div class="grid-2">
                <label for="mailer">Mailer driver
                    <select id="mailer" name="mailer">
                        <option value="smtp" @selected(old('mailer', $mail['mailer']) === 'smtp')>SMTP (live delivery)</option>
                        <option value="log" @selected(old('mailer', $mail['mailer']) === 'log')>Log only (no emails sent)</option>
                    </select>
                </label>
                <label for="encryption">Encryption
                    <select id="encryption" name="encryption">
                        <option value="ssl" @selected(old('encryption', $mail['encryption']) === 'ssl')>SSL / TLS (Port 465 — Hostinger)</option>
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
                        <span class="badge warn">Not set</span>
                    @endif
                    <input id="password" name="password" type="password" autocomplete="new-password" placeholder="{{ $mail['has_password'] ? 'Leave blank to keep saved password' : 'Enter mailbox password' }}">
                </label>
                <label for="from_address">From address
                    <input id="from_address" name="from_address" type="email" required value="{{ old('from_address', $mail['from_address']) }}" placeholder="support@kokomeet.live">
                </label>
                <label for="from_name">From name
                    <input id="from_name" name="from_name" required value="{{ old('from_name', $mail['from_name']) }}" placeholder="Koko Meet">
                </label>
            </div>
            @if ($mail['has_password'])
                <label class="check mt-sm">
                    <input type="checkbox" name="clear_password" value="1">
                    Clear saved SMTP password
                </label>
            @endif
        </div>

        <div class="card-actions">
            <button type="submit">Save mail settings</button>
            <span class="sub">Saving requires Google re-authentication within 12h when enabled.</span>
        </div>
    </form>

    <form class="panel stack" method="POST" action="{{ route('admin.mail.test') }}">
        @csrf
        <h2>Send test email</h2>
        <p class="hint">Sends an immediate preview using your currently saved SMTP settings and templates.</p>
        <div class="grid-2">
            <label for="test_email">Recipient
                <input id="test_email" name="test_email" type="email" value="{{ old('test_email', $mail['notify_email']) }}" placeholder="support@kokomeet.live">
            </label>
            <label for="template">Email preview
                <select id="template" name="template">
                    <option value="smtp">Basic SMTP test</option>
                    <option value="welcome">Welcome email (signup)</option>
                    <option value="welcome_back">Welcome back email (login)</option>
                    <option value="registration_alert">Admin registration alert</option>
                </select>
            </label>
        </div>
        <div>
            <button type="submit" class="secondary">Send test email</button>
        </div>
    </form>
@endsection
