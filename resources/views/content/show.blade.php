@extends('layouts.marketing')

@section('content')
    @include('partials.public-header')
    <main class="doc">
        @include('partials.breadcrumbs')
        <article>
            <h1>{{ $content->title }}</h1>
            @if ($content->excerpt)<p class="lead">{{ $content->excerpt }}</p>@endif
            @if ($content->featured_image)
                <img src="{{ $brand->assetAbsolute($content->featured_image) }}" alt="{{ $content->image_alt }}" @if ($content->image_width) width="{{ $content->image_width }}" height="{{ $content->image_height }}" @endif decoding="async">
            @endif
            @if ($content->type === 'faq' && $content->faqPairs() !== [])
                @foreach ($content->faqPairs() as $faq)
                    <h2>{{ $faq['q'] }}</h2>
                    <p>{!! \App\Models\Content::linked($faq['a']) !!}</p>
                @endforeach
            @elseif ($content->type === 'glossary' && $content->glossaryTerms() !== [])
                <dl>
                    @foreach ($content->glossaryTerms() as $term)
                        <dt>{{ $term['term'] }}</dt>
                        <dd>{{ $term['definition'] }}</dd>
                    @endforeach
                </dl>
            @else
                @foreach ($content->blocks() as $block)
                    @if ($block['type'] === 'h2')
                        <h2>{{ $block['text'] }}</h2>
                    @elseif ($block['type'] === 'h3')
                        <h3>{{ $block['text'] }}</h3>
                    @elseif ($block['type'] === 'ul')
                        <ul>
                            @foreach ($block['items'] as $item)
                                <li>{!! \App\Models\Content::linked($item) !!}</li>
                            @endforeach
                        </ul>
                    @elseif ($block['type'] === 'ol')
                        <ol>
                            @foreach ($block['items'] as $item)
                                <li>{!! \App\Models\Content::linked($item) !!}</li>
                            @endforeach
                        </ol>
                    @else
                        <p>{!! \App\Models\Content::linked($block['text']) !!}</p>
                    @endif
                @endforeach
            @endif
            @if ($content->published_at)
                <p class="meta">
                    @if ($content->author)By {{ $content->author->name }} · @endif
                    Published <time datetime="{{ $content->published_at->toAtomString() }}">{{ $content->published_at->toFormattedDateString() }}</time>@if ($content->updated_at) · Updated <time datetime="{{ $content->updated_at->toAtomString() }}">{{ $content->updated_at->toFormattedDateString() }}</time>@endif
                </p>
            @endif
        </article>
        @if ($related->isNotEmpty())
            <aside class="related">
                <h2>Related</h2>
                <ul>
                    @foreach ($related as $item)
                        <li><a href="{{ $item->publicPath() }}">{{ $item->title }}</a></li>
                    @endforeach
                </ul>
            </aside>
        @endif
    </main>
    @include('partials.public-footer')
@endsection
