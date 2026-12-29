@extends('layouts.app')
@section('title', __('Import employees'))
@section('content')
    <div class="ph">
        <div>
            <x-back :href="route('employees.index')" :label="__('Employees')" />
            <h1>{{ __('Import & update employees') }}</h1>
            <p>{{ __('Upload an Excel (.xlsx / .xls) or CSV file to add new employees or update existing records using matching employee_id.') }}</p>
        </div>
        <div class="ac">
            <a class="btn" href="{{ route('employees.export') }}" id="eiExportBtn"><x-i name="dl" :size="14" />{{ __('Export existing data') }}</a>
            <a class="btn pr" href="{{ route('employees.import.template', ['company_id' => $activeCompanyId]) }}" id="eiSampleBtn"><x-i name="dl" :size="14" />{{ __('Download sample file') }}</a>
        </div>
    </div>

    @if(session('error'))
        <div class="alert alert-danger mb-3">{{ session('error') }}</div>
    @endif

    <div class="ei-grid">
        <div class="ei-main">
            <section class="card ei-card">
                <header>
                    <div>
                        <h3>{{ __('Upload employee workbook') }}</h3>
                        <p>{{ __('Supports bulk create & round-trip update. Invalid rows stop the whole import cleanly so partial data is never saved.') }}</p>
                    </div>
                </header>
                <form class="cb ei-form" id="eiImportForm" method="post" action="{{ route('employees.import.store') }}" enctype="multipart/form-data">
                    @csrf
                    @if($companies->count() > 1)
                        <div class="mb-3">
                            <label class="form-label" for="eiCompany">{{ __('Company') }}</label>
                            <select class="form-select" name="company_id" id="eiCompany" data-search required>
                                @foreach($companies as $company)
                                    <option value="{{ $company->id }}" @selected((int) old('company_id', $activeCompanyId) === (int) $company->id)>{{ $company->name }}</option>
                                @endforeach
                            </select>
                        </div>
                    @else
                        @include('partials.workspace-ids')
                    @endif

                    <div class="ei-drop" id="eiDropzone" tabindex="0" role="button" aria-label="{{ __('Choose Excel or CSV file') }}">
                        <input type="file" name="file" id="eiFile" accept=".xlsx,.xls,.csv" hidden required>
                        {{-- <div class="ei-drop-icon">
                            <x-i name="dl" :size="22" />
                        </div> --}}
                        <div class="ei-drop-copy">
                            <b id="eiFileTitle">{{ __('Click to choose spreadsheet or drag & drop here') }}</b>
                            <small id="eiFileMeta">{{ __('Accepted formats: .xlsx, .xls, .csv (max 10 MB · multiple rows supported)') }}</small>
                        </div>
                        <button class="btn sm ei-clear" type="button" id="eiClearFile" hidden>{{ __('Remove') }}</button>
                    </div>

                    <div class="ei-actions">
                        <button class="btn" type="button" id="eiPreviewBtn" disabled>
                            <x-i name="eye" :size="15" /> {{ __('Preview rows') }}
                        </button>
                        <button class="btn pr" type="submit" id="eiSubmitBtn" disabled>
                            <x-i name="plus" :size="15" /> {{ __('Import & update now') }}
                        </button>
                    </div>
                </form>

                <div class="ei-progress-card" id="eiProgressCard" hidden>
                    <div class="ei-prog-head">
                        <div class="ei-prog-title">
                            <span class="ei-prog-orb" id="eiProgOrb" aria-hidden="true"></span>
                            <div>
                                <b id="eiProgStage">{{ __('Preparing workbook...') }}</b>
                                <small id="eiProgDetail">{{ __('Validating rows before saving...') }}</small>
                            </div>
                        </div>
                        <span class="ei-prog-pct" id="eiProgPct">0%</span>
                    </div>
                    <div class="ei-prog-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="eiProgBar">
                        <div class="ei-prog-fill" id="eiProgFill" style="width:0%"></div>
                    </div>
                    <div class="ei-prog-kpis">
                        <div class="ei-kpi"><span>{{ __('Processed') }}</span><b id="eiKpiProcessed">0 / 0</b></div>
                        <div class="ei-kpi"><span>{{ __('New hires') }}</span><b id="eiKpiCreated">0</b></div>
                        <div class="ei-kpi"><span>{{ __('Updated') }}</span><b id="eiKpiUpdated">0</b></div>
                        <div class="ei-kpi"><span>{{ __('Stage') }}</span><b id="eiKpiStatus">{{ __('Ready') }}</b></div>
                    </div>
                </div>

                <div class="ei-feedback" id="eiFeedback" hidden>
                    <div class="ei-banner" id="eiBanner" hidden></div>
                    <div class="ei-error-box" id="eiErrorBox" hidden>
                        <b>{{ __('Rows needing attention') }}</b>
                        <ul id="eiErrorList"></ul>
                    </div>
                </div>
            </section>

            <section class="card ei-card" id="eiPreviewCard" hidden>
                <header>
                    <div>
                        <h3 id="eiPreviewTitle">{{ __('Import preview') }}</h3>
                        <p id="eiPreviewSub"></p>
                    </div>
                    <a class="btn sm" href="{{ route('employees.index') }}" id="eiGoEmployees" hidden>{{ __('Open Employees list') }}</a>
                </header>
                <div class="tw ei-preview-scroll" id="eiPreviewScroll">
                    <table class="sg-table ei-preview-table">
                        <thead>
                        <tr>
                            <th>{{ __('Row') }}</th>
                            <th>{{ __('Action') }}</th>
                            <th>{{ __('Employee ID') }}</th>
                            <th>{{ __('Name') }}</th>
                            <th>{{ __('Department') }}</th>
                            <th>{{ __('Salary Type') }}</th>
                            <th>{{ __('Salary') }}</th>
                            <th>{{ __('Bank') }}</th>
                            <th>{{ __('Blood') }}</th>
                            <th>{{ __('Status') }}</th>
                        </tr>
                        </thead>
                        <tbody id="eiPreviewBody"></tbody>
                    </table>
                </div>
                <div class="ei-lazy-foot" id="eiLazyFoot" hidden>
                    <span id="eiLazyInfo"></span>
                    <button type="button" class="btn sm" id="eiLoadMoreBtn">{{ __('Load next 25 rows') }}</button>
                </div>
            </section>
        </div>

        <aside class="ei-side">
            <section class="card ei-card">
                <header>
                    <div>
                        <h3>{{ __('Smart Update & Format Guide') }}</h3>
                        <p>{{ __('Same schema for Sample, Export, and Import.') }}</p>
                    </div>
                </header>
                <div class="cb ei-guide">
                    <div class="ei-callout">
                        <b>{{ __('Update by Employee ID') }}</b>
                        <p>{{ __('If employee_id matches an existing employee in the company, no new employee is generated — that existing employee is updated in place (personal details, address, blood group, salary, bank, and placement).') }}</p>
                    </div>

                    <div class="ei-col-group">
                        <small>{{ __('Core Columns') }}</small>
                        <div class="ei-chips">
                            <span class="ei-chip is-opt">employee_id <em>auto or match</em></span>
                            <span class="ei-chip is-req">first_name *</span>
                            <span class="ei-chip is-opt">middle_name</span>
                            <span class="ei-chip is-opt">last_name</span>
                            <span class="ei-chip is-opt">email</span>
                            <span class="ei-chip is-opt">phone</span>
                            <span class="ei-chip is-opt">alternate_phone</span>
                            <span class="ei-chip is-opt">gender</span>
                            <span class="ei-chip is-opt">date_of_birth</span>
                            <span class="ei-chip is-opt">joining_date</span>
                            <span class="ei-chip is-opt">blood_group <em>{{ implode(', ', $bloodGroups ?? []) }}</em></span>
                        </div>
                    </div>

                    <div class="ei-col-group">
                        <small>{{ __('Address & Organization') }}</small>
                        <div class="ei-chips">
                            <span class="ei-chip is-opt">address</span>
                            <span class="ei-chip is-opt">city</span>
                            <span class="ei-chip is-opt">state</span>
                            <span class="ei-chip is-opt">postal_code</span>
                            <span class="ei-chip is-opt">department_code <em>full name</em></span>
                            <span class="ei-chip is-opt">employee_type_code <em>full name</em></span>
                            <span class="ei-chip is-opt">employment_status_code <em>full name</em></span>
                            <span class="ei-chip is-opt">role <em>full name</em></span>
                            <span class="ei-chip is-opt">reporting_manager_id</span>
                        </div>
                    </div>

                    <div class="ei-col-group">
                        <small>{{ __('Payroll & Bank (Optional)') }}</small>
                        <div class="ei-chips">
                            <span class="ei-chip is-opt">salary_type (hours | piece)</span>
                            <span class="ei-chip is-opt">salary</span>
                            <span class="ei-chip is-opt">starts_on</span>
                            <span class="ei-chip is-opt">bank_holder_name</span>
                            <span class="ei-chip is-opt">bank</span>
                            <span class="ei-chip is-opt">account_number</span>
                            <span class="ei-chip is-opt">ifsc <em>{{ __('optional for Kotak') }}</em></span>
                            <span class="ei-chip is-opt">branch</span>
                            <span class="ei-chip is-opt">effective_from</span>
                        </div>
                    </div>

                    @if($departments->isNotEmpty() || $types->isNotEmpty() || $statuses->isNotEmpty() || ($roles ?? collect())->isNotEmpty() || !empty($bloodGroups))
                        <div class="ei-col-group">
                            <small>{{ __('Valid Full Names & Allowed Values') }}</small>
                            <div class="ei-quick-list">
                                @if($departments->isNotEmpty())
                                    <div><b>{{ __('Departments:') }}</b> {{ $departments->map(fn ($d) => $d->name)->implode(', ') }}</div>
                                @endif
                                @if($types->isNotEmpty())
                                    <div><b>{{ __('Categories:') }}</b> {{ $types->map(fn ($t) => $t->name)->implode(', ') }}</div>
                                @endif
                                @if($statuses->isNotEmpty())
                                    <div><b>{{ __('Statuses:') }}</b> {{ $statuses->map(fn ($s) => $s->name)->implode(', ') }}</div>
                                @endif
                                @if(($roles ?? collect())->isNotEmpty())
                                    <div><b>{{ __('Roles:') }}</b> {{ $roles->map(fn ($r) => $r->name)->implode(', ') }}</div>
                                @endif
                                @if(!empty($bloodGroups))
                                    <div><b>{{ __('Blood Groups:') }}</b> {{ implode(', ', $bloodGroups) }}</div>
                                @endif
                            </div>
                        </div>
                    @endif
                </div>
            </section>
        </aside>
    </div>
