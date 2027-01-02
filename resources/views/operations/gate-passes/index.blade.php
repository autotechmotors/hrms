@extends('layouts.app')
@section('title', __('Gate Pass'))
@section('content')
    <div class="gp-page">
        <div class="ph">
            <div>
                <h1>{{ __('Gate Pass') }}</h1>
                <p>{{ __(':count passes in your scope', ['count' => $passes->total()]) }}</p>
            </div>
            <div class="ac">
                @if($canManage)
                    <a class="btn" href="{{ route('gate-passes.settings') }}"><x-i name="set" :size="14" />{{ __('Rules') }}</a>
                @endif
                @if($canCreate)
                    <a class="btn pr" href="{{ route('gate-passes.create') }}"><x-i name="plus" :size="14" />{{ __('New Gate Pass') }}</a>
                @endif
            </div>
        </div>

        @include('operations.errors')

        @include('operations.gate-passes._board')
    </div>

    @include('operations.gate-passes._edit-modal', ['live' => true])
    @include('operations.gate-passes._approve-modal')

    <div class="modal fade" id="gateRejectModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" method="post" id="gateRejectForm" action="#" data-live="1">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">{{ __('Reject') }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body lv-modal-body">
                    <p class="lv-modal-help" id="gateRejectName"></p>
                    <label class="form-label">{{ __('Reason') }} *</label>
                    <textarea class="in w-100" name="decision_note" id="gateRejectNote" required minlength="3" maxlength="500" rows="3"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                    <button type="submit" class="btn pr">{{ __('Reject') }}</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="gateCancelModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" method="post" id="gateCancelForm" action="#" data-live="1">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">{{ __('Cancel Gate Pass') }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body lv-modal-body">
                    <p class="lv-modal-help" id="gateCancelName"></p>
                    <label class="form-label">{{ __('Reason') }}</label>
                    <textarea class="in w-100" name="decision_note" id="gateCancelNote" maxlength="500" rows="3"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Keep pass') }}</button>
                    <button type="submit" class="btn pr">{{ __('Cancel pass') }}</button>
                </div>
            </form>
        </div>
    </div>
@endsection

