@extends('layouts.app')
@section('title', __('Advance records'))
@section('content')
    <div class="ph">
        <div>
            <h1>{{ __('Advance records') }}</h1>
            <p>{{ __('Pending, approved, recovered, and remaining advance, person by person.') }}</p>
        </div>
        <a class="btn" href="{{ route('advances.index') }}">{{ __('Advances') }}</a>
    </div>

    <div class="ar-stats g c4">
        <div class="card kp">
            <small>{{ __('People') }}</small>
            <b>{{ $stats['people'] }}</b>
            <span>{{ __('Took an advance') }}</span>
        </div>
        <div class="card kp">
            <small>{{ __('Pending') }}</small>
            <b>{{ $stats['pending'] }}</b>
            <span>{{ __('Waiting for the accountant') }}</span>
        </div>
        <div class="card kp">
            <small>{{ __('Recovered') }}</small>
            <b>₹{{ number_format($stats['recovered'], 2) }}</b>
            <span>{{ __('Posted from salary') }}</span>
        </div>
        <div class="card kp">
            <small>{{ __('Remaining') }}</small>
            <b>₹{{ number_format($stats['remaining'], 2) }}</b>
            <span>{{ __('Still to deduct') }}</span>
        </div>
    </div>

    @if($months->isNotEmpty())
        <div class="ar-months">
            @foreach($months as $month)
                <article class="card ar-month">
                    <small>{{ \Carbon\Carbon::createFromFormat('Y-m', $month['month'])->format('M Y') }}</small>
                    <b>₹{{ number_format($month['amount'], 2) }}</b>
                    <span>{{ __('Advance given') }}</span>
                </article>
            @endforeach
        </div>
    @endif

    <section class="card ar" id="advanceRecords">
        <form class="tbar ar-bar" id="advanceRecordFilters" method="get" action="{{ route('advances.records') }}">
            <div class="sr">
                <span><x-i name="search" /></span>
                <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="{{ __('Search employee') }}" autocomplete="off">
            </div>
        </form>
        <div id="advanceRecordResults">
            @include('operations.advances._records')
        </div>
    </section>
@endsection

@push('scripts')
<script>
(function ($) {
    const filters = $('#advanceRecordFilters');
    const results = $('#advanceRecordResults');
    if (!filters.length) return;
    const token = $('meta[name="csrf-token"]').attr('content');
    let timer = null;
    let req = null;

    function load(extra) {
        if (req && req.readyState !== 4) req.abort();
        const data = filters.serializeArray();
        data.push({ name: 'partial', value: 1 });
        if (extra && extra.page) data.push({ name: 'page', value: extra.page });
        req = $.ajax({
            url: @json(route('advances.records')),
            data: $.param(data),
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token }
        }).done(function (html) {
            results.html(html);
        }).fail(function (xhr, status) {
            if (status === 'abort') return;
            window.toast(@json(__('Could not load advance records.')), 'er');
        });
    }

    filters.on('submit', function (event) {
        event.preventDefault();
        load({ page: 1 });
    });
    filters.on('input', 'input[name="q"]', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { load({ page: 1 }); }, 280);
    });
    results.on('click', '.pgn a', function (event) {
        event.preventDefault();
        const url = new URL(this.href, window.location.origin);
        load({ page: url.searchParams.get('page') || 1 });
    });
})(jQuery);
</script>
@endpush
