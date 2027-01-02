{{ $headline }}

@foreach ($paragraphs as $paragraph)
{{ $paragraph }}

@endforeach
{{ $ctaLabel }}: {{ $ctaUrl }}

---
Sent to {{ $user->email }} because of activity on your Koko Meet account. Intended for adults aged 18+.
