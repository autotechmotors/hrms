@extends('layouts.app')
@section('title', __('Salary slips'))
@section('content')
    <div class="ph">
        <div>
            <h1>{{ __('Salary slips') }}</h1>
            <p>{{ ($selfOnly ?? false)
                ? __('Preview and download your single-month payslip or multi-month salary statement on the company letterhead.')
                : __('Generate department-wise or employee-wise single month payslips and multi-month salary certificates formatted on the AutoTech letterhead.') }}</p>
        </div>
        @unless($selfOnly ?? false)
            <div class="ac">
                <a class="btn" href="{{ route('salary-sheets.index') }}">{{ __('Salary sheets') }}</a>
            </div>
        @endunless
    </div>

    <section class="card ss-card">
        <header class="ss-card-head">
            <div class="ss-mode-switch" role="tablist" aria-label="{{ __('Salary slip format') }}">
                <button type="button" class="ss-mode-btn {{ $mode === 'single' ? 'is-on' : '' }}" data-mode="single">
                    <x-i name="file" :size="15" />
                    <span>{{ __('Single Month Payslip') }}</span>
                </button>
                <button type="button" class="ss-mode-btn {{ $mode === 'multi' ? 'is-on' : '' }}" data-mode="multi">
                    <x-i name="list" :size="15" />
                    <span>{{ __('Multi Month Certificate') }}</span>
                </button>
            </div>
            <div class="ss-export-bar">
                <button class="btn pr" type="button" id="ssPreviewBtn">
                    <x-i name="eye" :size="15" /> {{ __('Refresh preview') }}
                </button>
                <button class="btn ok" type="button" data-export="pdf">
                    <x-i name="dl" :size="15" /> {{ __('PDF (Letterhead)') }}
                </button>
                <button class="btn" type="button" data-export="excel">
                    <x-i name="dl" :size="15" /> {{ __('Excel') }}
                </button>
                <button class="btn" type="button" data-export="docx">
                    <x-i name="dl" :size="15" /> {{ __('Word (.docx)') }}
                </button>
            </div>
        </header>

        <form id="ssFilterForm" class="ss-form" onsubmit="return false;">
            <input type="hidden" name="mode" id="ssModeInput" value="{{ $mode }}">

            <div class="ss-filters">
                @unless($selfOnly ?? false)
                    <div class="ss-field">
                        <label for="ssDept">{{ __('Department') }}</label>
                        <select class="in" name="department_id" id="ssDept" data-search>
                            <option value="0">{{ __('All departments') }}</option>
                            @foreach($departments as $dept)
                                <option value="{{ $dept->id }}" @selected((int) $selectedDepartment === (int) $dept->id)>{{ $dept->name }}</option>
                            @endforeach
                        </select>
                    </div>
                @endunless

                <div class="ss-field ss-when-single" @if($mode !== 'single') hidden @endif>
                    <label for="ssMonth">{{ __('Pay Month') }}</label>
                    <input class="in" type="month" name="month" id="ssMonth" value="{{ $month }}">
                </div>

                <div class="ss-field ss-when-single" @if($mode !== 'single') hidden @endif>
                    <label for="ssPayDate">{{ __('Pay Date (optional)') }}</label>
                    <input class="in" type="date" name="pay_date" id="ssPayDate" placeholder="{{ __('Auto (5th of next month)') }}">
                </div>

                <div class="ss-field ss-when-multi" @if($mode !== 'multi') hidden @endif>
                    <label for="ssFromMonth">{{ __('From Month') }}</label>
                    <input class="in" type="month" name="from_month" id="ssFromMonth" value="{{ $fromMonth }}">
                </div>

                <div class="ss-field ss-when-multi" @if($mode !== 'multi') hidden @endif>
                    <label for="ssToMonth">{{ __('To Month') }}</label>
                    <input class="in" type="month" name="to_month" id="ssToMonth" value="{{ $toMonth }}">
                </div>

                <div class="ss-field ss-when-multi" @if($mode !== 'multi') hidden @endif>
                    <label for="ssIssueDate">{{ __('Certificate Date') }}</label>
                    <input class="in" type="date" name="issue_date" id="ssIssueDate" value="{{ now()->toDateString() }}">
                </div>

                <div class="ss-field">
                    <label for="ssSourceMode">{{ __('Salary Source') }}</label>
                    <select class="in" name="source_mode" id="ssSourceMode" data-native>
                        <option value="auto" @selected($sourceMode === 'auto')>{{ __('Auto (Sheet → Master Salary)') }}</option>
                        <option value="approved_only" @selected($sourceMode === 'approved_only')>{{ __('Approved Sheets Only') }}</option>
                        <option value="sheets_only" @selected($sourceMode === 'sheets_only')>{{ __('Generated Sheets Only') }}</option>
                    </select>
                </div>

                <div class="ss-field">
                    <label for="ssPayMode">{{ __('Payment Mode') }}</label>
                    <select class="in" name="payment_mode" id="ssPayMode" data-native>
                        <option value="auto" @selected($paymentMode === 'auto')>{{ __('Auto (Bank / Cash)') }}</option>
                        <option value="transfer" @selected($paymentMode === 'transfer')>{{ __('TRANSFER (Bank)') }}</option>
                        <option value="cash" @selected($paymentMode === 'cash')>{{ __('CASH') }}</option>
                        <option value="cheque" @selected($paymentMode === 'cheque')>{{ __('CHEQUE') }}</option>
                    </select>
                </div>
            </div>

            <div class="ss-subbar">
                <div class="ss-presets ss-when-multi" @if($mode !== 'multi') hidden @endif>
                    <span>{{ __('Quick range') }}:</span>
                    <button type="button" class="btn sm ss-preset" data-months="3">{{ __('3 Months') }}</button>
                    <button type="button" class="btn sm ss-preset" data-months="6">{{ __('6 Months') }}</button>
                    <button type="button" class="btn sm ss-preset" data-months="12">{{ __('Last 12 Months') }}</button>
                </div>

                <label class="ss-toggle">
                    <input type="checkbox" name="letterhead" id="ssLetterhead" value="1" @checked($letterhead)>
                    <span>{{ __('Company Letterhead (no duplicate company details)') }}</span>
                </label>

                @unless($selfOnly ?? false)
                    <label class="ss-toggle">
                        <input type="checkbox" name="include_blocked" id="ssIncludeBlocked" value="1" @checked($includeBlocked)>
                        <span>{{ __('Include blocked / exited') }}</span>
                    </label>
                    <div class="ss-find-box">
                        <x-i name="search" :size="15" />
                        <input class="in ss-find-in" type="search" name="q" id="ssSearch" placeholder="{{ __('Find by name or employee code') }}" autocomplete="off">
                    </div>
                @endunless
            </div>
        </form>

        <div id="ssPeopleBox">
            @include('operations.salary-slips._people')
        </div>
    </section>

    <section class="card ss-card ss-preview-card">
        <div id="ssPreviewBox">
            @include('operations.salary-slips._preview', [
                'payload' => $payload,
                'letterheadUrl' => $letterheadUrl,
                'company' => $company,
                'selfOnly' => $selfOnly,
            ])
        </div>
    </section>

    <form id="ssDownloadForm" method="post" action="{{ route('salary-slips.pdf') }}" target="_blank" hidden>
        @csrf
        <div id="ssDownloadFields"></div>
    </form>