@endsection

@push('scripts')
@php
    $eiText = [
        'chooseTitle' => __('Click to choose spreadsheet or drag & drop here'),
        'chooseMeta' => __('Accepted formats: .xlsx, .xls, .csv (max 10 MB · multiple rows supported)'),
        'readyMeta' => __('Ready to preview or import'),
        'checking' => __('Checking file...'),
        'importing' => __('Importing...'),
        'previewTitle' => __('Preview rows'),
        'importedTitle' => __('Imported summary'),
        'checkedTitle' => __('Rows checked'),
        'checkedSub' => __('Fix the highlighted error rows and try again.'),
        'validatingStage' => __('Validating workbook & checking duplicates...'),
        'validatingDetail' => __('Parsing all rows before saving to database'),
        'writingStage' => __('Importing employees in chunks...'),
        'completedStage' => __('Import completed cleanly'),
        'errorStage' => __('Import stopped before completion'),
        'stageChecking' => __('Validating'),
        'stageWriting' => __('Importing'),
        'stagePreview' => __('Preview ready'),
        'stageDone' => __('Completed'),
        'stageErr' => __('Needs attention'),
        'showingRows' => __('Showing :shown of :total rows'),
        'loadMore' => __('Load next 25 rows (:left remaining)'),
        'employeeBase' => url('employees'),
        'templateBase' => route('employees.import.template'),
        'csrf' => csrf_token(),
    ];
