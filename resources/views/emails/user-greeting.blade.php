<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $headline }}</title>
</head>
<body style="margin:0;padding:24px;background:#f6f3ec;font-family:Inter,'Segoe UI',system-ui,sans-serif;color:#0e1015;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e2d9;border-radius:12px;overflow:hidden;">
        <tr>
            <td style="padding:22px 26px;background:#0e1015;color:#f6f4ef;">
                <strong style="font-size:17px;letter-spacing:-0.02em;">Koko Meet</strong>
                @if ($subtitle !== '')
                    <span style="display:block;font-size:12px;color:#a2a8b5;margin-top:3px;">{{ $subtitle }}</span>
                @endif
            </td>
        </tr>
        <tr>
            <td style="padding:26px;">
                <h1 style="margin:0 0 14px;font-size:20px;font-weight:650;letter-spacing:-0.02em;color:#0e1015;">{{ $headline }}</h1>
                @foreach ($paragraphs as $paragraph)
                    <p style="margin:0 0 14px;font-size:14px;line-height:1.62;color:#3f4654;">{!! nl2br(e($paragraph)) !!}</p>
                @endforeach
                <div style="margin-top:22px;">
                    <a href="{{ $ctaUrl }}" style="display:inline-block;padding:11px 20px;background:#1f51ff;color:#ffffff;text-decoration:none;border-radius:8px;font-size:14px;font-weight:600;">{{ $ctaLabel }}</a>
                </div>
            </td>
        </tr>
        <tr>
            <td style="padding:14px 26px;background:#fcfbf8;border-top:1px solid #e5e2d9;font-size:12px;color:#667085;">
                This email was sent to {{ $user->email }} because of activity on your Koko Meet account. Koko Meet is intended for adults aged 18+.
            </td>
        </tr>
    </table>
</body>
</html>
