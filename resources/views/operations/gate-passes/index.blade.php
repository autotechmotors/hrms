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

    const phone = function () { return window.hrmsPhoneUi ? window.hrmsPhoneUi() : window.matchMedia('(max-width: 700px)').matches; };
    let timer = null;
    let listRequest = null;

    function boardUrl(extra) {
        const form = document.getElementById('gatePassFilters');
        const url = new URL(form ? form.action : window.location.href, window.location.origin);
        if (form) {
            const data = new FormData(form);
            data.forEach(function (value, key) {
                if (value !== '') url.searchParams.set(key, value);
                else url.searchParams.delete(key);
            });
            if (!form.querySelector('[name="today"]')?.checked) url.searchParams.delete('today');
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
        if (listRequest) listRequest.abort();
        const url = extra && extra.href ? new URL(extra.href, window.location.origin) : boardUrl(extra);
        url.searchParams.set('partial', '1');
        listRequest = $.ajax({
            url: url.toString(),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).done(function (html) {
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const next = doc.getElementById('gpBoard') || doc.querySelector('#gpBoard');
            const parsed = next || $(html).filter('#gpBoard')[0] || $(html).find('#gpBoard')[0];
            if (parsed) host.replaceWith(document.importNode(parsed, true));
            const clean = new URL(url.toString());
            clean.searchParams.delete('partial');
            history.replaceState({}, '', clean.pathname + clean.search);
            const count = document.querySelector('.gp-page .ph p');
            const meta = document.querySelector('#gpBoard .lv-meta');
            if (count && meta) count.textContent = meta.textContent.replace(/\s+pass(es)?$/, '') + ' passes in your scope';
            if (window.HRMS && window.HRMS.initSelect2) window.HRMS.initSelect2(document.getElementById('gpBoard'));
            placeSheet();
        }).fail(function (xhr) {
            if (xhr.statusText === 'abort') return;
            if (window.toast) window.toast('Could not load Gate Passes.', 'er');
        });
    }

    window.gpRefreshBoard = refreshBoard;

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
        refreshBoard({ href: this.href });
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
        } else if (sheetAnchor && sheet.nextElementSibling !== sheetAnchor) {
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

    placeSheet();
    $(document).on('click', '#elFilterOpen', function () { setSheet(true); });
    $(document).on('click', '#elFilterClose, #elFilterBg', function () { setSheet(false); });
    window.addEventListener('resize', placeSheet);
})(jQuery);
</script>
@endpush
