@php
    $isPreview = ! empty($previewCssUrl ?? null);
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $headline }}</title>
    @if ($isPreview)
        <link rel="stylesheet" href="{{ $previewCssUrl }}">
    @endif
</head>
<body class="km-body"@if (! $isPreview) style="margin:0;padding:24px;background:#f6f3ec;font-family:Inter,'Segoe UI',system-ui,sans-serif;color:#0e1015;"@endif>
    <table class="km-card" role="presentation" width="100%" cellpadding="0" cellspacing="0"@if (! $isPreview) style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e5e2d9;border-radius:12px;overflow:hidden;"@endif>
        <tr>
            <td class="km-head"@if (! $isPreview) style="padding:22px 26px;background:#0e1015;color:#f6f4ef;"@endif>
                <strong class="km-brand"@if (! $isPreview) style="font-size:17px;letter-spacing:-0.02em;"@endif>Koko Meet</strong>
                @if ($subtitle !== '')
                    <span class="km-sub"@if (! $isPreview) style="display:block;font-size:12px;color:#a2a8b5;margin-top:3px;"@endif>{{ $subtitle }}</span>
                @endif
            </td>
        </tr>
        <tr>
            <td class="km-content"@if (! $isPreview) style="padding:26px;font-size:14px;line-height:1.62;color:#3f4654;"@endif>
                <h1 class="km-h1"@if (! $isPreview) style="margin:0 0 14px;font-size:20px;font-weight:650;letter-spacing:-0.02em;color:#0e1015;"@endif>{{ $headline }}</h1>
                @if (! empty($bodyHtml))
                    {!! $bodyHtml !!}
                @else
                    @foreach ($paragraphs as $paragraph)
                        <p class="km-p"@if (! $isPreview) style="margin:0 0 14px;font-size:14px;line-height:1.62;color:#3f4654;"@endif>{!! nl2br(e($paragraph)) !!}</p>
                    @endforeach
                @endif
                @if ($ctaLabel && $ctaUrl)
                    <div class="km-cta"@if (! $isPreview) style="margin-top:22px;"@endif>
                        <a class="km-btn" href="{{ $ctaUrl }}"@if (! $isPreview) style="display:inline-block;padding:11px 20px;background:#1f51ff;color:#ffffff;text-decoration:none;border-radius:8px;font-size:14px;font-weight:600;"@endif>{{ $ctaLabel }}</a>
                    </div>
                @endif
            </td>
        </tr>
        <tr>
            <td class="km-foot"@if (! $isPreview) style="padding:14px 26px;background:#fcfbf8;border-top:1px solid #e5e2d9;font-size:12px;color:#667085;"@endif>
                This email was sent to {{ $user->email }} because of activity on your Koko Meet account. Koko Meet is intended for adults aged 18+.
            </td>
        </tr>
    </table>
</body>
</html>
