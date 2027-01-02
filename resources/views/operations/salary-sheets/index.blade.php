@extends('layouts.app')
@section('title', __('Salary sheets'))
@section('content')
    <div class="ph">
        <div>
            <div class="sg-title">
                <h1>{{ __('Salary sheets') }}</h1>
                @unless($selfOnly ?? false)
                    @include('operations.salary-sheets._help', ['id' => 'sgHelp'])
                @endunless
            </div>
            <p>{{ ($selfOnly ?? false) ? __('Your approved date-range salary records. View earned pay, cutoff, overtime, attendance, advance deductions, and download PDF.') : __('Generate monthly or date-range salary sheets for both Hours-based and Piece-based employees together, track attendance, and export approved bank payout sheets.') }}</p>
        </div>
    </div>

    @include('operations.errors')

    @if($canGenerate)
        @php
            $startVal = $starts;
            $endVal = $ends;
            $deptOldRaw = old('department_ids', old('department_id') ? [old('department_id')] : $selectedValues);
            $deptOldList = collect(is_array($deptOldRaw) ? $deptOldRaw : [$deptOldRaw])
                ->map(fn ($v) => strtolower(trim((string) $v)))
                ->filter()
                ->values()
                ->all();
            $deptIsAll = in_array('all', $deptOldList, true)
                || ($departments->count() > 1 && count($deptOldList) === $departments->count());
        @endphp
        <section class="card sg-card sg-generate-card">
            <header>
                <div>
                    <h3>{{ __('Generate a sheet') }}</h3>
                    <p>Choose a start and end date range, select one, multiple, or all departments, and generate salary or attendance lists.</p>
                </div>
            </header>
            <form class="sg-form" id="sgGenerateForm" method="post" action="{{ route('salary-sheets.store') }}">
                @csrf
                <input type="hidden" name="starts_on" id="sgStartsOn" value="{{ $startVal }}">
                <input type="hidden" name="ends_on" id="sgEndsOn" value="{{ $endVal }}">
                <div class="sg-filters">
                    <div class="sg-field sg-range-field">
                        <label for="sgDateRange">{{ __('Date range') }}</label>
                        <input
                            class="in sg-range-input"
                            type="text"
                            id="sgDateRange"
                            value="{{ $startVal }} – {{ $endVal }}"
                            placeholder="{{ __('Select start – end date') }}"
                            autocomplete="off"
                            readonly
                        >
                    </div>
                    <div class="sg-field sg-dept-field">
                        <div class="sg-dept-head">
                            <label for="sgDept">{{ __('Department') }}</label>
                            <div class="sg-dept-quick">
                                <button type="button" class="sg-qbtn" id="sgDeptAllBtn">{{ __('Select all') }}</button>
                                <button type="button" class="sg-qbtn is-muted" id="sgDeptClearBtn">{{ __('Clear') }}</button>
                            </div>
                        </div>
                        <select
                            class="in"
                            name="department_ids[]"
                            id="sgDept"
                            multiple
                            data-search
                            data-placeholder="{{ __('Select one, multiple, or All Departments') }}"
                            required
                        >
                            @if($departments->count() > 1)
                                <option value="all" @selected($deptIsAll)>{{ __('All Departments') }} ({{ $departments->count() }})</option>
                            @endif
                            @foreach($departments as $department)
                                <option value="{{ $department->id }}" @selected(! $deptIsAll && in_array((string) $department->id, $deptOldList, true))>{{ $department->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="sg-actions">
                        @if($canDecide ?? false)
                            <button class="btn pr" id="sgConfirmApproveBtn" type="button">
                                <x-i name="check" :size="15" /> {{ __('Confirm & Approve') }}
                            </button>
                        @else
                            <span class="sg-draft-mode-pill" title="{{ __('You can review, import piece pay, and save deduction drafts. Confirm & Approve requires approval permission.') }}">
                                <x-i name="pen" :size="13" /> {{ __('Draft & Review access') }}
                            </span>
                        @endif
                    </div>
                </div>
                <div class="sg-alert-inline" id="sgClientError" role="alert" hidden></div>
                @if($errors->has('overlap'))
                    <div class="sg-alert-inline" id="sgOverlap" data-message="{{ $errors->first('overlap') }}" role="alert">{{ $errors->first('overlap') }}</div>
                    <input type="hidden" name="overlap_ok" id="sgOverlapOk" value="{{ old('overlap_ok') }}">
                @endif
                <div class="sg-people-wrap" id="sgPeople">
                    @include('operations.salary-sheets._people')
                </div>
            </form>
        </section>
    @endif

    <section class="card sg-card">
        <header class="sg-hist-head">
            <div>
                @if($selfOnly ?? false)
                    <h3>{{ __('My salary sheets') }}</h3>
                    <p>{{ __('Approved salary cycles only. Attendance counts, cutoff, overtime, and advance deductions are view only — download your PDF copy anytime.') }}</p>
                @else
                    <h3>{{ __('Monthly Approved Payroll') }}</h3>
                    <p>{{ __('Approved month-wise summary up to today. Click View to filter by department & employee or export Kotak & Payout Excel.') }}</p>
                @endif
            </div>
            <div class="sg-hist-tools">
                <label class="sg-search">
                    <span>Search</span>
                    <input class="in" id="sgQ" type="search" placeholder="{{ ($selfOnly ?? false) ? __('Month or date (e.g. 2026-12)') : __('Month, name or code') }}" value="{{ request('q') }}">
                </label>
            </div>
        </header>
        <div id="sgHistory">
            @if($selfOnly ?? false)
                @include('operations.salary-sheets._history')
            @else
                @include('operations.salary-sheets._monthly')
            @endif
        </div>
    </section>
    @include('operations.salary-sheets._reject')
    @unless($selfOnly ?? false)
        @include('operations.salary-sheets._month-modal')
    @endunless
@endsection

@push('scripts')
<script>
(function ($) {
    var historyUrl = @json(route('salary-sheets.index'));
    var peopleUrl = @json(route('salary-sheets.people'));
    var draftUrl = @json(route('salary-sheets.draft'));
    var confirmUrl = @json(route('salary-sheets.confirm'));
    var maxPayDate = @json($maxDate ?? now()->toDateString());
    var monthOptionsBaseUrl = @json(url('salary-sheets/months'));
    var current = null;
    var peopleReq = null;
    function sheetPeriod() {
        return $('#sgStartsOn').val() + '/' + $('#sgEndsOn').val();
    }
    var renderedPeriod = sheetPeriod();
    var activeMonth = null;
    var monthOptReq = null;
    var monthRecReq = null;
    var lastSubmitKind = 'generate';
    var currentHistoryPage = Number(@json((int) request('page', 1))) || 1;
    var scrollStorageKey = 'hrms_sg_moment_v1';

    function indexBasePath() {
        try {
            return new URL(historyUrl, window.location.origin).pathname;
        } catch (e) {
            return '/salary-sheets';
        }
    }

    function buildCurrentStateUrl(pageOverride) {
        var params = new URLSearchParams();
        var startsEl = document.getElementById('sgStartsOn');
        var endsEl = document.getElementById('sgEndsOn');
        var deptSel = document.getElementById('sgDept');

        if (startsEl && startsEl.value) params.set('starts_on', startsEl.value);
        if (endsEl && endsEl.value) params.set('ends_on', endsEl.value);
        if (deptSel) {
            var deptVals = ($('#sgDept').val() || []).map(String).filter(Boolean);
            if (deptVals.length) {
                deptVals.forEach(function (val) { params.append('department_ids[]', val); });
            } else {
                params.set('depts_empty', '1');
            }
        }
        if (activeTypeFilter && activeTypeFilter !== 'all') {
            params.set('type', activeTypeFilter);
        }
        var findVal = $.trim($('#sgFind').val() || '');
        if (findVal !== '') {
            params.set('find', findVal);
        }
        var qVal = $.trim($('#sgQ').val() || '');
        if (qVal !== '') {
            params.set('q', qVal);
        }
        var pageNum = Number(pageOverride !== undefined ? pageOverride : currentHistoryPage) || 1;
        if (pageNum > 1) {
            params.set('page', String(pageNum));
        }
        var qs = params.toString();
        return indexBasePath() + (qs ? ('?' + qs) : '');
    }

    function syncBrowserUrl(pageOverride) {
        if (pageOverride !== undefined) {
            currentHistoryPage = Number(pageOverride) || 1;
        }
        if (window.history && window.history.replaceState) {
            window.history.replaceState({}, '', buildCurrentStateUrl(currentHistoryPage));
        }
    }

    function saveScrollMoment() {
        try {
            var box = document.querySelector('.sg-people-scroll');
            var payload = {
                url: buildCurrentStateUrl(currentHistoryPage),
                winY: window.scrollY || window.pageYOffset || 0,
                tblY: box ? box.scrollTop : 0,
                ts: Date.now()
            };
            window.sessionStorage.setItem(scrollStorageKey, JSON.stringify(payload));
        } catch (e) {}
    }

    function restoreScrollMoment() {
        try {
            var raw = window.sessionStorage.getItem(scrollStorageKey);
            if (!raw) return;
            var saved = JSON.parse(raw);
            if (!saved || (Date.now() - (saved.ts || 0)) > 1800000) {
                window.sessionStorage.removeItem(scrollStorageKey);
                return;
            }
            window.sessionStorage.removeItem(scrollStorageKey);
            window.requestAnimationFrame(function () {
                var box = document.querySelector('.sg-people-scroll');
                if (box && typeof saved.tblY === 'number' && saved.tblY > 0) {
                    box.scrollTop = saved.tblY;
                }
                if (typeof saved.winY === 'number' && saved.winY > 0) {
                    window.scrollTo(0, saved.winY);
                }
            });
        } catch (e) {}
    }

    function setScopedLoader($box, loading, label) {
        if (!$box || !$box.length) return;
        $box.toggleClass('is-loading', !!loading);
        var overlay = $box.children('.sg-scoped-loader');
        if (loading) {
            if (!overlay.length) {
                overlay = $('<div class="sg-scoped-loader" aria-live="polite"><div class="sg-spinner"></div><span class="sg-loader-txt"></span></div>');
                $box.append(overlay);
            }
            overlay.find('.sg-loader-txt').text(label || @json(__('Loading...')));
        } else {
            overlay.remove();
        }
    }

    function loadHistory(page) {
        currentHistoryPage = Number(page) || 1;
        syncBrowserUrl(currentHistoryPage);
        if (current && current.readyState !== 4) {
            current.abort();
        }
        var $historyBox = $('#sgHistory');
        setScopedLoader($historyBox, true, @json(__('Loading payroll records...')));
        var req = $.ajax({
            url: historyUrl,
            data: { partial: 1, q: $('#sgQ').val(), status: $('#sgStatus').val(), page: currentHistoryPage },
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        current = req;
        req.done(function (html) {
            if (req !== current) return;
            $historyBox.html(html);
            setScopedLoader($historyBox, false);
        }).fail(function (_xhr, status) {
            if (status === 'abort') return;
            setScopedLoader($historyBox, false);
        });
    }

    function snapshotPieceDrafts() {
        var drafts = {};
        $('#sgPeople .sg-pick-row').each(function () {
            var row = $(this);
            var id = row.attr('data-employee-id');
            if (!id) return;
            var check = row.find('.sg-pick');
            var deduct = row.find('.sg-deduct-in');
            drafts[id] = {
                checked: check.length ? check.prop('checked') : null,
                amount: row.find('.sg-piece-amount').val(),
                deduction: deduct.length ? deduct.val() : null,
                deductDirty: deduct.length ? deduct.attr('data-deduct-dirty') === '1' : false,
                prevPending: parseFloat(row.attr('data-total-pending') || '0') || 0
            };
        });
        return drafts;
    }

    function restorePieceDrafts(drafts) {
        if (!drafts) return;
        $('#sgPeople .sg-pick-row').each(function () {
            var row = $(this);
            var id = row.attr('data-employee-id');
            var saved = id ? drafts[id] : null;
            if (!saved) return;
            if (saved.amount !== undefined && saved.amount !== '') {
                row.find('.sg-piece-amount').val(saved.amount);
            }
            var pick = row.find('.sg-pick');
            if (pick.length && row.attr('data-approved-overlap') !== '1') {
                if (row.attr('data-kind') === 'piece') {
                    var amtVal = parseFloat(row.find('.sg-piece-amount').val() || '0');
                    var rentPay = rowRent(row);
                    var enablePiece = (!isNaN(amtVal) && amtVal > 0) || rentPay > 0;
                    pick.prop('disabled', !enablePiece).prop('checked', enablePiece ? !!saved.checked : false);
                } else if (saved.checked !== null && !pick.prop('disabled')) {
                    pick.prop('checked', !!saved.checked);
                }
            }
            if (saved.deductDirty && saved.deduction !== null && saved.deduction !== undefined && saved.deduction !== '') {
                var deductEl = row.find('.sg-deduct-in');
                if (deductEl.length) {
                    var maxPending = parseFloat(row.attr('data-total-pending') || '0') || 0;
                    var val = parseFloat(saved.deduction);
                    if (!isNaN(val)) {
                        var delta = Math.max(0, maxPending - (saved.prevPending || 0));
                        deductEl.val(Math.min(Math.max(0, val + delta), maxPending).toFixed(2)).attr('data-deduct-dirty', '1');
                    }
                }
            }
            recalcRow(row);
        });
    }

    var activeTypeFilter = @json($typeFilter ?? 'all');

    function applyPeopleFilter() {
        var q = String($('#sgFind').val() || '').toLowerCase();
        $('#sgTypeFilter .sg-tf-btn').each(function () {
            $(this).toggleClass('is-active', $(this).attr('data-type-filter') === activeTypeFilter);
        });
        var rows = document.querySelectorAll('#sgPeople tbody tr.sg-pick-row');
        for (var i = 0; i < rows.length; i++) {
            var row = rows[i];
            var kind = row.getAttribute('data-kind') || '';
            var typeOk = activeTypeFilter === 'all' || kind === activeTypeFilter;
            var hay = row.getAttribute('data-label') || row.textContent || '';
            var textOk = q === '' || hay.toLowerCase().indexOf(q) !== -1;
            row.hidden = !(typeOk && textOk);
        }
        paintCount();
    }

    function daysBetween(a, b) {
        if (!a || !b) return 0;
        var da = new Date(a + 'T00:00:00');
        var db = new Date(b + 'T00:00:00');
        return Math.round((db - da) / 86400000);
    }

    var prevDeptValues = ($('#sgDept').val() || []).slice();
    var syncingDept = false;

    function loadPeople(preserveDrafts) {
        syncBrowserUrl();
        var deptIds = $('#sgDept').val() || [];
        var starts = $('#sgStartsOn').val();
        var ends = $('#sgEndsOn').val();
        if (!deptIds.length) {
            if (peopleReq && peopleReq.readyState !== 4) {
                peopleReq.abort();
            }
            setScopedLoader($('#sgPeople'), false);
            $('#sgPeople').html('<p class="sg-empty">' + @json(__('Select one, multiple, or All Departments above.')) + '</p>');
            paintCount();
            paintPieceTotal();
            return;
        }
        if (starts && ends && daysBetween(starts, ends) > 30) {
            showClientError('Choose 31 days or fewer. One sheet covers up to 31 days.');
            return;
        }
        var period = sheetPeriod();
        var find = $.trim($('#sgFind').val() || '');
        var drafts = preserveDrafts && renderedPeriod === period ? snapshotPieceDrafts() : null;
        if (renderedPeriod !== period) {
            $('#sgPeople').empty();
            paintCount();
            paintPieceTotal();
        }
        if (peopleReq && peopleReq.readyState !== 4) {
            peopleReq.abort();
        }
        setScopedLoader($('#sgPeople'), true, @json(__('Calculating attendance, advances & pay...')));
        var req = $.get(peopleUrl, {
            department_ids: deptIds,
            starts_on: starts,
            ends_on: ends,
            type: activeTypeFilter,
            find: find
        });
        peopleReq = req;
        req.done(function (html) {
            if (req !== peopleReq) return;
            setScopedLoader($('#sgPeople'), false);
            $('#sgPeople').html(html);
            renderedPeriod = period;
            restorePieceDrafts(drafts);
            applyPeopleFilter();
            paintPieceTotal();
            restoreScrollMoment();
        }).fail(function (_xhr, status) {
            if (status === 'abort' || req !== peopleReq) return;
            setScopedLoader($('#sgPeople'), false);
            if (renderedPeriod !== period || !$('#sgPeople').children().length) {
                $('<button type="button" class="btn">').text('Could not load salaries. Retry')
                    .on('click', function () { loadPeople(false); }).appendTo($('#sgPeople').empty());
            }
        });
    }

    $('#sgDept').on('change', function () {
        if (syncingDept) return;
        var currentVals = ($('#sgDept').val() || []).map(String);
        var hadAll = prevDeptValues.indexOf('all') !== -1;
        var hasAll = currentVals.indexOf('all') !== -1;
        var normalized = currentVals;

        if (hasAll && !hadAll && currentVals.length > 1) {
            normalized = ['all'];
        } else if (hasAll && hadAll && currentVals.length > 1) {
            normalized = currentVals.filter(function (v) { return v !== 'all'; });
        }

        if (normalized.join(',') !== currentVals.join(',')) {
            syncingDept = true;
            $('#sgDept').val(normalized).trigger('change.select2');
            syncingDept = false;
        }
        prevDeptValues = normalized.slice();
        hideClientError();
        loadPeople(false);
    });

    $('#sgDeptAllBtn').on('click', function () {
        var allOpt = $('#sgDept option[value="all"]');
        var target = allOpt.length
            ? ['all']
            : $('#sgDept option').map(function () { return $(this).val(); }).get();
        $('#sgDept').val(target).trigger('change');
    });

    $('#sgDeptClearBtn').on('click', function () {
        $('#sgDept').val([]).trigger('change');
    });

    (function bindRangePicker() {
        var rangeEl = document.getElementById('sgDateRange');
        var startEl = document.getElementById('sgStartsOn');
        var endEl = document.getElementById('sgEndsOn');
        if (!rangeEl || !startEl || !endEl || typeof window.flatpickr !== 'function') return;

        window.flatpickr(rangeEl, {
            mode: 'range',
            dateFormat: 'Y-m-d',
            altInput: true,
            altFormat: 'd M Y',
            altInputClass: 'in sg-range-input',
            defaultDate: [startEl.value, endEl.value].filter(Boolean),
            maxDate: maxPayDate,
            locale: { rangeSeparator: ' – ' },
            allowInput: false,
            disableMobile: true,
            showMonths: window.innerWidth >= 900 ? 2 : 1,
            onChange: function (selectedDates, _str, instance) {
                if (selectedDates.length !== 2) return;
                var s = window.flatpickr.formatDate(selectedDates[0], 'Y-m-d');
                var e = window.flatpickr.formatDate(selectedDates[1], 'Y-m-d');
                if (maxPayDate && e > maxPayDate) {
                    e = maxPayDate;
                }
                if (daysBetween(s, e) > 30) {
                    instance.setDate([startEl.value, endEl.value], false);
                    showClientError('Choose 31 days or fewer. One sheet covers up to 31 days.');
                    return;
                }
                hideClientError();
                if (s === startEl.value && e === endEl.value) return;
                startEl.value = s;
                endEl.value = e;
                loadPeople(false);
            },
            onClose: function (selectedDates, _str, instance) {
                if (selectedDates.length === 1) {
                    instance.setDate([selectedDates[0], selectedDates[0]], true);
                } else if (selectedDates.length === 0 && startEl.value && endEl.value) {
                    instance.setDate([startEl.value, endEl.value], false);
                }
            }
        });
    })();

    function showClientError(msg) {
        var box = document.getElementById('sgClientError');
        if (!box) return;
        box.textContent = msg;
        box.hidden = false;
    }

    function hideClientError() {
        var box = document.getElementById('sgClientError');
        if (!box) return;
        box.hidden = true;
        box.textContent = '';
        $('#sgPeople .is-missing-pay').removeClass('is-missing-pay');
        $('#sgPeople .sg-piece-amount.is-invalid').removeClass('is-invalid');
    }

    function formatRupees(val) {
        return '₹' + Number(val || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function formatSignedRupees(val) {
        var rounded = Math.round((Number(val) || 0) * 100) / 100;
        if (Math.abs(rounded) < 0.005) rounded = 0;
        var negative = rounded < 0;
        return {
            negative: negative,
            text: (negative ? '-' : '+') + '₹' + Math.abs(rounded).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
        };
    }

    function rowRent(row) {
        return Math.max(0, Number(row.attr('data-rent-pay')) || 0);
    }

    // Update only the allowance and totals. Imported pay and edited deductions stay in place.
    var rentRequest = null;
    var rentTable = null;
    var rentVersion = '';
    function refreshRent() {
        const table = document.querySelector('#sgPeople table');
        const departments = $('#sgDept').val() || [];
        if (document.hidden || !table || !departments.length || rentRequest || renderedPeriod !== sheetPeriod()) return;
        if (peopleReq && peopleReq.readyState !== 4) return;
        if (rentTable !== table) {
            rentTable = table;
            rentVersion = '';
        }
        const period = sheetPeriod();
        rentRequest = $.getJSON(peopleUrl, {
            rent_only: 1, rent_version: rentVersion, department_ids: departments,
            starts_on: $('#sgStartsOn').val(), ends_on: $('#sgEndsOn').val()
        }).done(function (data) {
            if (!table.isConnected || period !== sheetPeriod() || !data.rows) return;
            rentVersion = data.version;
            $(table).find('.sg-pick-row').each(function () {
                if (this.dataset.approvedOverlap === '1') return;
                const item = data.rows[this.dataset.employeeId];
                const row = $(this);
                const amount = item ? Number(item.amount) : 0;
                if (!item && !rowRent(row)) return;
                row.attr('data-rent-pay', amount.toFixed(2)).attr('data-rent-pending', amount.toFixed(2));
                row.find('.sg-rent-cell').html(item ? item.html : '<span class="sg-muted-zero">₹0.00</span>');
                const piece = this.dataset.kind === 'piece';
                const eligible = amount > 0 || (piece ? Number(row.find('.sg-piece-amount').val()) > 0 : this.dataset.hasMonthly === '1');
                const box = row.find('.sg-pick');
                if (!eligible) box.prop('checked', false);
                box.prop('disabled', !eligible);
                if (this.dataset.kind === 'hours') {
                    this.dataset.ready = eligible ? '1' : '0';
                    row.toggleClass('sg-skip', !eligible);
                    if (eligible) row.removeAttr('title');
                }
            });
            paintCount();
            paintPieceTotal();
        }).always(function () { rentRequest = null; });
    }

    window.addEventListener('focus', refreshRent);
    document.addEventListener('visibilitychange', refreshRent);
    window.setInterval(refreshRent, 15000);

    function recalcRow(row) {
        var kind = row.attr('data-kind');
        var baseSalary = kind === 'piece'
            ? (parseFloat(row.find('.sg-piece-amount').val()) || 0)
            : (parseFloat(row.attr('data-base-salary') || '0') || 0);
        var otPay = parseFloat(row.attr('data-ot-pay') || '0') || 0;
        var rentPay = rowRent(row);
        var totalPending = parseFloat(row.attr('data-total-pending') || '0') || 0;
        var deductEl = row.find('.sg-deduct-in');
        var deduction = 0;

        if (deductEl.length) {
            var parsed = parseFloat(deductEl.val());
            if (!isNaN(parsed)) {
                deduction = Math.min(Math.max(0, parsed), totalPending);
            }
            var left = Math.max(0, Math.round((totalPending - deduction) * 100) / 100);
            row.find('.js-row-adv-left').text(formatRupees(left));
        }

        var net = Math.round((baseSalary + otPay + rentPay - deduction) * 100) / 100;
        var formatted = formatSignedRupees(net);
        row.find('.js-row-net')
            .text(formatted.text)
            .toggleClass('is-neg', formatted.negative)
            .toggleClass('is-pos', !formatted.negative);

        return { kind: kind, baseSalary: baseSalary, rentPay: rentPay, net: net, ready: row.attr('data-ready') === '1' };
    }

    function paintPieceTotal() {
        var pieceTotal = 0;
        var hoursTotal = 0;

        $('#sgPeople .sg-pick-row').each(function () {
            var row = $(this);
            var info = recalcRow(row);
            var checked = row.find('.sg-pick').prop('checked');
            if (!checked) return;

            if (info.kind === 'piece') {
                pieceTotal += info.net;
            } else if (info.kind === 'hours' && info.ready) {
                hoursTotal += info.net;
            }
        });

        $('#sgPieceTotal').text(formatRupees(pieceTotal));
        $('#sgHoursTotal').text(formatRupees(hoursTotal));
    }

    function paintCount() {
        var boxes = $('#sgPeople .sg-pick-row:not([hidden]) .sg-pick:enabled');
        var draftCount = selectedDraftRows().length;
        $('#sgDraftCount').text(draftCount ? '(' + draftCount + ')' : '');
        $('#sgBulkDraft').prop('disabled', !draftCount);
        var on = boxes.filter(':checked').length;
        $('#sgCount').text($('#sgPeople .sg-pick:enabled:checked').length + ' selected');
        var all = document.getElementById('sgAll');
        if (!all) return;
        all.checked = boxes.length > 0 && on === boxes.length;
        all.indeterminate = on > 0 && on < boxes.length;
    }

    $(document).on('change', '#sgAll', function () {
        var on = this.checked;
        $('#sgPeople .sg-pick').each(function () {
            var box = $(this);
            if (!on || this.closest('tr').hidden) {
                box.prop('checked', false);
                return;
            }
            if (box.prop('disabled')) {
                box.prop('checked', false);
                return;
            }
            if (box.data('kind') === 'piece') {
                var row = box.closest('.sg-pick-row');
                var amount = parseFloat(row.find('.sg-piece-amount').val());
                var rentPay = rowRent(row);
                box.prop('checked', (!isNaN(amount) && amount > 0) || rentPay > 0);
                return;
            }
            box.prop('checked', true);
        });
        paintCount();
        paintPieceTotal();
        hideClientError();
    });

    $(document).on('change', '#sgPeople .sg-pick', function () {
        paintCount();
        paintPieceTotal();
        if (!this.checked) {
            var row = $(this).closest('.sg-pick-row');
            row.removeClass('is-missing-pay').find('.sg-piece-amount').removeClass('is-invalid');
        }
    });

    $(document).on('input', '.sg-piece-amount', function () {
        var raw = $.trim(this.value || '');
        var val = parseFloat(raw);
        var row = $(this).closest('.sg-pick-row');
        var pick = row.find('.sg-pick');
        var rentPay = rowRent(row);
        var hasSalary = raw !== '' && !isNaN(val) && val > 0;
        var rentZeroAllowed = raw !== '' && !isNaN(val) && val === 0 && rentPay > 0;

        if (hasSalary || rentZeroAllowed) {
            $(this).removeClass('is-invalid');
            row.removeClass('is-missing-pay');
            pick.prop('disabled', false).prop('checked', true);
        } else {
            pick.prop('checked', false).prop('disabled', true);
        }
        paintCount();
        paintPieceTotal();
    });

    function collectConfirmPayload(reviewOk) {
        var data = {
            _token: $('meta[name="csrf-token"]').attr('content'),
            starts_on: $('#sgStartsOn').val(),
            ends_on: $('#sgEndsOn').val(),
            department_ids: $('#sgDept').val() || [],
            employee_ids: [],
            piece_amounts: {},
            advance_deductions: {},
            q: $('#sgQ').val() || ''
        };
        if (reviewOk) {
            data.review_ok = 1;
        }
        $('#sgPeople .sg-pick:checked').each(function () {
            var box = $(this);
            var id = box.val();
            var row = box.closest('.sg-pick-row');
            data.employee_ids.push(id);
            var pieceEl = row.find('.sg-piece-amount');
            if (pieceEl.length && pieceEl.val() !== '') {
                data.piece_amounts[id] = pieceEl.val();
            }
            var deductEl = row.find('.sg-deduct-in');
            if (deductEl.length && deductEl.val() !== '') {
                data.advance_deductions[id] = deductEl.val();
            }
        });
        return data;
    }

    function sendConfirmRequest(reviewOk) {
        var period = sheetPeriod();
        var btn = $('#sgConfirmApproveBtn');
        var prevHtml = btn.data('prev-html') || btn.html();
        btn.data('prev-html', prevHtml).prop('disabled', true).text(@json(__('Confirming...')));
        setScopedLoader($('#sgPeople'), true, @json(__('Confirming & approving payroll...')));

        $.ajax({
            url: confirmUrl,
            method: 'POST',
            dataType: 'json',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            data: collectConfirmPayload(reviewOk)
        }).done(function (res) {
            if (period !== sheetPeriod()) return;
            hideClientError();
            setScopedLoader($('#sgPeople'), false);
            if (res.people_html) {
                $('#sgPeople').html(res.people_html);
                applyPeopleFilter();
                paintPieceTotal();
            }
            if (res.monthly_html) {
                $('#sgHistory').html(res.monthly_html);
            }
            if (window.toast && res.message) {
                window.toast(res.message, 'ok');
            }
        }).fail(function (xhr) {
            if (period !== sheetPeriod()) return;
            setScopedLoader($('#sgPeople'), false);
            var payload = xhr.responseJSON || {};
            if (payload.review && !reviewOk) {
                window.askConfirm(payload.message, { label: @json(__('Confirm anyway')) }).then(function (ok) {
                    if (ok && period === sheetPeriod()) sendConfirmRequest(true);
                });
                return;
            }
            var msg = payload.message
                || (payload.errors && Object.values(payload.errors)[0] && Object.values(payload.errors)[0][0])
                || @json(__('Could not confirm payroll for these dates.'));
            showClientError(msg);
            if (window.toast) window.toast(msg, 'er');
        }).always(function () {
            btn.prop('disabled', false).html(prevHtml);
        });
    }

    $('#sgConfirmApproveBtn').on('click', function () {
        var deptIds = $('#sgDept').val() || [];
        if (!deptIds.length) {
            showClientError('Please select at least one department (or All Departments).');
            return;
        }
        var checked = $('#sgPeople .sg-pick:checked');
        if (checked.length === 0) {
            showClientError('Please select at least one eligible employee to confirm salary.');
            return;
        }
        var starts = $('#sgStartsOn').val();
        var ends = $('#sgEndsOn').val();
        if (starts && ends && daysBetween(starts, ends) > 30) {
            showClientError('Choose 31 days or fewer. One sheet covers up to 31 days.');
            return;
        }
        if (maxPayDate && ends && ends > maxPayDate) {
            showClientError('Future dates cannot be confirmed. Choose dates up to today.');
            return;
        }
        var missing = [];
        var firstInput = null;
        checked.filter('[data-kind="piece"]').each(function () {
            var row = $(this).closest('.sg-pick-row');
            var amountEl = row.find('.sg-piece-amount');
            var rawAmount = $.trim(amountEl.val() || '');
            var amountVal = parseFloat(rawAmount);
            var rentVal = rowRent(row);
            var invalid = rawAmount === '' || isNaN(amountVal) || amountVal < 0 || (amountVal === 0 && rentVal <= 0);
            if (invalid) {
                row.addClass('is-missing-pay');
                amountEl.addClass('is-invalid');
                missing.push(row.attr('data-label') || 'Employee');
                if (!firstInput) firstInput = amountEl[0];
            }
        });
        if (missing.length > 0) {
            showClientError('Please add salary first for selected piece-based employee(s): ' + missing.join(', ') + '.');
            if (firstInput) {
                firstInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                firstInput.focus();
            }
            return;
        }
        hideClientError();
        var askText = checked.length + ' selected ' + (checked.length === 1 ? 'employee' : 'employees')
            + ' (' + starts + ' – ' + ends + '). Confirm & approve salary directly and post advance deductions?';
        window.askConfirm(askText, { label: @json(__('Confirm & Approve')) }).then(function (ok) {
            if (!ok || sheetPeriod() !== starts + '/' + ends) return;
            sendConfirmRequest(false);
        });
    });

    $('#sgGenerateForm').on('submit', function (event) {
        var submitter = event.originalEvent && event.originalEvent.submitter ? event.originalEvent.submitter : null;
        var isAttendance = (submitter && submitter.id === 'sgAttendanceBtn') || (!submitter && lastSubmitKind === 'attendance');
        var deptIds = $('#sgDept').val() || [];
        if (!deptIds.length) {
            event.preventDefault();
            showClientError('Please select at least one department (or All Departments).');
            return;
        }
        var checked = $('#sgPeople .sg-pick:checked');
        if (checked.length === 0) {
            event.preventDefault();
            showClientError('Please select at least one employee.');
            return;
        }
        if (isAttendance) {
            hideClientError();
            return;
        }
        var starts = $('#sgStartsOn').val();
        var ends = $('#sgEndsOn').val();
        if (starts && ends && daysBetween(starts, ends) > 30) {
            event.preventDefault();
            showClientError('Choose 31 days or fewer. One sheet covers up to 31 days.');
            return;
        }
        var missing = [];
        var firstInput = null;
        checked.filter('[data-kind="piece"]').each(function () {
            var row = $(this).closest('.sg-pick-row');
            var amountEl = row.find('.sg-piece-amount');
            var rawAmount = $.trim(amountEl.val() || '');
            var amountVal = parseFloat(rawAmount);
            var rentVal = rowRent(row);
            var invalid = rawAmount === '' || isNaN(amountVal) || amountVal < 0 || (amountVal === 0 && rentVal <= 0);
            if (invalid) {
                row.addClass('is-missing-pay');
                amountEl.addClass('is-invalid');
                missing.push(row.attr('data-label') || 'Employee');
                if (!firstInput) firstInput = amountEl[0];
            }
        });
        if (missing.length > 0) {
            event.preventDefault();
            showClientError('Please add salary first for selected piece-based employee(s): ' + missing.join(', ') + '.');
            if (firstInput) {
                firstInput.scrollIntoView({ behavior: 'smooth', block: 'center' });
                firstInput.focus();
            }
            return;
        }
        var overlap = document.getElementById('sgOverlap');
        var overlapOk = document.getElementById('sgOverlapOk');
        if (overlap && overlapOk && overlapOk.value !== '1') {
            event.preventDefault();
            window.askConfirm(overlap.getAttribute('data-message') || overlap.textContent, { label: 'Generate anyway' }).then(function (ok) {
                if (!ok) return;
                overlapOk.value = '1';
                document.getElementById('sgGenerateForm').submit();
            });
        }
    });

    $(document).on('input', '.sg-deduct-in', function () {
        $(this).attr('data-deduct-dirty', '1');
        var row = $(this).closest('.sg-pick-row');
        var maxPending = parseFloat(row.attr('data-total-pending') || '0') || 0;
        var val = parseFloat(this.value);
        if (!isNaN(val) && val > maxPending) {
            this.value = maxPending.toFixed(2);
        }
        paintPieceTotal();
    });

    $(document).on('blur', '.sg-deduct-in', function () {
        var row = $(this).closest('.sg-pick-row');
        var maxPending = parseFloat(row.attr('data-total-pending') || '0') || 0;
        var val = parseFloat(this.value);
        if (isNaN(val) || val < 0) val = 0;
        val = Math.min(val, maxPending);
        this.value = val.toFixed(2);
        paintPieceTotal();
    });

    $(document).on('click', '.sg-preset-btn', function () {
        var row = $(this).closest('.sg-pick-row');
        var preset = parseFloat($(this).attr('data-deduct-preset') || '0') || 0;
        row.find('.sg-deduct-in').val(preset.toFixed(2)).trigger('input');
    });

    function renderDraftAuditTipHtml(label, editor, events) {
        var esc = function (s) { return $('<div/>').text(s || '').html(); };
        var money = function (n) { return '₹' + Number(n || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
        var html = '<b>' + esc(label) + ' · ' + esc(@json(__('Draft audit log'))) + '</b>';
        if (editor && editor.name) {
            html += '<small class="sg-tip-adv-meta">' + esc(@json(__('Latest save'))) + ': ' + esc(editor.name) + ' (' + esc(editor.code) + ') · ' + esc(editor.at) + '</small>';
        }
        (events || []).forEach(function (evt) {
            html += '<div class="sg-tip-adv-item"><div class="sg-tip-adv-top"><b>' + esc(evt.editor_name) + ' (' + esc(evt.editor_code) + ')</b><span class="sg-tip-tag is-range">' + esc(evt.edited_at_label) + '</span></div>';
            if (evt.new_deduction !== null && evt.new_deduction !== undefined) {
                html += '<div class="sg-tip-adv-nums"><span>' + esc(@json(__('Deduction'))) + ': ' + money(evt.old_deduction || 0) + ' → <b>' + money(evt.new_deduction) + '</b></span></div>';
            }
            if (evt.new_piece_amount !== null && evt.new_piece_amount !== undefined) {
                html += '<div class="sg-tip-adv-nums"><span>' + esc(@json(__('Piece pay'))) + ': <b>' + money(evt.new_piece_amount) + '</b></span></div>';
            }
            html += '</div>';
        });
        return html;
    }

    function selectedDraftRows() {
        return $('#sgPeople .sg-pick-row:not([hidden]) .sg-pick:enabled:checked')
            .closest('.sg-pick-row').filter(function () {
                return Array.from(this.querySelectorAll('.sg-mini-in:enabled')).some(function (input) {
                    return input.value !== '';
                });
            });
    }

    function markDraftSaved(row, result) {
        var cell = row.find('.sg-emp-cell');
        if (!cell.find('.sg-draft-tag').length) {
            $('<span class="sg-draft-tag"></span>').text(@json(__('Draft'))).appendTo(cell);
        }
        row.find('.sg-draft-info-btn').prop('hidden', false).find('.sg-draft-tipbox')
            .html(renderDraftAuditTipHtml(row.attr('data-label'), result.editor, result.events));
        if (result.advance_deduction != null) {
            row.find('.sg-deduct-in').val(Number(result.advance_deduction).toFixed(2)).removeAttr('data-deduct-dirty');
        }
    }

    $(document).on('click', '#sgBulkDraft', async function () {
        const button = this;
        const start = $('#sgStartsOn').val();
        const end = $('#sgEndsOn').val();
        if (!start || !end || end < start || daysBetween(start, end) > 30) {
            showClientError(@json(__('Choose a valid date range of up to 31 days.')));
            return;
        }
        const selected = selectedDraftRows().get();
        if (!selected.length || button.disabled) return;
        const rows = [];
        const byId = new Map();
        for (const row of selected) {
            const piece = row.querySelector('.sg-piece-amount:enabled');
            const deduction = row.querySelector('.sg-deduct-in:enabled');
            for (const input of [piece, deduction]) {
                if (input && !input.reportValidity()) return;
            }
            const id = row.dataset.employeeId;
            rows.push({
                employee_id: id,
                piece_amount: piece?.value || null,
                advance_deduction: deduction?.value || null
            });
            byId.set(id, row);
        }
        const message = 'Save ' + rows.length + (rows.length === 1 ? ' draft' : ' drafts') + ' for ' + start + ' – ' + end
            + '? Piece salaries and advance deductions will be saved without approving payroll.';
        if (!await window.askConfirm(message, { label: @json(__('Save drafts')) })) return;
        if (!button.isConnected || button.disabled) return;
        const people = document.getElementById('sgPeople');
        hideClientError();
        button.disabled = true;
        const form = people.closest('form');
        form.inert = true;
        setScopedLoader($(people), true, @json(__('Saving drafts...')));
        try {
            const response = await $.ajax({
                url: button.dataset.url,
                method: 'POST',
                contentType: 'application/json',
                dataType: 'json',
                headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') },
                data: JSON.stringify({ starts_on: start, ends_on: end, rows: rows })
            });
            response.drafts.forEach(function (result) {
                markDraftSaved($(byId.get(String(result.employee_id))), result);
            });
            paintPieceTotal();
            window.toast(response.message, 'ok');
        } catch (xhr) {
            showClientError(xhr.responseJSON?.message || @json(__('Could not save drafts.')));
        } finally {
            form.inert = false;
            if (button.isConnected) setScopedLoader($(people), false);
            paintCount();
        }
    });

    $(document).on('click', '.sg-save-draft-btn', function () {
        var btn = $(this);
        var row = btn.closest('.sg-pick-row');
        var empId = row.attr('data-employee-id');
        var label = row.attr('data-label') || 'Employee';
        var kind = row.attr('data-kind') || '';
        var starts = $('#sgStartsOn').val();
        var ends = $('#sgEndsOn').val();
        if (!empId || !starts || !ends || btn.prop('disabled')) return;

        var deductEl = row.find('.sg-deduct-in');
        var pieceEl = row.find('.sg-piece-amount');
        var deductVal = deductEl.length && deductEl.val() !== '' ? parseFloat(deductEl.val()) : null;
        var pieceVal = kind === 'piece' && pieceEl.length && pieceEl.val() !== '' ? parseFloat(pieceEl.val()) : null;

        var parts = [];
        if (kind === 'piece' && pieceVal !== null && !isNaN(pieceVal)) {
            parts.push('Piece salary: ' + formatRupees(pieceVal));
        }
        if (deductVal !== null && !isNaN(deductVal)) {
            parts.push('Advance deduction: ' + formatRupees(deductVal));
        }
        if (!parts.length) {
            window.toast(@json(__('Enter an amount to save as a draft.')), 'wn');
            return;
        }

        var askMsg = 'Save draft for ' + label + ' (' + starts + ' – ' + ends + ')? ' + parts.join(' · ') + '.';
        window.askConfirm(askMsg, { label: @json(__('Save draft')) }).then(function (ok) {
            if (!ok) return;
            var prevHtml = btn.html();
            btn.prop('disabled', true).addClass('is-saving');

            $.ajax({
                url: btn.attr('data-url') || draftUrl,
                method: 'POST',
                dataType: 'json',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                data: {
                    _token: $('meta[name="csrf-token"]').attr('content'),
                    employee_id: empId,
                    starts_on: starts,
                    ends_on: ends,
                    advance_deduction: deductVal !== null && !isNaN(deductVal) ? deductVal.toFixed(2) : null,
                    piece_amount: pieceVal !== null && !isNaN(pieceVal) ? pieceVal.toFixed(2) : null
                }
            }).done(function (res) {
                markDraftSaved(row, res);
                paintPieceTotal();
                if (window.toast && res.message) {
                    window.toast(res.message, 'ok');
                }
            }).fail(function (xhr) {
                var msg = (xhr.responseJSON && xhr.responseJSON.message) || @json(__('Could not save draft.'));
                if (window.toast) window.toast(msg, 'er');
            }).always(function () {
                btn.prop('disabled', false).removeClass('is-saving').html(prevHtml);
            });
        });
    });

    $(document).on('click', '#sgTypeFilter .sg-tf-btn', function () {
        activeTypeFilter = $(this).attr('data-type-filter') || 'all';
        applyPeopleFilter();
        syncBrowserUrl();
    });

    $(document).on('click', '.sg-view-btn', function () {
        var btn = $(this);
        var row = btn.closest('.sg-pick-row');
        var url = btn.attr('data-url');
        var empId = btn.attr('data-employee-id');
        var starts = $('#sgStartsOn').val();
        var ends = $('#sgEndsOn').val();
        var pieceAmount = row.find('.sg-piece-amount').val();
        var advDeduct = row.find('.sg-deduct-in').val();
        if (!url || !empId || !starts || !ends || btn.prop('disabled')) return;

        var labelEl = btn.find('span');
        var prevLabel = labelEl.text();
        btn.prop('disabled', true);
        if (labelEl.length) labelEl.text(@json(__('Opening...')));
        saveScrollMoment();
        var returnTo = buildCurrentStateUrl(currentHistoryPage);

        $.ajax({
            url: url,
            method: 'POST',
            dataType: 'json',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            data: {
                _token: $('meta[name="csrf-token"]').attr('content'),
                employee_id: empId,
                starts_on: starts,
                ends_on: ends,
                piece_amount: pieceAmount !== '' && pieceAmount !== undefined ? pieceAmount : null,
                advance_deduction: advDeduct !== '' && advDeduct !== undefined ? advDeduct : null,
                return_to: returnTo
            }
        }).done(function (res) {
            if (res && res.redirect) {
                window.location.assign(res.redirect);
                return;
            }
            btn.prop('disabled', false);
            if (labelEl.length) labelEl.text(prevLabel);
        }).fail(function (xhr) {
            btn.prop('disabled', false);
            if (labelEl.length) labelEl.text(prevLabel);
            var msg = (xhr.responseJSON && xhr.responseJSON.message) || @json(__('Could not open employee sheet.'));
            if (window.toast) window.toast(msg, 'er');
        });
    });

    $(document).on('click', '#sgHistory a[href], #sgMonthModalResults a[href]', function () {
        var href = this.getAttribute('href') || '';
        if (!href || href.indexOf('salary-sheets/') === -1 || href.indexOf('/excel') !== -1 || href.indexOf('/pdf') !== -1 || href.indexOf('/payout') !== -1 || href.indexOf('/kotak') !== -1) {
            return;
        }
        try {
            var next = new URL(this.href, window.location.origin);
            next.searchParams.set('return_to', buildCurrentStateUrl(currentHistoryPage));
            this.href = next.toString();
            saveScrollMoment();
        } catch (e) {}
    });

    $(document).on('input', '#sgFind', function () {
        applyPeopleFilter();
        syncBrowserUrl();
    });

    $(document).on('click', '.sg-import-sample', function () {
        var deptIds = $('#sgDept').val() || [];
        var url = new URL(@json(route('salary-sheets.piece-template')), window.location.origin);
        if (deptIds.length) {
            deptIds.forEach(function (id) { url.searchParams.append('department_ids[]', id); });
        } else {
            url.searchParams.append('department_ids[]', 'all');
        }
        this.href = url.toString();
    });

    $(document).on('change', '#sgPieceFile', function () {
        var file = this.files && this.files[0];
        var input = this;
        if (!file) return;
        var deptIds = $('#sgDept').val() || [];
        var starts = $('#sgStartsOn').val();
        var ends = $('#sgEndsOn').val();
        if (!deptIds.length || !starts || !ends) {
            window.toast(@json(__('Choose the date range and department before importing.')), 'er');
            input.value = '';
            return;
        }
        var body = new FormData();
        body.append('file', file);
        deptIds.forEach(function (id) { body.append('department_ids[]', id); });
        body.append('starts_on', starts);
        body.append('ends_on', ends);
        body.append('_token', $('meta[name="csrf-token"]').attr('content'));
        setScopedLoader($('#sgPeople'), true, @json(__('Importing piece salaries...')));
        $.ajax({
            url: @json(route('salary-sheets.piece-import')),
            method: 'POST',
            data: body,
            processData: false,
            contentType: false,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        }).done(function (payload) {
            if (!input.isConnected) return;
            setScopedLoader($('#sgPeople'), false);
            (payload.applied || []).forEach(function (row) {
                var field = $('#sgPeople').find('input.sg-piece-amount[name="piece_amounts[' + row.id + ']"]');
                if (!field.length || field.prop('disabled')) return;
                field.val(Number(row.amount).toFixed(2));
                field.closest('.sg-pick-row').removeClass('is-missing-pay').find('.sg-pick').prop('disabled', false).prop('checked', true);
                field.removeClass('is-invalid');
            });
            paintCount();
            paintPieceTotal();
            window.toast(payload.message || @json(__('Piece salaries imported.')));
            if (payload.skipped && payload.skipped.length && window.toast) {
                window.toast(payload.skipped.slice(0, 3).map(function (row) {
                    return row.code + ': ' + row.reason;
                }).join(' · '), 'wn', 6500);
            }
        }).fail(function (xhr) {
            if (!input.isConnected) return;
            setScopedLoader($('#sgPeople'), false);
            var message = (xhr.responseJSON && (xhr.responseJSON.message || (xhr.responseJSON.errors && Object.values(xhr.responseJSON.errors)[0][0]))) || @json(__('Could not import this Excel file.'));
            window.toast(message, 'er');
        }).always(function () {
            input.value = '';
        });
    });

    window.sgReloadHistory = function () { loadHistory(1); };

    var timer = null;
    $('#sgQ').on('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { loadHistory(1); }, 280);
    });
    $('#sgStatus').on('change', function () { loadHistory(1); });

    function populateMonthSelect($el, items, selectedVal, allLabel) {
        var html = '<option value="">' + $('<div/>').text(allLabel).html() + '</option>';
        (items || []).forEach(function (item) {
            var sel = String(item.id) === String(selectedVal || '') ? ' selected' : '';
            var text = item.label || item.name || '';
            html += '<option value="' + item.id + '"' + sel + '>' + $('<div/>').text(text).html() + '</option>';
        });
        $el.html(html);
        if ($.fn && $.fn.select2) {
            if ($el.data('select2')) {
                $el.select2('destroy');
            }
            $el.select2({
                dropdownParent: $('#sgMonthViewModal'),
                width: '100%'
            });
        }
    }

    function loadMonthOptions(month, departmentId, keepEmployeeId) {
        if (monthOptReq && monthOptReq.readyState !== 4) {
            monthOptReq.abort();
        }
        var url = monthOptionsBaseUrl + '/' + encodeURIComponent(month) + '/options';
        var req = $.getJSON(url, { department_id: departmentId || '' });
        monthOptReq = req;
        req.done(function (res) {
            if (req !== monthOptReq) return;
            if (!departmentId) {
                populateMonthSelect($('#sgMonthDept'), res.departments || [], '', @json(__('All Departments')));
            }
            populateMonthSelect($('#sgMonthEmp'), res.employees || [], keepEmployeeId || '', @json(__('All Employees')));
        });
    }

    function loadMonthRecords(month, departmentId, employeeId) {
        if (!month) return;
        if (monthRecReq && monthRecReq.readyState !== 4) {
            monthRecReq.abort();
        }
        var box = $('#sgMonthModalResults');
        setScopedLoader(box, true, @json(__('Loading monthly salary records...')));
        var url = monthOptionsBaseUrl + '/' + encodeURIComponent(month) + '/records';
        var req = $.ajax({
            url: url,
            data: { department_id: departmentId || '', employee_id: employeeId || '' },
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        monthRecReq = req;
        req.done(function (html) {
            if (req !== monthRecReq) return;
            setScopedLoader(box, false);
            box.html(html);
        }).fail(function (_xhr, status) {
            if (status === 'abort') return;
            setScopedLoader(box, false);
            box.html('<p class="sg-empty">' + @json(__('Could not load monthly salary records.')) + '</p>');
        });
    }

    $(document).on('click', '.sg-month-view-btn', function () {
        var btn = $(this);
        activeMonth = btn.attr('data-month');
        if (!activeMonth) return;

        $('#sgMonthModalTitle').text(btn.attr('data-label') || @json(__('Monthly Salary Records')));
        $('#sgMonthModalDates').text(btn.attr('data-dates') || '');
        $('#sgMonthModalResults').html('<p class="sg-empty">' + @json(__('Loading monthly salary records...')) + '</p>');
        populateMonthSelect($('#sgMonthDept'), [], '', @json(__('All Departments')));
        populateMonthSelect($('#sgMonthEmp'), [], '', @json(__('All Employees')));

        var modalEl = document.getElementById('sgMonthViewModal');
        if (modalEl && window.bootstrap && window.bootstrap.Modal) {
            window.bootstrap.Modal.getOrCreateInstance(modalEl).show();
        }
        loadMonthOptions(activeMonth, '', '');
        loadMonthRecords(activeMonth, '', '');
    });

    $(document).on('change', '#sgMonthDept', function () {
        if (!activeMonth) return;
        loadMonthOptions(activeMonth, $(this).val() || '', '');
    });

    $(document).on('click', '#sgMonthViewApply', function () {
        if (!activeMonth) return;
        loadMonthRecords(activeMonth, $('#sgMonthDept').val() || '', $('#sgMonthEmp').val() || '');
    });

    $(document).on('click', '.sg-month-line-del', function () {
        var btn = $(this);
        var url = btn.attr('data-url');
        var name = btn.attr('data-name') || 'this employee salary';
        if (!url || btn.prop('disabled')) return;

        window.askConfirm(
            'Delete generated salary for ' + name + '? Any posted advance deductions will be restored so you can regenerate cleanly.',
            { label: @json(__('Delete')) }
        ).then(function (ok) {
            if (!ok) return;
            btn.prop('disabled', true);
            $.ajax({
                url: url,
                method: 'DELETE',
                dataType: 'json',
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                data: {
                    _token: $('meta[name="csrf-token"]').attr('content'),
                    department_id: $('#sgMonthDept').val() || '',
                    employee_id: $('#sgMonthEmp').val() || '',
                    q: $('#sgQ').val() || ''
                }
            }).done(function (res) {
                if (res.modal_html) {
                    $('#sgMonthModalResults').html(res.modal_html);
                }
                if (res.monthly_html) {
                    $('#sgHistory').html(res.monthly_html);
                }
                if (res.options) {
                    var curDept = $('#sgMonthDept').val() || '';
                    populateMonthSelect($('#sgMonthDept'), res.options.departments || [], curDept, @json(__('All Departments')));
                    populateMonthSelect($('#sgMonthEmp'), res.options.employees || [], $('#sgMonthEmp').val() || '', @json(__('All Employees')));
                }
                loadPeople(true);
                if (window.toast && res.message) {
                    window.toast(res.message, 'ok');
                }
            }).fail(function (xhr) {
                btn.prop('disabled', false);
                var msg = (xhr.responseJSON && xhr.responseJSON.message) || @json(__('Could not delete salary record.'));
                if (window.toast) window.toast(msg, 'er');
            });
        });
    });

    $('#sgHistory').on('click', '.pgn a', function (event) {
        event.preventDefault();
        var page = new URL(this.href, window.location.origin).searchParams.get('page') || 1;
        loadHistory(page);
    });

    applyPeopleFilter();
    paintPieceTotal();
    syncBrowserUrl(currentHistoryPage);
    restoreScrollMoment();

    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        loadPeople(true);
        loadHistory(currentHistoryPage);
    });
})(jQuery);
</script>
@include('operations.salary-sheets._tip-script')
@include('operations.salary-sheets._decide-script')
@endpush
