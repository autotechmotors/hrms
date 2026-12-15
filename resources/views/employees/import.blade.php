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
                        <div class="ei-drop-icon">
                            <x-i name="dl" :size="22" />
                        </div>
                        <div class="ei-drop-copy">
                            <b id="eiFileTitle">{{ __('Click to choose spreadsheet or drag & drop here') }}</b>
                            <small id="eiFileMeta">{{ __('Accepted formats: .xlsx, .xls, .csv (max 5 MB, up to 500 rows per batch)') }}</small>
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
                <div class="tw ei-preview-scroll">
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
                            <span class="ei-chip is-opt">blood_group</span>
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
                            <span class="ei-chip is-opt">ifsc</span>
                            <span class="ei-chip is-opt">branch</span>
                            <span class="ei-chip is-opt">effective_from</span>
                        </div>
                    </div>

                    @if($departments->isNotEmpty() || $types->isNotEmpty() || $statuses->isNotEmpty() || ($roles ?? collect())->isNotEmpty())
                        <div class="ei-col-group">
                            <small>{{ __('Valid Full Names (Departments, Categories, Statuses & Roles)') }}</small>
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
        'chooseMeta' => __('Accepted formats: .xlsx, .xls, .csv (max 5 MB, up to 500 rows per batch)'),
        'readyMeta' => __('Ready to preview or import'),
        'checking' => __('Checking file...'),
        'importing' => __('Importing...'),
        'previewTitle' => __('Preview rows'),
        'importedTitle' => __('Imported summary'),
        'checkedTitle' => __('Rows checked'),
        'checkedSub' => __('Fix the highlighted error rows and try again.'),
        'employeeBase' => url('employees'),
        'templateBase' => route('employees.import.template'),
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
    var previewBody = $('#eiPreviewBody');
    var templateBase = txt.templateBase;
    var busy = false;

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

    function renderRows(rows, savedList) {
        previewBody.empty();
        if (!rows || !rows.length) {
            previewCard.prop('hidden', true);
            return;
        }
        var savedMap = {};
        (savedList || []).forEach(function (item) {
            savedMap[String(item.code || '').toUpperCase()] = item;
        });

        rows.forEach(function (r) {
            var hasErr = r.errors && r.errors.length > 0;
            var isUpdate = r.action === 'update';
            var actionBadge = isUpdate
                ? '<span class="b wn">Update</span>'
                : '<span class="b ok">New</span>';
            var saved = savedMap[String(r.employee_id || '').toUpperCase()];
            var nameHtml = saved
                ? '<a class="ei-emp-link" href="' + esc(txt.employeeBase + '/' + saved.id) + '">' + esc(r.full_name) + '</a>'
                : esc(r.full_name || '—');
            var statusHtml = hasErr
                ? '<span class="b er" title="' + esc(r.errors.join(', ')) + '">Error</span>'
                : (saved ? '<span class="b ok">Saved</span>' : '<span class="b ok">Ready</span>');
            var salaryText = r.salary !== null && r.salary !== undefined && r.salary !== ''
                ? '₹' + Number(r.salary).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
                : '—';

            previewBody.append(
                '<tr class="' + (hasErr ? 'is-err' : '') + '">'
                + '<td>' + esc(r.row) + '</td>'
                + '<td>' + actionBadge + '</td>'
                + '<td><b>' + esc(r.employee_id) + '</b></td>'
                + '<td>' + nameHtml + '</td>'
                + '<td>' + esc(r.department || '—') + '</td>'
                + '<td>' + esc(r.salary_type || '—') + '</td>'
                + '<td>' + esc(salaryText) + '</td>'
                + '<td>' + esc(r.bank || '—') + '</td>'
                + '<td>' + esc(r.blood_group || '—') + '</td>'
                + '<td>' + statusHtml + '</td>'
                + '</tr>'
            );
        });
        previewCard.prop('hidden', false);
    }

    function sendImport(dryRun) {
        if (busy || !fileInput.files || !fileInput.files.length) return;
        busy = true;
        clearFeedback();
        previewBtn.prop('disabled', true);
        submitBtn.prop('disabled', true);
        var originalSubmitText = submitBtn.html();
        var originalPreviewText = previewBtn.html();
        (dryRun ? previewBtn : submitBtn).text(dryRun ? txt.checking : txt.importing);

        var fd = new FormData(form[0]);
        fd.set('dry_run', dryRun ? '1' : '0');

        $.ajax({
            url: form.attr('action'),
            method: 'POST',
            data: fd,
            processData: false,
            contentType: false,
            dataType: 'json',
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        }).done(function (res) {
            feedback.prop('hidden', false);
            banner.prop('hidden', false).addClass('is-ok').html(
                '<b>' + esc(res.message || 'Done') + '</b>'
                + (dryRun ? ' <span>Click <b>Import &amp; update now</b> to apply these changes.</span>' : '')
            );
            $('#eiPreviewTitle').text(dryRun ? txt.previewTitle : txt.importedTitle);
            $('#eiPreviewSub').text((res.created || 0) + ' new · ' + (res.updated || 0) + ' existing update');
            $('#eiGoEmployees').prop('hidden', !!dryRun);
            renderRows(res.preview || [], res.saved || []);
            if (window.toast && res.message) {
                window.toast(res.message, 'ok');
            }
        }).fail(function (xhr) {
            var json = xhr.responseJSON || {};
            var errs = json.errors;
            var list = Array.isArray(errs)
                ? errs
                : (errs && typeof errs === 'object' ? Object.values(errs).flat() : [json.message || 'Import failed.']);

            feedback.prop('hidden', false);
            errorBox.prop('hidden', false);
            list.forEach(function (err) {
                errorList.append('<li>' + esc(err) + '</li>');
            });
            if (json.preview && json.preview.length) {
                $('#eiPreviewTitle').text(txt.checkedTitle);
                $('#eiPreviewSub').text(txt.checkedSub);
                $('#eiGoEmployees').prop('hidden', true);
                renderRows(json.preview, []);
            }
            if (window.toast) {
                window.toast(json.message || 'Please fix the errors in your spreadsheet.', 'er');
            }
        }).always(function () {
            busy = false;
            previewBtn.html(originalPreviewText).prop('disabled', !(fileInput.files && fileInput.files.length));
            submitBtn.html(originalSubmitText).prop('disabled', !(fileInput.files && fileInput.files.length));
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
        previewCard.prop('hidden', true);
        setFileUI(dropped);
    });

    fileInput.addEventListener('change', function () {
        clearFeedback();
        previewCard.prop('hidden', true);
        setFileUI(this.files && this.files[0] ? this.files[0] : null);
    });

    clearBtn.addEventListener('click', function (e) {
        e.stopPropagation();
        fileInput.value = '';
        clearFeedback();
        previewCard.prop('hidden', true);
        setFileUI(null);
    });

    previewBtn.on('click', function () { sendImport(true); });
    form.on('submit', function (e) {
        e.preventDefault();
        sendImport(false);
    });

    $('#eiCompany').on('change', function () {
        $('#eiSampleBtn').attr('href', templateBase + '?company_id=' + encodeURIComponent(this.value));
    });
})(jQuery);
</script>
@endpush
