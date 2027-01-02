{{ $headline }}

@if (! empty($bodyText))
{{ $bodyText }}
@else
@foreach ($paragraphs as $paragraph)
{{ $paragraph }}

@endforeach
@endif
@if ($ctaLabel && $ctaUrl)

{{ $ctaLabel }}: {{ $ctaUrl }}
@endif

---
Sent to {{ $user->email }} because of activity on your Koko Meet account. Intended for adults aged 18+.
