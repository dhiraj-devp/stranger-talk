@extends('layouts.marketing')

@section('content')
    @include('partials.public-header')
    <main class="doc">
        @include('partials.breadcrumbs')
        <h1>{{ $name }}</h1>
        <p>{{ $description }}</p>
        @forelse ($items as $item)
            <article>
                <h2><a href="{{ $item->publicPath() }}">{{ $item->title }}</a></h2>
                @if ($item->excerpt)<p>{{ $item->excerpt }}</p>@endif
                @if ($item->published_at)
                    <p class="meta"><time datetime="{{ $item->published_at->toAtomString() }}">{{ $item->published_at->toFormattedDateString() }}</time></p>
                @endif
            </article>
        @empty
            <p>Nothing has been published here yet.</p>
        @endforelse
        @if ($items->hasPages())
            <nav class="pager" aria-label="Pagination">
                @if ($items->onFirstPage())
                    <span class="pager-disabled">Previous</span>
                @else
                    <a class="btn btn-ghost" href="{{ $items->currentPage() === 2 ? url()->current() : $items->previousPageUrl() }}" rel="prev">Previous</a>
                @endif
                <span class="pager-info">Page {{ $items->currentPage() }} of {{ $items->lastPage() }}</span>
                @if ($items->hasMorePages())
                    <a class="btn btn-ghost" href="{{ $items->nextPageUrl() }}" rel="next">Next</a>
                @else
                    <span class="pager-disabled">Next</span>
                @endif
            </nav>
        @endif
    </main>
    @include('partials.public-footer')
@endsection