@endphp
<script>
(function ($) {
    var txt = {{ \Illuminate\Support\Js::from($eiText) }};
    var form = $('#eiImportForm');
    var fileInput = document.getElementById('eiFile');
    var dropzone = document.getElementById('eiDropzone');
    var clearBtn = document.getElementById('eiClearFile');
    var previewBtn = $('#eiPreviewBtn');
    var submitBtn = $('#eiSubmitBtn');
    var feedback = $('#eiFeedback');
    var banner = $('#eiBanner');
    var errorBox = $('#eiErrorBox');
    var errorList = $('#eiErrorList');
    var previewCard = $('#eiPreviewCard');
    var previewScroll = document.getElementById('eiPreviewScroll');
    var previewBody = $('#eiPreviewBody');
    var lazyFoot = $('#eiLazyFoot');
    var lazyInfo = $('#eiLazyInfo');
    var loadMoreBtn = $('#eiLoadMoreBtn');
    var progressCard = $('#eiProgressCard');
    var progOrb = $('#eiProgOrb');
    var progStage = $('#eiProgStage');
    var progDetail = $('#eiProgDetail');
    var progPct = $('#eiProgPct');
    var progBar = $('#eiProgBar');
    var progFill = $('#eiProgFill');
    var kpiProcessed = $('#eiKpiProcessed');
    var kpiCreated = $('#eiKpiCreated');
    var kpiUpdated = $('#eiKpiUpdated');
    var kpiStatus = $('#eiKpiStatus');
    var templateBase = txt.templateBase;
    var busy = false;
    var allPreviewRows = [];
    var renderedCount = 0;
    var savedByRow = {};
    var LAZY_PAGE = 25;

    function esc(text) {
        return $('<div>').text(text == null ? '' : String(text)).html();
    }

    function setFileUI(file) {
        if (!file) {
            $('#eiFileTitle').text(txt.chooseTitle);
            $('#eiFileMeta').text(txt.chooseMeta);
            dropzone.classList.remove('has-file');
            clearBtn.hidden = true;
            previewBtn.prop('disabled', true);
            submitBtn.prop('disabled', true);
            return;
        }
        var sizeKb = Math.max(1, Math.round(file.size / 1024));
        var sizeText = sizeKb >= 1024 ? (sizeKb / 1024).toFixed(2) + ' MB' : sizeKb + ' KB';
        $('#eiFileTitle').text(file.name);
        $('#eiFileMeta').text(sizeText + ' · ' + txt.readyMeta);
        dropzone.classList.add('has-file');
        clearBtn.hidden = false;
        previewBtn.prop('disabled', false);
        submitBtn.prop('disabled', false);
    }

    function clearFeedback() {
        feedback.prop('hidden', true);
        banner.prop('hidden', true).removeClass('is-ok is-warn').empty();
        errorBox.prop('hidden', true);
        errorList.empty();
    }

    function setProgress(opts) {
        progressCard.prop('hidden', false);
        var pct = Math.max(0, Math.min(100, Math.round(opts.pct || 0)));
        progStage.text(opts.stage || '');
        progDetail.text(opts.detail || '');
        progPct.text(pct + '%');
        progBar.attr('aria-valuenow', pct);
        progFill.css('width', pct + '%');
        progFill.toggleClass('is-done', opts.state === 'done').toggleClass('is-err', opts.state === 'err').toggleClass('is-active', opts.state === 'active');
        progOrb.toggleClass('is-done', opts.state === 'done').toggleClass('is-err', opts.state === 'err').toggleClass('is-active', opts.state === 'active');
        kpiProcessed.text((opts.processed || 0) + ' / ' + (opts.total || 0));
        kpiCreated.text(String(opts.created || 0));
        kpiUpdated.text(String(opts.updated || 0));
        kpiStatus.text(opts.statusLabel || '');
    }

    function buildRowHtml(r) {
        var hasErr = r.errors && r.errors.length > 0;
        var isUpdate = r.action === 'update';
        var actionBadge = isUpdate
            ? '<span class="b wn">Update</span>'
            : '<span class="b ok">New</span>';
        var saved = savedByRow[String(r.row)] || savedByRow['code:' + String(r.employee_id || '').toUpperCase()];
        var nameHtml = saved
            ? '<a class="ei-emp-link" href="' + esc(txt.employeeBase + '/' + saved.id) + '">' + esc(r.full_name) + '</a>'
            : esc(r.full_name || '—');
        var statusHtml = hasErr
            ? '<span class="b er" title="' + esc(r.errors.join(', ')) + '">Error</span>'
            : (saved ? '<span class="b ok">Saved</span>' : (r._saving ? '<span class="b wn">Saving…</span>' : '<span class="b ok">Ready</span>'));
        var salaryText = r.salary !== null && r.salary !== undefined && r.salary !== ''
            ? '₹' + Number(r.salary).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
            : '—';

        return '<tr data-ei-row="' + esc(r.row) + '" class="' + (hasErr ? 'is-err' : (saved ? 'is-saved' : '')) + '">'
            + '<td>' + esc(r.row) + '</td>'
            + '<td>' + actionBadge + '</td>'
            + '<td><b>' + esc(saved ? saved.code : r.employee_id) + '</b></td>'
            + '<td class="ei-cell-name">' + nameHtml + '</td>'
            + '<td>' + esc(r.department || '—') + '</td>'
            + '<td>' + esc(r.salary_type || '—') + '</td>'
            + '<td>' + esc(salaryText) + '</td>'
            + '<td>' + esc(r.bank || '—') + '</td>'
            + '<td>' + esc(r.blood_group || '—') + '</td>'
            + '<td class="ei-cell-status">' + statusHtml + '</td>'
            + '</tr>';
    }

    function updateLazyFooter() {
        var total = allPreviewRows.length;
        if (!total || renderedCount >= total) {
            lazyFoot.prop('hidden', true);
            return;
        }
        var remaining = total - renderedCount;
        lazyInfo.text(txt.showingRows.replace(':shown', String(renderedCount)).replace(':total', String(total)));
        loadMoreBtn.text(txt.loadMore.replace(':left', String(Math.min(LAZY_PAGE, remaining))));
        lazyFoot.prop('hidden', false);
    }

    function appendNextSlice() {
        if (renderedCount >= allPreviewRows.length) return;
        var nextEnd = Math.min(allPreviewRows.length, renderedCount + LAZY_PAGE);
        var html = '';
        for (var i = renderedCount; i < nextEnd; i++) {
            html += buildRowHtml(allPreviewRows[i]);
        }
        previewBody.append(html);
        renderedCount = nextEnd;
        updateLazyFooter();
    }

    function initLazyTable(rows, savedList) {
        previewBody.empty();
        allPreviewRows = Array.isArray(rows) ? rows : [];
        renderedCount = 0;
        savedByRow = {};
        (savedList || []).forEach(function (item) {
            if (item.line) savedByRow[String(item.line)] = item;
            if (item.code) savedByRow['code:' + String(item.code).toUpperCase()] = item;
        });

        if (!allPreviewRows.length) {
            previewCard.prop('hidden', true);
            lazyFoot.prop('hidden', true);
            return;
        }
        previewCard.prop('hidden', false);
        if (previewScroll) previewScroll.scrollTop = 0;
        appendNextSlice();
    }

    function markSavedChunk(savedList) {
        (savedList || []).forEach(function (item) {
            if (item.line) savedByRow[String(item.line)] = item;
            if (item.code) savedByRow['code:' + String(item.code).toUpperCase()] = item;

            if (item.line) {
                var tr = previewBody.find('tr[data-ei-row="' + item.line + '"]');
                if (tr.length) {
                    tr.addClass('is-saved');
                    tr.find('.ei-cell-status').html('<span class="b ok">Saved</span>');
                    if (item.id) {
                        var existingText = tr.find('.ei-cell-name').text();
                        tr.find('.ei-cell-name').html('<a class="ei-emp-link" href="' + esc(txt.employeeBase + '/' + item.id) + '">' + esc(item.name || existingText) + '</a>');
                    }
                    if (item.code) {
                        tr.find('td').eq(2).html('<b>' + esc(item.code) + '</b>');
                    }
                }
            }
        });
    }

    if (previewScroll) {
        previewScroll.addEventListener('scroll', function () {
            if (renderedCount >= allPreviewRows.length) return;
            if (previewScroll.scrollTop + previewScroll.clientHeight >= previewScroll.scrollHeight - 40) {
                appendNextSlice();
            }
        });
    }
    loadMoreBtn.on('click', appendNextSlice);

    function extractErrors(xhr) {
        var json = xhr.responseJSON || {};
        var errs = json.errors;
        return Array.isArray(errs)
            ? errs
            : (errs && typeof errs === 'object' ? Object.values(errs).flat() : [json.message || 'Import failed.']);
    }

    function renderErrors(list, previewRows) {
        feedback.prop('hidden', false);
        errorBox.prop('hidden', false);
        list.forEach(function (err) {
            errorList.append('<li>' + esc(err) + '</li>');
        });
        if (previewRows && previewRows.length) {
            $('#eiPreviewTitle').text(txt.checkedTitle);
            $('#eiPreviewSub').text(txt.checkedSub);
            $('#eiGoEmployees').prop('hidden', true);
            initLazyTable(previewRows, []);
        }
    }

    function finishBusy(previewHtml, submitHtml) {
        busy = false;
        var hasFile = !!(fileInput.files && fileInput.files.length);
        previewBtn.html(previewHtml).prop('disabled', !hasFile);
        submitBtn.html(submitHtml).prop('disabled', !hasFile);
    }

    function runPreview() {
        if (busy || !fileInput.files || !fileInput.files.length) return;
        busy = true;
        clearFeedback();
        var originalPreviewText = previewBtn.html();
        var originalSubmitText = submitBtn.html();
        previewBtn.prop('disabled', true).text(txt.checking);
        submitBtn.prop('disabled', true);

        setProgress({
            pct: 25,
            state: 'active',
            stage: txt.validatingStage,
            detail: txt.validatingDetail,
            processed: 0,
            total: 0,
            created: 0,
            updated: 0,
            statusLabel: txt.stageChecking,
        });

        var fd = new FormData(form[0]);
        fd.set('dry_run', '1');

        $.ajax({
            url: form.attr('action'),
            method: 'POST',
            data: fd,
            processData: false,
            contentType: false,
            dataType: 'json',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        }).done(function (res) {
            var totalRows = (res.created || 0) + (res.updated || 0);
            setProgress({
                pct: 100,
                state: 'done',
                stage: res.message || txt.previewTitle,
                detail: txt.validatingDetail,
                processed: totalRows,
                total: totalRows,
                created: res.created || 0,
                updated: res.updated || 0,
                statusLabel: txt.stagePreview,
            });
            feedback.prop('hidden', false);
            banner.prop('hidden', false).addClass('is-ok').html(
                '<b>' + esc(res.message || 'Done') + '</b>'
                + ' <span>Click <b>Import &amp; update now</b> to apply these changes.</span>'
            );
            $('#eiPreviewTitle').text(txt.previewTitle);
            $('#eiPreviewSub').text((res.created || 0) + ' new · ' + (res.updated || 0) + ' existing update');
            $('#eiGoEmployees').prop('hidden', true);
            initLazyTable(res.preview || [], []);
            if (window.toast && res.message) {
                window.toast(res.message, 'ok');
            }
        }).fail(function (xhr) {
            var json = xhr.responseJSON || {};
            var list = extractErrors(xhr);
            setProgress({
                pct: 100,
                state: 'err',
                stage: json.message || txt.errorStage,
                detail: list[0] || '',
                processed: 0,
                total: (json.preview || []).length,
                created: 0,
                updated: 0,
                statusLabel: txt.stageErr,
            });
            renderErrors(list, json.preview || []);
            if (window.toast) {
                window.toast(json.message || 'Please fix the errors in your spreadsheet.', 'er');
            }
        }).always(function () {
            finishBusy(originalPreviewText, originalSubmitText);
        });
    }

    function runChunkedImport() {
        if (busy || !fileInput.files || !fileInput.files.length) return;
        busy = true;
        clearFeedback();
        var originalPreviewText = previewBtn.html();
        var originalSubmitText = submitBtn.html();
        previewBtn.prop('disabled', true);
        submitBtn.prop('disabled', true).text(txt.importing);

        setProgress({
            pct: 12,
            state: 'active',
            stage: txt.validatingStage,
            detail: txt.validatingDetail,
            processed: 0,
            total: 0,
            created: 0,
            updated: 0,
            statusLabel: txt.stageChecking,
        });

        var fd = new FormData(form[0]);
        fd.set('prepare', '1');
        var companyId = form.find('[name="company_id"]').val();

        $.ajax({
            url: form.attr('action'),
            method: 'POST',
            data: fd,
            processData: false,
            contentType: false,
            dataType: 'json',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        }).done(function (prep) {
            var total = prep.total || 0;
            var token = prep.batch_token;
            $('#eiPreviewTitle').text(txt.importedTitle);
            $('#eiPreviewSub').text((prep.created || 0) + ' new · ' + (prep.updated || 0) + ' existing update');
            $('#eiGoEmployees').prop('hidden', true);
            initLazyTable(prep.preview || [], []);

            var doneCreated = 0;
            var doneUpdated = 0;
            var limit = 20;

            function sendChunk(offset) {
                var pct = total > 0 ? (15 + Math.round((offset / total) * 85)) : 50;
                setProgress({
                    pct: pct,
                    state: 'active',
                    stage: txt.writingStage,
                    detail: 'Batch rows ' + (offset + 1) + '–' + Math.min(total, offset + limit) + ' of ' + total,
                    processed: offset,
                    total: total,
                    created: doneCreated,
                    updated: doneUpdated,
                    statusLabel: txt.stageWriting,
                });

                $.ajax({
                    url: form.attr('action'),
                    method: 'POST',
                    dataType: 'json',
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                    data: {
                        _token: txt.csrf,
                        company_id: companyId,
                        batch_token: token,
                        offset: offset,
                        limit: limit,
                    }
                }).done(function (chunkRes) {
                    doneCreated += chunkRes.created || 0;
                    doneUpdated += chunkRes.updated || 0;
                    markSavedChunk(chunkRes.saved || []);

                    if (!chunkRes.done && (chunkRes.processed || 0) < total) {
                        sendChunk(chunkRes.processed || (offset + limit));
                        return;
                    }

                    var finalMsg = (doneCreated + doneUpdated) + ' employee' + ((doneCreated + doneUpdated) === 1 ? '' : 's') + ' imported (' + doneCreated + ' created, ' + doneUpdated + ' updated).';
                    setProgress({
                        pct: 100,
                        state: 'done',
                        stage: txt.completedStage,
                        detail: finalMsg,
                        processed: total,
                        total: total,
                        created: doneCreated,
                        updated: doneUpdated,
                        statusLabel: txt.stageDone,
                    });
                    feedback.prop('hidden', false);
                    banner.prop('hidden', false).addClass('is-ok').html('<b>' + esc(finalMsg) + '</b>');
                    $('#eiGoEmployees').prop('hidden', false);
                    if (window.toast) window.toast(finalMsg, 'ok');
                    finishBusy(originalPreviewText, originalSubmitText);
                }).fail(function (xhr) {
                    var json = xhr.responseJSON || {};
                    var list = extractErrors(xhr);
                    setProgress({
                        pct: total > 0 ? Math.round((offset / total) * 100) : 100,
                        state: 'err',
                        stage: txt.errorStage,
                        detail: list[0] || (json.message || 'Import stopped.'),
                        processed: offset,
                        total: total,
                        created: doneCreated,
                        updated: doneUpdated,
                        statusLabel: txt.stageErr,
                    });
                    renderErrors(list, null);
                    if (window.toast) window.toast(json.message || 'Import stopped due to an error.', 'er');
                    finishBusy(originalPreviewText, originalSubmitText);
                });
            }

            sendChunk(0);
        }).fail(function (xhr) {
            var json = xhr.responseJSON || {};
            var list = extractErrors(xhr);
            setProgress({
                pct: 100,
                state: 'err',
                stage: json.message || txt.errorStage,
                detail: list[0] || '',
                processed: 0,
                total: (json.preview || []).length,
                created: 0,
                updated: 0,
                statusLabel: txt.stageErr,
            });
            renderErrors(list, json.preview || []);
            if (window.toast) {
                window.toast(json.message || 'Please fix the errors in your spreadsheet.', 'er');
            }
            finishBusy(originalPreviewText, originalSubmitText);
        });
    }

    dropzone.addEventListener('click', function (e) {
        if (e.target.closest('#eiClearFile')) return;
        fileInput.click();
    });
    dropzone.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            fileInput.click();
        }
    });
    ['dragover', 'dragenter'].forEach(function (evt) {
        dropzone.addEventListener(evt, function (e) {
            e.preventDefault();
            dropzone.classList.add('over');
        });
    });
    ['dragleave', 'drop'].forEach(function (evt) {
        dropzone.addEventListener(evt, function (e) {
            e.preventDefault();
            dropzone.classList.remove('over');
        });
    });
    dropzone.addEventListener('drop', function (e) {
        var dropped = e.dataTransfer && e.dataTransfer.files ? e.dataTransfer.files[0] : null;
        if (!dropped) return;
        var dt = new DataTransfer();
        dt.items.add(dropped);
        fileInput.files = dt.files;
        clearFeedback();
        progressCard.prop('hidden', true);
        previewCard.prop('hidden', true);
        setFileUI(dropped);
    });

    fileInput.addEventListener('change', function () {
        clearFeedback();
        progressCard.prop('hidden', true);
        previewCard.prop('hidden', true);
        setFileUI(this.files && this.files[0] ? this.files[0] : null);
    });

    clearBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        fileInput.value = '';
        clearFeedback();
        progressCard.prop('hidden', true);
        previewCard.prop('hidden', true);
        setFileUI(null);
    });

    previewBtn.on('click', runPreview);
    form.on('submit', function (e) {
        e.preventDefault();
        runChunkedImport();
    });

    $('#eiCompany').on('change', function () {
        $('#eiSampleBtn').attr('href', templateBase + '?company_id=' + encodeURIComponent(this.value));
    });
})(jQuery);
</script>
@endpush
