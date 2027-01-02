<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>New registration on Koko Meet</title>
</head>
<body style="margin:0;padding:24px;background:#f5f6f8;font-family:Inter,'Segoe UI',system-ui,sans-serif;color:#111827;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:10px;overflow:hidden;">
        <tr>
            <td style="padding:20px 24px;background:#0e1015;color:#f6f4ef;">
                <strong style="font-size:16px;letter-spacing:-0.02em;">Koko Meet</strong>
                <span style="display:block;font-size:12px;color:#a2a8b5;margin-top:2px;">New account registration alert</span>
            </td>
        </tr>
        <tr>
            <td style="padding:24px;">
                <h1 style="margin:0 0 12px;font-size:18px;font-weight:600;color:#111827;">A new user just registered</h1>
                <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="border-collapse:collapse;font-size:14px;margin-bottom:20px;">
                    <tr>
                        <td style="padding:8px 0;border-bottom:1px solid #e5e7eb;color:#667085;width:130px;">User ID</td>
                        <td style="padding:8px 0;border-bottom:1px solid #e5e7eb;font-weight:600;">#{{ $user->id }}</td>
                    </tr>
                    <tr>
                        <td style="padding:8px 0;border-bottom:1px solid #e5e7eb;color:#667085;">Name</td>
                        <td style="padding:8px 0;border-bottom:1px solid #e5e7eb;font-weight:600;">{{ $user->name }}</td>
                    </tr>
                    <tr>
                        <td style="padding:8px 0;border-bottom:1px solid #e5e7eb;color:#667085;">Email</td>
                        <td style="padding:8px 0;border-bottom:1px solid #e5e7eb;">{{ $user->email }}</td>
                    </tr>
                    <tr>
                        <td style="padding:8px 0;border-bottom:1px solid #e5e7eb;color:#667085;">Sign-up method</td>
                        <td style="padding:8px 0;border-bottom:1px solid #e5e7eb;">{{ $source }}</td>
                    </tr>
                    <tr>
                        <td style="padding:8px 0;border-bottom:1px solid #e5e7eb;color:#667085;">Registered (IST)</td>
                        <td style="padding:8px 0;border-bottom:1px solid #e5e7eb;">{{ $istTime }}</td>
                    </tr>
                    <tr>
                        <td style="padding:8px 0;color:#667085;">Registered (UTC)</td>
                        <td style="padding:8px 0;color:#475467;">{{ $utcTime }}</td>
                    </tr>
                </table>
                <a href="{{ $adminUrl }}" style="display:inline-block;padding:10px 18px;background:#314e89;color:#ffffff;text-decoration:none;border-radius:7px;font-size:14px;font-weight:600;">View in Admin Panel</a>
            </td>
        </tr>
    </table>
</body>
</html>
