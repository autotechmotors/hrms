@extends('layouts.app')
@section('title', __('Notifications'))
@section('content')
    @php
        $showing = $notifications->total();
        $categories = [
            'all' => ['label' => __('All types'), 'count' => $totalCount],
            'gate_pass' => ['label' => __('Gate Pass'), 'count' => $categoryCounts['gate_pass'] ?? 0],
            'salary' => ['label' => __('Salary'), 'count' => $categoryCounts['salary'] ?? 0],
            'advance' => ['label' => __('Advances'), 'count' => $categoryCounts['advance'] ?? 0],
            'note' => ['label' => __('Notes'), 'count' => $categoryCounts['note'] ?? 0],
            'leave' => ['label' => __('Leave'), 'count' => $categoryCounts['leave'] ?? 0],
        ];
    @endphp

    <div class="nt-page" id="ntPageRoot">
        <div class="ph">
            <div>
                <x-back :href="route('more')" label="More" />
                <h1>{{ __('Notifications') }}</h1>
                <p id="ntHeroSub">
                    @if($unread > 0)
                        {{ $unread }} {{ __('unread') }} · {{ __('Approvals, salary requests, notes, and gate passes') }}
                    @else
                        {{ __('All caught up') }} · {{ __('Approvals, salary requests, notes, and gate passes') }}
                    @endif
                </p>
            </div>
            <div class="ac">
                @if($unread > 0)
                    <form method="post" action="{{ route('notifications.read-all', [], false) }}" class="js-nt-read-all" id="ntReadAllForm">
                        @csrf
                        <button class="btn pr" type="submit">
                            <x-i name="check" :size="15" /> {{ __('Mark all read') }} (<span id="ntReadAllCount">{{ $unread }}</span>)
                        </button>
                    </form>
                @endif
            </div>
        </div>

        <div class="nt-stats g c4">
            <div class="card kp nt-kp-unread">
                <small>{{ __('Unread') }}</small>
                <b id="ntStatUnread">{{ $unread }}</b>
                <span id="ntStatUnreadHint">{{ $unread > 0 ? __('Need your attention') : __('Everything reviewed') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Total Notices') }}</small>
                <b id="ntStatTotal">{{ $totalCount }}</b>
                <span>{{ __('Gate pass, salary, advance, notes & leave') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Reviewed') }}</small>
                <b id="ntStatRead">{{ $readCount }}</b>
                <span>{{ __('Marked as read') }}</span>
            </div>
            <div class="card kp">
                <small>{{ __('Showing') }}</small>
                <b id="ntStatShowing">{{ $showing }}</b>
                <span>{{ $filter === 'unread' ? __('Unread filter') : ($filter === 'read' ? __('Read filter') : __('Matching notices')) }}</span>
            </div>
        </div>

        <section class="card nt-toolbar">
            <form method="get" action="{{ route('notifications.index', [], false) }}" class="nt-filter-bar" id="ntFilterForm">
                <input type="hidden" name="filter" value="{{ $filter }}" id="ntFilterInput">
                <input type="hidden" name="category" value="{{ $category }}" id="ntCategoryInput">

                <div class="nt-seg" role="tablist" aria-label="{{ __('Filter by read status') }}">
                    <button type="button" class="nt-seg-btn {{ $filter === 'all' ? 'is-on' : '' }}" data-nt-filter="all">
                        {{ __('All') }} <span>{{ $totalCount }}</span>
                    </button>
                    <button type="button" class="nt-seg-btn {{ $filter === 'unread' ? 'is-on' : '' }}" data-nt-filter="unread">
                        {{ __('Unread') }} <span id="ntTabUnread">{{ $unread }}</span>
                    </button>
                    <button type="button" class="nt-seg-btn {{ $filter === 'read' ? 'is-on' : '' }}" data-nt-filter="read">
                        {{ __('Read') }} <span id="ntTabRead">{{ $readCount }}</span>
                    </button>
                </div>

                <div class="nt-cats" role="tablist" aria-label="{{ __('Filter by category') }}">
                    @foreach($categories as $key => $meta)
                        @if($key === 'all' || $meta['count'] > 0 || $category === $key)
                            <button type="button" class="nt-cat-btn {{ $category === $key ? 'is-on' : '' }}" data-nt-cat="{{ $key }}">
                                {{ $meta['label'] }}
                                <small>{{ $meta['count'] }}</small>
                            </button>
                        @endif
                    @endforeach
                </div>

                <div class="nt-search-wrap">
                    <span class="nt-search-ico"><x-i name="search" :size="15" /></span>
                    <input
                        type="search"
                        name="q"
                        id="ntSearchInput"
                        class="in form-control"
                        value="{{ $search }}"
                        placeholder="{{ __('Search name, pass #, title, reason…') }}"
                        autocomplete="off"
                    >
                </div>
            </form>
        </section>

        <div data-live-list="notifications" data-page="{{ $notifications->currentPage() }}" data-last="{{ $notifications->lastPage() }}" id="ntLiveList">
            <div class="nt-feed" data-list-rows>
                @forelse($notifications as $notification)
                    @php
                        $data = $notification->data ?? [];
                        $type = (string) ($data['type'] ?? '');
                        $unreadItem = $notification->read_at === null;
                        $tone = $data['icon'] ?? 'wn';
                        $status = trim((string) ($data['status'] ?? ''));
                        $statusTone = match ($tone) {
                            'ok' => 'ok',
                            'er' => 'er',
                            default => 'wn',
                        };

                        [$catKey, $catLabel, $catIcon, $openLabel] = match (true) {
                            str_starts_with($type, 'gate_pass_') || ! empty($data['gate_pass_id']) => ['gate_pass', __('Gate Pass'), 'shield', __('Open Gate Pass')],
                            str_starts_with($type, 'salary') || ! empty($data['salary_sheet_id']) => ['salary', __('Salary'), 'layers', __('Open Salary')],
                            str_starts_with($type, 'advance_') || ! empty($data['advance_id']) => ['advance', __('Advance'), 'wallet', __('Open Advance')],
                            $type === 'employee_note' || ! empty($data['note_id']) => ['note', __('Note'), 'mail', __('Open Note')],
                            str_starts_with($type, 'leave_') || ! empty($data['leave_request_id']) => ['leave', __('Leave'), 'cal', __('Open Leave')],
                            default => ['general', __('Notice'), 'bell', __('Open')],
                        };

                        $icoName = match ($tone) {
                            'ok' => 'check',
                            'er' => 'close',
                            default => $catIcon,
                        };

                        $chips = array_filter([
                            __('Pass') => $data['number'] ?? null,
                            __('Employee') => trim(collect([$data['employee'] ?? null, ! empty($data['employee_code']) ? '('.$data['employee_code'].')' : null])->filter()->join(' ')),
                            __('Department') => $data['department'] ?? null,
                            __('Parent') => $data['parent'] ?? null,
                            __('Type') => $data['work_type'] ?? null,
                            __('When') => $data['when'] ?? null,
                        ], fn ($value) => filled($value));
                    @endphp

                    <article class="card nt-row {{ $unreadItem ? 'is-new' : '' }}" data-nt-id="{{ $notification->id }}">
                        <div class="nt-row-ico">
                            <span class="nt-ico {{ $tone }}">
                                <x-i :name="$icoName" :size="18" />
                            </span>
                        </div>

                        <div class="nt-row-main js-nt-open-trigger">
                            <div class="nt-row-top">
                                <div class="nt-row-titles">
                                    <span class="nt-unread-dot" @if(!$unreadItem) hidden @endif aria-hidden="true"></span>
                                    <b>{{ $data['title'] ?? __('Notification') }}</b>
                                    <span class="nt-cat-tag nt-cat-{{ $catKey }}">{{ $catLabel }}</span>
                                    @if($status !== '')
                                        <span class="b {{ $statusTone }}">{{ ucfirst($status) }}</span>
                                    @endif
                                    @if($unreadItem)
                                        <span class="b wn nt-unread-pill">{{ __('Unread') }}</span>
                                    @endif
                                </div>
                                <time class="nt-row-time" title="{{ $notification->created_at?->format('d M Y, h:i A') }}">
                                    {{ $notification->created_at?->format('d M, h:i A') }} · {{ $notification->created_at?->diffForHumans() }}
                                </time>
                            </div>

                            @if(!empty($data['body']))
                                <p class="nt-row-body">{{ $data['body'] }}</p>
                            @endif

                            @if(!empty($data['reason']))
                                <div class="nt-row-reason">
                                    <span>{{ __('Reason') }}:</span>
                                    <p>{{ $data['reason'] }}</p>
                                </div>
                            @endif

                            @if($chips !== [])
                                <div class="nt-chips">
                                    @foreach($chips as $label => $value)
                                        <span class="nt-chip"><small>{{ $label }}</small> <b>{{ $value }}</b></span>
                                    @endforeach
                                </div>
                            @endif
                        </div>

                        <div class="nt-row-act">
                            <form class="nt-open-form" method="post" action="{{ route('notifications.read', $notification->id, false) }}">
                                @csrf
                                <button class="btn sm nt-open-btn" type="submit">
                                    {{ $openLabel }} <x-i name="right" :size="14" />
                                </button>
                            </form>
                            @if($unreadItem)
                                <button
                                    type="button"
                                    class="btn sm nt-mark-one js-nt-mark-read"
                                    data-url="{{ route('notifications.read', $notification->id, false) }}"
                                    title="{{ __('Mark as read') }}"
                                    aria-label="{{ __('Mark as read') }}"
                                >
                                    <x-i name="check" :size="14" />
                                </button>
                            @endif
                        </div>
                    </article>
                @empty
                    <div class="card cb empty-state" data-list-empty>
                        <h3>{{ __("You're all caught up") }}</h3>
                        <p>{{ __('No notifications match your current filter.') }}</p>
                    </div>
                @endforelse
            </div>

            @include('partials.list-footer', ['paginator' => $notifications])
        </div>
    </div>
@endsection

@push('scripts')
<script>
(function ($) {
    if (!$) return;
    const root = document.getElementById('ntPageRoot');
    if (!root) return;

    const form = document.getElementById('ntFilterForm');
    const searchInput = document.getElementById('ntSearchInput');
    const filterInput = document.getElementById('ntFilterInput');
    const categoryInput = document.getElementById('ntCategoryInput');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    let activeReq = null;
    let searchTimer = null;

    const paintUnreadEverywhere = (count) => {
        const num = Math.max(0, Number(count || 0));
        document.querySelectorAll('[data-notif-count]').forEach((el) => {
            el.textContent = num > 99 ? '99+' : String(num);
            el.classList.toggle('show', num > 0);
        });
        $('#ntStatUnread').text(num);
        $('#ntTabUnread').text(num);
        $('#ntReadAllCount').text(num);
        const total = Number($('#ntStatTotal').text() || 0);
        const readVal = Math.max(0, total - num);
        $('#ntStatRead').text(readVal);
        $('#ntTabRead').text(readVal);
        if (num <= 0) {
            $('#ntReadAllForm').remove();
            $('#ntStatUnreadHint').text({{ \Illuminate\Support\Js::from(__('Everything reviewed')) }});
            $('#ntHeroSub').text({{ \Illuminate\Support\Js::from(__('All caught up').' · '.__('Approvals, salary requests, notes, and gate passes')) }});
        }
    };

    const loadFiltered = (pushUrl) => {
        if (!form) return;
        const url = new URL(form.getAttribute('action'), window.location.origin);
        const fd = new FormData(form);
        fd.forEach((value, key) => {
            const v = String(value || '').trim();
            if (v && v !== 'all') {
                url.searchParams.set(key, v);
            }
        });
        const displayUrl = url.pathname + url.search;
        url.searchParams.set('partial', '1');

        if (activeReq) activeReq.abort();
        $('#ntLiveList').addClass('is-loading-more');

        activeReq = $.ajax({
            url: url.toString(),
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        }).done((html) => {
            const doc = new DOMParser().parseFromString(String(html), 'text/html');
            const nextList = doc.getElementById('ntLiveList');
            const currentList = document.getElementById('ntLiveList');
            if (nextList && currentList) {
                currentList.replaceWith(document.importNode(nextList, true));
            }
            const nextShowing = doc.getElementById('ntStatShowing');
            if (nextShowing) {
                $('#ntStatShowing').text(nextShowing.textContent);
            }
            if (pushUrl && window.history && window.history.replaceState) {
                window.history.replaceState({}, '', displayUrl);
            }
        }).always(() => {
            $('#ntLiveList').removeClass('is-loading-more');
        });
    };

    $(document).on('click', '[data-nt-filter]', function () {
        const val = $(this).data('nt-filter');
        filterInput.value = val;
        $('[data-nt-filter]').removeClass('is-on');
        $(this).addClass('is-on');
        loadFiltered(true);
    });

    $(document).on('click', '[data-nt-cat]', function () {
        const val = $(this).data('nt-cat');
        categoryInput.value = val;
        $('[data-nt-cat]').removeClass('is-on');
        $(this).addClass('is-on');
        loadFiltered(true);
    });

    $(form).on('submit', function (event) {
        event.preventDefault();
        loadFiltered(true);
    });

    $(searchInput).on('input', function () {
        window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(() => loadFiltered(true), 240);
    });

    $(document).on('click', '.js-nt-open-trigger', function (event) {
        if ($(event.target).closest('a, button, form').length) return;
        const openForm = $(this).closest('.nt-row').find('.nt-open-form')[0];
        if (openForm) openForm.submit();
    });

    $(document).on('click', '.js-nt-mark-read', function (event) {
        event.stopPropagation();
        const $btn = $(this);
        if ($btn.prop('disabled')) return;
        $btn.prop('disabled', true);
        const $row = $btn.closest('.nt-row');
        $.ajax({
            url: $btn.data('url'),
            method: 'POST',
            data: { _token: csrf },
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).done((res) => {
            $row.removeClass('is-new');
            $row.find('.nt-unread-dot').prop('hidden', true);
            $row.find('.nt-unread-pill').remove();
            $btn.remove();
            paintUnreadEverywhere(res?.unread_count ?? 0);
            if (filterInput.value === 'unread') {
                loadFiltered(false);
            }
        }).fail(() => {
            $btn.prop('disabled', false);
        });
    });

    $(document).on('submit', '.js-nt-read-all', function (event) {
        event.preventDefault();
        const $form = $(this);
        const $btn = $form.find('button[type="submit"]').prop('disabled', true);
        $.ajax({
            url: $form.attr('action'),
            method: 'POST',
            data: $form.serialize(),
            headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        }).done((res) => {
            $('.nt-row.is-new').removeClass('is-new').each(function () {
                $(this).find('.nt-unread-dot').prop('hidden', true);
                $(this).find('.nt-unread-pill, .js-nt-mark-read').remove();
            });
            paintUnreadEverywhere(0);
            if (window.toast && res?.message) {
                window.toast(res.message, 'ok');
            }
            if (filterInput.value === 'unread') {
                loadFiltered(false);
            }
        }).fail(() => {
            $btn.prop('disabled', false);
        });
    });
})(window.jQuery);
</script>
@endpush