@push('scripts')
<script>
(function ($) {
    const rejectModal = document.getElementById('gateRejectModal');
    if (rejectModal) {
        rejectModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            document.getElementById('gateRejectForm').action = btn ? btn.getAttribute('data-action') : '#';
            document.getElementById('gateRejectName').textContent = btn ? (btn.getAttribute('data-name') || '') : '';
            document.getElementById('gateRejectNote').value = '';
        });
    }
    const cancelModal = document.getElementById('gateCancelModal');
    if (cancelModal) {
        cancelModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            document.getElementById('gateCancelForm').action = btn ? btn.getAttribute('data-action') : '#';
            document.getElementById('gateCancelName').textContent = btn ? (btn.getAttribute('data-name') || '') : '';
            document.getElementById('gateCancelNote').value = '';
        });
    }

    const phone = function () { return document.documentElement.dataset.shell !== 'land' && window.matchMedia('(max-width: 700px)').matches; };
    const bulkCutoffUrl = @json(route('gate-passes.bulk-cutoff'));
    const csrfToken = $('meta[name="csrf-token"]').attr('content') || '';
    let timer = null;
    let listRequest = null;
    let appendRequest = null;
    let mobileObserver = null;

    function activeCheckboxScope() {
        return phone() ? '#gpBlocksList .gp-pick-row:enabled' : '.gp-table .gp-pick-row:enabled';
    }

    function selectedGatePassIds() {
        const seen = new Set();
        document.querySelectorAll(activeCheckboxScope()).forEach(function (box) {
            if (box.checked && box.value) seen.add(box.value);
        });
        return Array.from(seen);
    }

    function updateBulkUi() {
        const pickPage = document.getElementById('gpPickPage');
        const pickAll = document.getElementById('gpPickAll');
        const countEl = document.getElementById('gpBulkCount');
        const btnKeep = document.getElementById('gpBulkNoCutoff');
        const btnCut = document.getElementById('gpBulkCutoff');
        if (!countEl || !btnKeep || !btnCut) return;

        const board = document.getElementById('gpBoard');
        const total = parseInt(board ? (board.getAttribute('data-gp-total') || '0') : '0', 10) || 0;
        const boxes = Array.from(document.querySelectorAll(activeCheckboxScope()));
        const checkedBoxes = boxes.filter(function (b) { return b.checked; });
        const selectAllMode = !!(pickAll && pickAll.checked);

        if (pickPage) {
            pickPage.checked = boxes.length > 0 && checkedBoxes.length === boxes.length;
            pickPage.indeterminate = checkedBoxes.length > 0 && checkedBoxes.length < boxes.length;
        }

        const n = selectAllMode ? total : checkedBoxes.length;
        countEl.textContent = selectAllMode
            ? (@json(__('All matching')) + ' (' + total + ')')
            : (n + ' ' + @json(__('selected')));
        btnKeep.disabled = n === 0;
        btnCut.disabled = n === 0;
    }

    function bindDateRangePicker() {
        const rangeEl = document.getElementById('gpDateRange');
        const startEl = document.getElementById('gpStartsOn');
        const endEl = document.getElementById('gpEndsOn');
        if (!rangeEl || !startEl || !endEl || typeof window.flatpickr !== 'function') return;
        if (rangeEl._flatpickr) {
            rangeEl._flatpickr.destroy();
        }
        const defaults = [startEl.value, endEl.value].filter(Boolean);
        window.flatpickr(rangeEl, {
            mode: 'range',
            dateFormat: 'Y-m-d',
            altInput: true,
            altFormat: 'd M Y',
            onReady: function (_, __, picker) {
                picker.altInput.setAttribute('aria-label', rangeEl.getAttribute('aria-label'));
            },
            defaultDate: defaults,
            locale: { rangeSeparator: ' – ' },
            allowInput: false,
            disableMobile: true,
            showMonths: window.innerWidth >= 900 ? 2 : 1,
            onChange: function (selectedDates) {
                if (selectedDates.length !== 2) return;
                startEl.value = window.flatpickr.formatDate(selectedDates[0], 'Y-m-d');
                endEl.value = window.flatpickr.formatDate(selectedDates[1], 'Y-m-d');
                if (!phone()) {
                    refreshBoard();
                }
            },
            onClose: function (selectedDates, _str, instance) {
                if (selectedDates.length === 1) {
                    const one = window.flatpickr.formatDate(selectedDates[0], 'Y-m-d');
                    startEl.value = one;
                    endEl.value = one;
                    instance.setDate([selectedDates[0], selectedDates[0]], true);
                } else if (selectedDates.length === 0 && startEl.value && endEl.value) {
                    instance.setDate([startEl.value, endEl.value], false);
                }
            }
        });
    }

    function setBoardLoading(on) {
        const board = document.getElementById('gpBoard');
        if (!board) return;
        board.classList.toggle('is-loading', on);
        let overlay = board.querySelector('.sg-scoped-loader');
        if (on) {
            if (!overlay) {
                overlay = document.createElement('div');
                overlay.className = 'sg-scoped-loader';
                overlay.innerHTML = '<div class="sg-spinner" aria-hidden="true"></div><span>' + @json(__('Loading gate passes...')) + '</span>';
                board.appendChild(overlay);
            }
        } else if (overlay) {
            overlay.remove();
        }
    }

    function setupMobileInfiniteScroll() {
        if (mobileObserver) {
            mobileObserver.disconnect();
            mobileObserver = null;
        }
        const loader = document.getElementById('gpMobileLoader');
        if (!loader || !phone() || loader.getAttribute('data-has-more') !== '1') return;

        if (!('IntersectionObserver' in window)) {
            loader.innerHTML = '<button type="button" class="btn">' + @json(__('Load more')) + '</button>';
            return;
        }
        mobileObserver = new IntersectionObserver(function (entries) {
            if (entries.some(function (entry) { return entry.isIntersecting; })) {
                loadMoreMobile();
            }
        }, { rootMargin: '160px' });
        mobileObserver.observe(loader);
    }

    function loadMoreMobile() {
        const loader = document.getElementById('gpMobileLoader');
        const list = document.getElementById('gpBlocksList');
        if (!loader || !list || !phone() || loader.getAttribute('data-has-more') !== '1' || appendRequest) return;
        const nextPage = loader.getAttribute('data-next-page');
        if (!nextPage) return;

        // Append the displayed result set, even if the filter sheet has unsaved changes.
        const url = new URL(window.location.href);
        url.searchParams.set('page', nextPage);
        url.searchParams.set('append', '1');
        loader.classList.add('is-fetching');
        appendRequest = $.ajax({
            url: url.toString(),
            dataType: 'json',
            headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
        }).done(function (res) {
            if (!phone() || !loader.isConnected) return;
            if (res && res.html) {
                list.insertAdjacentHTML('beforeend', res.html);
            }
            const hasMore = !!(res && res.has_more);
            const next = hasMore ? String((res.page || parseInt(nextPage, 10)) + 1) : '';
            loader.setAttribute('data-has-more', hasMore ? '1' : '0');
            loader.setAttribute('data-next-page', next);
            const loadedCards = list.querySelectorAll('.gp-card').length;
            const total = res && typeof res.total === 'number' ? res.total : loadedCards;
            if (hasMore) {
                loader.innerHTML = '<span class="gp-spinner" aria-hidden="true"></span><span>' + @json(__('Scroll to load more')) + ' (' + loadedCards + ' / ' + total + ')</span>';
            } else {
                loader.innerHTML = '<span>' + @json(__('Showing all')) + ' ' + total + ' ' + @json(__('passes')) + '</span>';
            }
            const pickAll = document.getElementById('gpPickAll');
            if (pickAll && pickAll.checked) {
                list.querySelectorAll('.gp-pick-row:enabled').forEach(function (box) { box.checked = true; });
            }
            updateBulkUi();
            if (hasMore) setupMobileInfiniteScroll();
        }).fail(function (xhr) {
            if (xhr.statusText === 'abort') return;
            loader.innerHTML = '<button type="button" class="btn">' + @json(__('Retry')) + '</button>';
        }).always(function () {
            loader.classList.remove('is-fetching');
            appendRequest = null;
        });
    }

    function boardUrl(extra) {
        const form = document.getElementById('gatePassFilters');
        const url = new URL(form ? form.action : window.location.href, window.location.origin);
        if (form) {
            const data = new FormData(form);
            data.forEach(function (value, key) {
                if (value !== '') url.searchParams.set(key, String(value));
                else url.searchParams.delete(key);
            });
        }
        if (extra) {
            Object.keys(extra).forEach(function (key) {
                if (extra[key] === null || extra[key] === '') url.searchParams.delete(key);
                else url.searchParams.set(key, extra[key]);
            });
        }
        url.searchParams.set('partial', '1');
        return url;
    }

    function refreshBoard(extra) {
        const host = document.getElementById('gpBoard');
        if (!host) return;
        clearTimeout(timer);
        if (mobileObserver) mobileObserver.disconnect();
        if (listRequest) listRequest.abort();
        if (appendRequest) {
            appendRequest.abort();
            appendRequest = null;
        }
        const url = extra && extra.href ? new URL(extra.href, window.location.origin) : boardUrl(extra);
        url.searchParams.set('partial', '1');
        setBoardLoading(true);
        listRequest = $.ajax({
            url: url.toString(),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).done(function (html) {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const next = doc.getElementById('gpBoard') || doc.querySelector('#gpBoard');
            const parsed = next || $(html).filter('#gpBoard')[0] || $(html).find('#gpBoard')[0];
            if (!parsed) {
                setBoardLoading(false);
                return;
            }
            setSheet(false);
            const range = document.getElementById('gpDateRange');
            if (range && range._flatpickr) range._flatpickr.destroy();
            // The mobile sheet lives outside the board while the phone layout is active.
            $('#elFilterSheet, #elFilterBg').remove();
            host.replaceWith(document.importNode(parsed, true));
            const clean = new URL(url.toString());
            clean.searchParams.delete('partial');
            clean.searchParams.delete('append');
            history.replaceState({}, '', clean.pathname + clean.search);
            const count = document.querySelector('.gp-page .ph p');
            const meta = document.querySelector('#gpBoard .lv-meta');
            if (count && meta) count.textContent = meta.textContent.replace(/\s+pass(es)?$/, '') + ' passes in your scope';
            if (window.HRMS && window.HRMS.initSelect2) window.HRMS.initSelect2(document.getElementById('gpBoard'));
            bindDateRangePicker();
            placeSheet();
            updateBulkUi();
            setupMobileInfiniteScroll();
        }).fail(function (xhr) {
            setBoardLoading(false);
            if (xhr.statusText === 'abort') return;
            setupMobileInfiniteScroll();
            if (window.toast) window.toast('Could not load Gate Passes.', 'er');
        });
    }

    window.gpRefreshBoard = refreshBoard;

    $(document).on('click', '#gpMobileLoader button', loadMoreMobile);
    $(document).on('change', '.gp-pgn-desktop [data-page-size]', function () {
        refreshBoard({ per_page: this.value });
    });

    $(document).on('click', '[data-gp-scope-btn]', function () {
        const nextScope = this.getAttribute('data-gp-scope-btn');
        const input = document.getElementById('gpScopeInput');
        if (!input || !nextScope || input.value === nextScope) return;
        input.value = nextScope;
        refreshBoard();
    });

    $(document).on('submit', '#gatePassFilters', function (event) {
        event.preventDefault();
        refreshBoard();
        setSheet(false);
    });
    $(document).on('change', '#gatePassFilters [data-filter]', function () {
        if (phone()) return;
        refreshBoard();
    });
    $(document).on('input', '#gatePassFilters input[name="q"]', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { refreshBoard(); }, 350);
    });
    $(document).on('click', '[data-gp-filter]', function (event) {
        event.preventDefault();
        setSheet(false);
        refreshBoard({ href: this.href });
    });

    $(document).on('change', '#gpPickPage', function () {
        const on = this.checked;
        if (!on) {
            const pickAll = document.getElementById('gpPickAll');
            if (pickAll) pickAll.checked = false;
        }
        document.querySelectorAll('.gp-pick-row:enabled').forEach(function (box) { box.checked = on; });
        updateBulkUi();
    });

    $(document).on('change', '#gpPickAll', function () {
        const on = this.checked;
        document.querySelectorAll('.gp-pick-row:enabled').forEach(function (box) { box.checked = on; });
        updateBulkUi();
    });

    $(document).on('change', '.gp-pick-row', function () {
        const id = this.value;
        const on = this.checked;
        document.querySelectorAll('.gp-pick-row[value="' + id + '"]:enabled').forEach(function (box) { box.checked = on; });
        if (!on) {
            const pickAll = document.getElementById('gpPickAll');
            if (pickAll) pickAll.checked = false;
        }
        updateBulkUi();
    });

    $(document).on('click', '[data-bulk-cutoff]', function () {
        const btn = this;
        const noCutoff = btn.getAttribute('data-bulk-cutoff') === '1';
        const pickAll = document.getElementById('gpPickAll');
        const selectAll = !!(pickAll && pickAll.checked);
        const ids = selectedGatePassIds();
        if (!selectAll && !ids.length) return;

        const board = document.getElementById('gpBoard');
        const total = parseInt(board ? (board.getAttribute('data-gp-total') || '0') : '0', 10) || 0;
        const countText = selectAll ? (total + ' matching passes') : (ids.length + ' selected ' + (ids.length === 1 ? 'pass' : 'passes'));
        const actionLabel = noCutoff ? @json(__('Set No cutoff')) : @json(__('Set Cutoff'));
        const msg = noCutoff
            ? ('Mark ' + countText + ' as No cutoff (working hours kept)?')
            : ('Mark ' + countText + ' as Cutoff (time outside break cut)?');

        window.askConfirm(msg, { label: actionLabel }).then(function (ok) {
            if (!ok) return;
            const form = document.getElementById('gatePassFilters');
            const payload = { _token: csrfToken, no_cutoff: noCutoff ? 1 : 0, select_all: selectAll ? 1 : 0 };
            if (selectAll && form) {
                new FormData(form).forEach(function (value, key) {
                    if (value !== '') payload[key] = String(value);
                });
            } else {
                payload.ids = ids;
            }
            setBoardLoading(true);
            $.ajax({
                url: bulkCutoffUrl,
                method: 'POST',
                data: payload,
                dataType: 'json',
                headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
            }).done(function (res) {
                if (window.toast && res.message) window.toast(res.message, 'ok');
                refreshBoard();
            }).fail(function (xhr) {
                setBoardLoading(false);
                const err = (xhr.responseJSON && xhr.responseJSON.message) || @json(__('Could not update cutoff.'));
                if (window.toast) window.toast(err, 'er');
            });
        });
    });

    function placeSheet() {
        const sheet = document.getElementById('elFilterSheet');
        const sheetBg = document.getElementById('elFilterBg');
        const form = document.getElementById('gatePassFilters');
        const sheetAnchor = form ? form.querySelector('.sp') : null;
        if (!sheet || !sheetBg || !form) return;
        if (phone()) {
            document.body.appendChild(sheetBg);
            document.body.appendChild(sheet);
        } else if (sheetAnchor && sheet.parentNode !== form) {
            sheet.classList.remove('open');
            sheetBg.classList.remove('open');
            document.body.classList.remove('gp-sheet-open');
            $('#elFilterOpen').attr('aria-expanded', 'false');
            form.insertBefore(sheet, sheetAnchor);
            form.insertBefore(sheetBg, sheetAnchor);
        }
    }

    function setSheet(open) {
        const sheet = document.getElementById('elFilterSheet');
        const sheetBg = document.getElementById('elFilterBg');
        if (!sheet) return;
        placeSheet();
        sheet.classList.toggle('open', open);
        if (sheetBg) sheetBg.classList.toggle('open', open);
        document.body.classList.toggle('gp-sheet-open', open);
        $('#elFilterOpen').attr('aria-expanded', open ? 'true' : 'false');
    }

    bindDateRangePicker();
    placeSheet();
    updateBulkUi();
    setupMobileInfiniteScroll();
    $(document).on('click', '#elFilterOpen', function () { setSheet(true); });
    $(document).on('click', '#elFilterClose, #elFilterBg', function () { setSheet(false); });
    window.addEventListener('resize', function () {
        placeSheet();
        if (!phone() && appendRequest) appendRequest.abort();
        setupMobileInfiniteScroll();
    });
})(jQuery);
</script>
@endpush
