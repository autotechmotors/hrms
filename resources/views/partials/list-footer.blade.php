@php
    $paginator->appends(request()->except('page', 'partial'))->onEachSide(1);
    $pageSize = request()->input('per_page') === 'all' ? 'all' : (string) $paginator->perPage();
    $pageChoices = \App\Support\PageSize::CHOICES;
    if ($pageSize !== 'all' && ! in_array((int) $paginator->perPage(), $pageChoices, true)) {
        array_unshift($pageChoices, (int) $paginator->perPage());
    }
@endphp
<div class="pgn" data-from="{{ $paginator->firstItem() ?? 0 }}" data-to="{{ $paginator->lastItem() ?? 0 }}" data-total="{{ $paginator->total() }}">
    <span class="el-range">
        @if ($paginator->total() > 0)
            {{ __('Showing :from–:to of :total', ['from' => $paginator->firstItem(), 'to' => $paginator->lastItem(), 'total' => $paginator->total()]) }}
        @endif
    </span>
    <label class="pgn-size">
        <span>{{ __('Per page') }}</span>
        <select name="per_page" data-page-size data-native aria-label="{{ __('Rows per page') }}">
            @foreach ($pageChoices as $size)
                <option value="{{ $size }}" @selected($pageSize === (string) $size)>{{ $size }}</option>
            @endforeach
            <option value="all" @selected($pageSize === 'all')>{{ __('All') }}</option>
        </select>
    </label>
    @if ($paginator->hasPages())
        <div class="el-pages">{{ $paginator->links('partials.list-pager') }}</div>
    @endif
</div>
