@extends('layouts.app')
@section('title', __('Salary sheets'))
@section('content')
    <div class="ph">
        <div>
            <div class="sg-title">
                <h1>{{ __('Salary sheets') }}</h1>
                <div class="sg-help" id="sgHelp">
                    <button class="sg-info" id="sgInfo" type="button" aria-label="{{ __('How a salary sheet works') }}" aria-expanded="false" aria-controls="sgPop">
                        <x-i name="help" :size="15" />
                    </button>
                    <div class="sg-pop" id="sgPop" hidden>
                        <ol class="sg-steps">
                            <li><b>1</b><span>Set hours and monthly salary</span></li>
                            <li><b>2</b><span>Pick dates, department, people</span></li>
                            <li><b>3</b><span>Generate the sheet</span></li>
                            <li><b>4</b><span>Excel, PDF, and history. The accountant approves, or rejects with a reason.</span></li>
                        </ol>
                    </div>
                </div>
            </div>
            <p>{{ ($selfOnly ?? false) ? __('Your generated salary sheets. Open a sheet to see your own record.') : __('Generate monthly or date-range salary sheets for both Hours-based and Piece-based employees together, track attendance, and export approved bank payout sheets.') }}</p>
        </div>
        @unless($selfOnly ?? false)
            <a class="btn" href="{{ route('hours-pay.index') }}">Hours &amp; pay</a>
        @endunless
    </div>

    @include('operations.errors')

    @if($canGenerate)
        @php
            $startVal = old('starts_on', $starts);
            $endVal = old('ends_on', $ends);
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
                        <button class="btn" id="sgAttendanceBtn" type="submit" formaction="{{ route('salary-sheets.attendance') }}" formmethod="get">Attendance list</button>
                        <button class="btn pr" id="sgGenerateBtn" type="submit">Generate salary</button>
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
                <h3>{{ ($selfOnly ?? false) ? __('My salary sheets') : __('Requests') }}</h3>
                <p>{{ ($selfOnly ?? false) ? __('Only your own line is shown. Pay is view only.') : __('Pending requests wait for approval. Approved requests unlock the Bank Payout Excel (Account & Net only).') }}</p>
            </div>
            <div class="sg-hist-tools">
                <div class="sg-field sg-search">
                    <label for="sgStatus">Status</label>
                    <select class="in" id="sgStatus" data-search>
                        <option value="">All</option>
                        <option value="pending" @selected(request('status') === 'pending')>Pending</option>
                        <option value="approved" @selected(request('status') === 'approved')>Approved</option>
                        <option value="rejected" @selected(request('status') === 'rejected')>Rejected</option>
                    </select>
                </div>
                <label class="sg-search">
                    <span>Search</span>
                    <input class="in" id="sgQ" type="search" placeholder="{{ __('Name or code') }}" value="{{ request('q') }}">
                </label>
            </div>
        </header>
        <div id="sgHistory">
            @include('operations.salary-sheets._history')
        </div>
    </section>
    @include('operations.salary-sheets._reject')
@endsection