@endsection

@push('scripts')
<script>
(function ($) {
    var peopleUrl = @json(route('salary-slips.people'));
    var previewUrl = @json(route('salary-slips.preview'));
    var exportUrls = {
        pdf: @json(route('salary-slips.pdf')),
        excel: @json(route('salary-slips.excel')),
        docx: @json(route('salary-slips.docx'))
    };
    var csrf = $('meta[name="csrf-token"]').attr('content');
    var peopleReq = null;
    var previewReq = null;
    var previewTimer = null;
    var searchTimer = null;
    var currentOverrides = null;

    function selectedEmployeeIds() {
        var ids = [];
        $('#ssPeopleBox .ss-emp-check:checked').each(function () {
            ids.push(Number(this.value));
        });
        if (ids.length === 0) {
            $('#ssPeopleBox .ss-emp-check:disabled').each(function () {
                ids.push(Number(this.value));
            });
        }
        return ids;
    }

    function updateSelectedCount() {
        var all = $('#ssPeopleBox .ss-emp-check:not(:disabled)');
        var on = all.filter(':checked');
        var count = on.length || $('#ssPeopleBox .ss-emp-check:disabled').length;
        $('#ssSelectedCount').text(count + ' ' + @json(__('selected')));
        var pickAll = document.getElementById('ssPickAll');
        if (pickAll) {
            pickAll.checked = all.length > 0 && on.length === all.length;
            pickAll.indeterminate = on.length > 0 && on.length < all.length;
        }
    }

    function buildPayload(overrides) {
        var ids = selectedEmployeeIds();
        var payload = {
            mode: $('#ssModeInput').val() || 'single',
            department_id: $('#ssDept').val() || 0,
            month: $('#ssMonth').val() || '',
            from_month: $('#ssFromMonth').val() || '',
            to_month: $('#ssToMonth').val() || '',
            pay_date: $('#ssPayDate').val() || '',
            issue_date: $('#ssIssueDate').val() || '',
            source_mode: $('#ssSourceMode').val() || 'auto',
            payment_mode: $('#ssPayMode').val() || 'auto',
            letterhead: $('#ssLetterhead').is(':checked') ? 1 : 0,
            include_blocked: $('#ssIncludeBlocked').is(':checked') ? 1 : 0,
            employee_ids: ids
        };
        if (overrides) {
            payload.overrides = overrides;
        }
        return payload;
    }

    function collectOverridesFromDom() {
        var panel = $('#ssAdjustPanel');
        if (!panel.length) return null;
        var data = {};
        panel.find('[data-ov]').each(function () {
            var key = $(this).attr('data-ov');
            // Bank and Cash follow the new net unless they were changed by hand.
            if ((key === 'bank_amount' || key === 'cash_amount')
                && String($(this).val()) === String(this.defaultValue)
                && !(currentOverrides && currentOverrides[key] !== undefined)) {
                return;
            }
            data[key] = $(this).val();
        });
        var rows = {};
        panel.find('.ss-ov-tbl tbody tr[data-ym]').each(function () {
            var tr = $(this);
            var ym = tr.attr('data-ym');
            rows[ym] = {
                mode: tr.find('.ss-ov-mode').val(),
                pay_date: tr.find('.ss-ov-paydate').val(),
                amount: tr.find('.ss-ov-amount').val()
            };
        });
        if (Object.keys(rows).length > 0) {
            data.rows = rows;
        }
        return data;
    }

    function loadPeople(preserveSelection) {
        if (peopleReq && peopleReq.readyState !== 4) {
            peopleReq.abort();
        }
        var picked = preserveSelection ? selectedEmployeeIds() : [];
        $('#ssPeopleBox').addClass('is-loading');
        var req = $.ajax({
            url: peopleUrl,
            data: {
                department_id: $('#ssDept').val() || 0,
                mode: $('#ssModeInput').val() || 'single',
                month: $('#ssMonth').val() || '',
                from_month: $('#ssFromMonth').val() || '',
                to_month: $('#ssToMonth').val() || '',
                source_mode: $('#ssSourceMode').val() || 'auto',
                include_blocked: $('#ssIncludeBlocked').is(':checked') ? 1 : 0,
                q: $('#ssSearch').val() || '',
                employee_ids: picked
            },
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        peopleReq = req;
        req.done(function (html) {
            if (req !== peopleReq) return;
            $('#ssPeopleBox').html(html).removeClass('is-loading');
            if (!preserveSelection) {
                var firstBox = $('#ssPeopleBox .ss-emp-check:not(:disabled)').first();
                if (firstBox.length) firstBox.prop('checked', true);
            }
            updateSelectedCount();
            currentOverrides = null;
            schedulePreview(40);
        }).fail(function (_xhr, status) {
            if (status === 'abort') return;
            $('#ssPeopleBox').removeClass('is-loading');
            window.toast(@json(__('Could not load employees for salary slips.')), 'er');
        });
    }

    function loadPreview(overrides) {
        if (previewReq && previewReq.readyState !== 4) {
            previewReq.abort();
        }
        var data = buildPayload(overrides || currentOverrides);
        data._token = csrf;
        $('#ssPreviewBox').addClass('is-loading');
        var req = $.ajax({
            url: previewUrl,
            method: 'POST',
            data: data,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        previewReq = req;
        req.done(function (res) {
            if (req !== previewReq) return;
            $('#ssPreviewBox').html(res.html).removeClass('is-loading');
            syncActivePageMeta();
        }).fail(function (xhr, status) {
            if (status === 'abort') return;
            $('#ssPreviewBox').removeClass('is-loading');
            var msg = (xhr.responseJSON && xhr.responseJSON.message) || @json(__('Could not render salary slip preview.'));
            window.toast(msg, 'er');
        });
    }

    function schedulePreview(delay) {
        clearTimeout(previewTimer);
        previewTimer = setTimeout(function () {
            loadPreview();
        }, delay === undefined ? 180 : delay);
    }

    function showSlipAt(index) {
        var wraps = $('#ssPreviewBox .ss-paper-wrap');
        if (!wraps.length) return;
        var max = wraps.length - 1;
        var idx = Math.max(0, Math.min(max, Number(index) || 0));
        wraps.prop('hidden', true).filter('[data-slip-index="' + idx + '"]').prop('hidden', false);
        $('#ssSlipJump').val(String(idx));
        $('#ssPrevSlip').prop('disabled', idx <= 0);
        $('#ssNextSlip').prop('disabled', idx >= max);
    }

    function syncActivePageMeta() {
        showSlipAt(0);
    }

    $('.ss-mode-btn').on('click', function () {
        var next = $(this).data('mode');
        if ($('#ssModeInput').val() === next) return;
        $('#ssModeInput').val(next);
        $('.ss-mode-btn').removeClass('is-on');
        $(this).addClass('is-on');
        $('.ss-when-single').prop('hidden', next !== 'single');
        $('.ss-when-multi').prop('hidden', next !== 'multi');
        currentOverrides = null;
        loadPeople(true);
    });

    $('.ss-preset').on('click', function () {
        var count = Number($(this).data('months')) || 12;
        var toVal = $('#ssToMonth').val();
        var base = toVal ? new Date(toVal + '-01T00:00:00') : new Date();
        var fromDate = new Date(base.getFullYear(), base.getMonth() - (count - 1), 1);
        var ym = fromDate.getFullYear() + '-' + String(fromDate.getMonth() + 1).padStart(2, '0');
        var toYm = base.getFullYear() + '-' + String(base.getMonth() + 1).padStart(2, '0');
        $('#ssFromMonth').val(ym);
        $('#ssToMonth').val(toYm);
        currentOverrides = null;
        loadPeople(true);
    });

    $('#ssDept, #ssIncludeBlocked').on('change', function () {
        currentOverrides = null;
        loadPeople(false);
    });

    $('#ssMonth, #ssFromMonth, #ssToMonth, #ssSourceMode').on('change', function () {
        currentOverrides = null;
        loadPeople(true);
    });

    $('#ssPayDate, #ssIssueDate, #ssPayMode, #ssLetterhead').on('change', function () {
        currentOverrides = null;
        schedulePreview(40);
    });

    $('#ssSearch').on('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () {
            loadPeople(true);
        }, 250);
    });

    $(document).on('change', '#ssPickAll', function () {
        $('#ssPeopleBox .ss-emp-check:not(:disabled)').prop('checked', this.checked);
        updateSelectedCount();
        currentOverrides = null;
        schedulePreview(60);
    });

    $(document).on('click', '#ssPickReady', function () {
        $('#ssPeopleBox .ss-pick-row').each(function () {
            var src = $(this).data('source');
            $(this).find('.ss-emp-check:not(:disabled)').prop('checked', src !== 'none');
        });
        updateSelectedCount();
        currentOverrides = null;
        schedulePreview(60);
    });

    $(document).on('click', '#ssPickNone', function () {
        $('#ssPeopleBox .ss-emp-check:not(:disabled)').prop('checked', false);
        updateSelectedCount();
        currentOverrides = null;
        schedulePreview(60);
    });

    $(document).on('change', '#ssPeopleBox .ss-emp-check', function () {
        updateSelectedCount();
        currentOverrides = null;
        schedulePreview(120);
    });

    $('#ssPreviewBtn').on('click', function () {
        loadPreview();
    });

    $(document).on('click', '#ssPrevSlip', function () {
        var cur = Number($('#ssSlipJump').val() || 0);
        showSlipAt(cur - 1);
    });

    $(document).on('click', '#ssNextSlip', function () {
        var cur = Number($('#ssSlipJump').val() || 0);
        showSlipAt(cur + 1);
    });

    $(document).on('change', '#ssSlipJump', function () {
        showSlipAt(Number($(this).val() || 0));
    });

    $(document).on('click', '#ssToggleAdjust', function () {
        var panel = document.getElementById('ssAdjustPanel');
        if (!panel) return;
        var open = panel.hidden;
        panel.hidden = !open;
        $(this).attr('aria-expanded', open ? 'true' : 'false');
    });

    $(document).on('input change', '#ssGrossInput', function () {
        var gross = Math.max(0, Math.round(Number(this.value) || 0));
        var basic = Math.round(gross * {{ \App\Support\SalarySlipRatio::BASIC }} / 100);
        var allowances = Math.round(gross * {{ \App\Support\SalarySlipRatio::ALLOWANCES }} / 100);
        var panel = $('#ssAdjustPanel');
        panel.find('[data-ov="basic"]').val(basic);
        panel.find('[data-ov="allowances"]').val(allowances);
        panel.find('[data-ov="other_benefits"]').val(gross - basic - allowances);
    });

    $(document).on('click', '#ssApplyAdjust', function () {
        currentOverrides = collectOverridesFromDom();
        loadPreview(currentOverrides);
    });

    $(document).on('click', '#ssResetAdjust', function () {
        currentOverrides = null;
        loadPreview(null);
    });

    $('[data-export]').on('click', function () {
        var kind = $(this).data('export');
        var url = exportUrls[kind];
        if (!url) return;
        var ids = selectedEmployeeIds();
        if (ids.length === 0) {
            window.toast(@json(__('Select at least one employee first.')), 'wn');
            return;
        }
        var payload = buildPayload(currentOverrides);
        var container = $('#ssDownloadFields').empty();
        Object.keys(payload).forEach(function (key) {
            var val = payload[key];
            if (Array.isArray(val)) {
                val.forEach(function (v) {
                    container.append($('<input>', { type: 'hidden', name: key + '[]', value: v }));
                });
            } else if (key === 'overrides' && val) {
                container.append($('<input>', { type: 'hidden', name: 'overrides', value: JSON.stringify(val) }));
            } else if (val !== null && val !== undefined) {
                container.append($('<input>', { type: 'hidden', name: key, value: val }));
            }
        });
        var form = document.getElementById('ssDownloadForm');
        form.action = url;
        form.submit();
    });

    syncActivePageMeta();
})(jQuery);
</script>
@endpush