@push('scripts')
<script>
(function ($) {
    var historyUrl = @json(route('salary-sheets.index'));
    var peopleUrl = @json(route('salary-sheets.people'));
    var current = null;
    var peopleReq = null;
    var lastSubmitKind = 'generate';

    function loadHistory(page) {
        if (current && current.readyState !== 4) {
            current.abort();
        }
        var req = $.ajax({
            url: historyUrl,
            data: { partial: 1, q: $('#sgQ').val(), status: $('#sgStatus').val(), page: page || 1 },
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        current = req;
        req.done(function (html) {
            if (req !== current) return;
            $('#sgHistory').html(html);
        });
    }

    function snapshotPieceDrafts() {
        var drafts = {};
        $('#sgPeople .sg-pick-row').each(function () {
            var row = $(this);
            var id = row.attr('data-employee-id');
            if (!id) return;
            var check = row.find('.sg-pick');
            drafts[id] = {
                checked: check.length ? check.prop('checked') : null,
                amount: row.find('.sg-piece-amount').val()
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
            if (saved.checked !== null) {
                row.find('.sg-pick').prop('checked', !!saved.checked);
            }
            if (saved.amount !== undefined && saved.amount !== '') row.find('.sg-piece-amount').val(saved.amount);
        });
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
        var deptIds = $('#sgDept').val() || [];
        var starts = $('#sgStartsOn').val();
        var ends = $('#sgEndsOn').val();
        if (!deptIds.length) {
            if (peopleReq && peopleReq.readyState !== 4) {
                peopleReq.abort();
            }
            $('#sgPeople').html('<p class="sg-empty">' + @json(__('Select one, multiple, or All Departments above.')) + '</p>').removeClass('is-loading');
            paintCount();
            paintPieceTotal();
            return;
        }
        if (starts && ends && daysBetween(starts, ends) > 30) {
            showClientError('Choose 31 days or fewer. One sheet covers up to 31 days.');
            return;
        }
        var drafts = preserveDrafts ? snapshotPieceDrafts() : null;
        if (peopleReq && peopleReq.readyState !== 4) {
            peopleReq.abort();
        }
        $('#sgPeople').addClass('is-loading');
        var req = $.get(peopleUrl, {
            department_ids: deptIds,
            starts_on: starts,
            ends_on: ends
        });
        peopleReq = req;
        req.done(function (html) {
            if (req !== peopleReq) return;
            $('#sgPeople').html(html).removeClass('is-loading');
            if (preserveDrafts) restorePieceDrafts(drafts);
            paintCount();
            paintPieceTotal();
        }).fail(function (_xhr, status) {
            if (status === 'abort') return;
            $('#sgPeople').removeClass('is-loading');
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
            locale: { rangeSeparator: ' – ' },
            allowInput: false,
            disableMobile: true,
            showMonths: window.innerWidth >= 900 ? 2 : 1,
            onChange: function (selectedDates) {
                if (selectedDates.length !== 2) return;
                var s = window.flatpickr.formatDate(selectedDates[0], 'Y-m-d');
                var e = window.flatpickr.formatDate(selectedDates[1], 'Y-m-d');
                startEl.value = s;
                endEl.value = e;
                if (daysBetween(s, e) > 30) {
                    showClientError('Choose 31 days or fewer. One sheet covers up to 31 days.');
                    return;
                }
                hideClientError();
                loadPeople(true);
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

    function paintPieceTotal() {
        var total = 0;
        $('#sgPeople .sg-pick-row').each(function () {
            var row = $(this);
            if (!row.find('.sg-pick').prop('checked')) return;
            var val = parseFloat(row.find('.sg-piece-amount').val());
            if (!isNaN(val) && val > 0) total += val;
        });
        $('#sgPieceTotal').text('₹' + total.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 }));
    }

    function paintCount() {
        var boxes = $('#sgPeople .sg-pick');
        var on = boxes.filter(':checked').length;
        $('#sgCount').text(on + ' selected');
        var all = document.getElementById('sgAll');
        if (!all) return;
        all.checked = boxes.length > 0 && on === boxes.length;
        all.indeterminate = on > 0 && on < boxes.length;
    }

    $(document).on('change', '#sgAll', function () {
        var on = this.checked;
        $('#sgPeople .sg-pick').each(function () {
            var box = $(this);
            if (!on) {
                box.prop('checked', false);
                return;
            }
            if (box.data('kind') === 'piece') {
                var amount = parseFloat(box.closest('.sg-pick-row').find('.sg-piece-amount').val());
                box.prop('checked', !isNaN(amount) && amount > 0);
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
        var val = parseFloat(this.value);
        var row = $(this).closest('.sg-pick-row');
        if (!isNaN(val) && val > 0) {
            $(this).removeClass('is-invalid');
            row.removeClass('is-missing-pay');
            row.find('.sg-pick').prop('checked', true);
        }
        paintCount();
        paintPieceTotal();
    });

    $('#sgAttendanceBtn').on('click', function () {
        lastSubmitKind = 'attendance';
        hideClientError();
    });

    $('#sgGenerateBtn').on('click', function () {
        lastSubmitKind = 'generate';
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
            var amountVal = parseFloat(amountEl.val());
            if (isNaN(amountVal) || amountVal <= 0) {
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

    $(document).on('input', '#sgFind', function () {
        var q = String(this.value || '').toLowerCase();
        var rows = document.querySelectorAll('#sgPeople tbody tr');
        for (var i = 0; i < rows.length; i++) {
            var row = rows[i];
            var hay = row.getAttribute('data-label') || row.textContent || '';
            row.hidden = q !== '' && hay.toLowerCase().indexOf(q) === -1;
        }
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
        $.ajax({
            url: @json(route('salary-sheets.piece-import')),
            method: 'POST',
            data: body,
            processData: false,
            contentType: false,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        }).done(function (payload) {
            (payload.applied || []).forEach(function (row) {
                var field = $('#sgPeople').find('input.sg-piece-amount[name="piece_amounts[' + row.id + ']"]');
                if (!field.length) return;
                field.val(Number(row.amount).toFixed(2)).trigger('input');
                var pick = field.closest('tr').find('.sg-pick');
                if (pick.length && !pick.prop('disabled')) pick.prop('checked', true);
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

    var pinned = false;
    var infoBtn = document.getElementById('sgInfo');
    var infoPop = document.getElementById('sgPop');
    var infoWrap = document.getElementById('sgHelp');
    function showInfo() {
        infoPop.hidden = false;
        infoBtn.classList.add('is-open');
    }
    function hideInfo() {
        if (pinned) return;
        infoPop.hidden = true;
        infoBtn.classList.remove('is-open');
        infoBtn.setAttribute('aria-expanded', 'false');
    }
    infoWrap.addEventListener('mouseenter', showInfo);
    infoWrap.addEventListener('mouseleave', hideInfo);
    infoBtn.addEventListener('click', function (event) {
        event.preventDefault();
        event.stopPropagation();
        pinned = !pinned;
        if (pinned) {
            showInfo();
            infoBtn.setAttribute('aria-expanded', 'true');
            return;
        }
        infoPop.hidden = true;
        infoBtn.classList.remove('is-open');
        infoBtn.setAttribute('aria-expanded', 'false');
    });
    infoPop.addEventListener('click', function (event) { event.stopPropagation(); });
    document.addEventListener('click', function () {
        if (!pinned) return;
        pinned = false;
        hideInfo();
    });
    document.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape' || infoPop.hidden) return;
        pinned = false;
        hideInfo();
    });

    $('#sgHistory').on('click', '.pgn a', function (event) {
        event.preventDefault();
        var page = new URL(this.href, window.location.origin).searchParams.get('page') || 1;
        loadHistory(page);
    });

    paintCount();
    paintPieceTotal();
})(jQuery);
</script>
@include('operations.salary-sheets._decide-script')
@endpush
