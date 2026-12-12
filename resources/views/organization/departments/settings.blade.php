@extends('layouts.app')
@section('title', __('Department Settings'))
@section('crumb', __('Department Settings'))
@section('content')
    <div class="ph">
        <div>
            <x-back :href="route('departments.index')" :label="__('Departments')" />
            <h1>{{ __('Department Settings') }}</h1>
            <p>{{ __('Configure Employee ID pattern rules, dynamic departments, fallback behavior, and safe bulk synchronization.') }}</p>
        </div>
        <div class="ac">
            @if($canEdit)
                <button class="btn" type="button" id="dsBootstrapBtn" data-url="{{ route('departments.settings.bootstrap') }}">
                    <x-i name="reset" :size="14" />{{ __('Initialize AT / AUT Defaults') }}
                </button>
            @endif
            @if($canCreate)
                <button class="btn pr" type="button" data-bs-toggle="modal" data-bs-target="#dsDeptModal" id="dsAddDeptBtn">
                    <x-i name="plus" :size="14" />{{ __('New Department') }}
                </button>
            @endif
        </div>
    </div>

    <div class="g c4 mb-3">
        <section class="card st-stat">
            <small>{{ __('Active departments') }}</small>
            <b>{{ $departments->where('is_active', true)->count() }} / {{ $departments->count() }}</b>
            <span>{{ __('Available for manual or automatic placement') }}</span>
        </section>
        <section class="card st-stat">
            <small>{{ __('Active mapping rules') }}</small>
            <b>{{ $rules->where('is_active', true)->count() }} / {{ $rules->count() }}</b>
            <span>{{ __('Database-driven prefix & pattern rules') }}</span>
        </section>
        <section class="card st-stat">
            <small>{{ __('Ready to sync') }}</small>
            <b id="dsKpiReady">{{ $preview['counts']['ready'] }}</b>
            <span>{{ __('Employees matching a different department rule') }}</span>
        </section>
        <section class="card st-stat">
            <small>{{ __('Unmatched / Missing') }}</small>
            <b id="dsKpiUnmatched">{{ $preview['counts']['unmatched'] }}</b>
            <span>{{ __('Manual overrides protected:') }} <span id="dsKpiManual">{{ $preview['counts']['manual_skipped'] }}</span></span>
        </section>
    </div>

    <div class="g c2 mb-3">
        <section class="card">
            <header>
                <div>
                    <h3>{{ __('Auto-Assignment & Fallback') }}</h3>
                    <p>{{ __('Control default department fallback and automatic assignment triggers') }}</p>
                </div>
            </header>
            <form class="cb" id="dsSettingsForm" method="post" action="{{ route('departments.settings.update') }}">
                @csrf
                @method('put')
                <div class="mb-3">
                    <label class="form-label" for="default_department_id">{{ __('Default / Fallback department (for unmatched IDs)') }}</label>
                    <select class="form-select" name="default_department_id" id="default_department_id" @disabled(! $canEdit)>
                        <option value="">{{ __('No fallback (keep current / require manual selection)') }}</option>
                        @foreach($departments as $dept)
                            <option value="{{ $dept->id }}" @selected((int) old('default_department_id', $setting->default_department_id ?? 0) === (int) $dept->id)>
                                {{ $dept->name }} ({{ $dept->code }})@if(! $dept->is_active) — {{ __('Inactive') }}@endif
                            </option>
                        @endforeach
                    </select>
                    <div class="form-text">{{ __('Used automatically when an Employee ID does not match any active pattern rule.') }}</div>
                </div>

                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" name="auto_assign_department_on_create" value="1" id="autoAssignCreate" @checked(old('auto_assign_department_on_create', $setting->auto_assign_department_on_create)) @disabled(! $canEdit)>
                    <label class="form-check-label" for="autoAssignCreate">{{ __('Auto-assign department when creating or importing employees') }}</label>
                </div>

                <div class="form-check form-switch mb-3">
                    <input class="form-check-input" type="checkbox" name="auto_assign_department_on_code_update" value="1" id="autoAssignUpdate" @checked(old('auto_assign_department_on_code_update', $setting->auto_assign_department_on_code_update)) @disabled(! $canEdit)>
                    <label class="form-check-label" for="autoAssignUpdate">{{ __('Auto-reassign department when Employee ID is changed (unless manually locked)') }}</label>
                </div>

                @if($canEdit)
                    <div class="d-flex justify-content-end">
                        <button class="btn pr" type="submit">{{ __('Save settings') }}</button>
                    </div>
                @endif
            </form>
        </section>

        <section class="card">
            <header>
                <div>
                    <h3>{{ __('Employee ID Pattern Tester') }}</h3>
                    <p>{{ __('Test how any Employee ID resolves against the current active rules') }}</p>
                </div>
            </header>
            <div class="cb">
                <div class="d-flex gap-2 mb-3">
                    <input type="text" class="form-control" id="dsTestCode" placeholder="{{ __('e.g. AT7D001, AUTO003, ATCAD012, ATB001') }}" autocomplete="off">
                    <button class="btn" type="button" id="dsTestBtn" data-url="{{ route('departments.settings.test-match') }}">{{ __('Check') }}</button>
                </div>
                <div id="dsTestResult" class="ef-code-note mb-0">
                    {{ __('Enter an Employee ID above to preview the normalized code, matched rule, and resulting department.') }}
                </div>
            </div>
        </section>
    </div>

    @if(! empty($preview['missing_prefix_groups']) || $preview['counts']['missing_department'] > 0)
        <section class="card mb-3" id="dsGapBanner">
            <header>
                <div>
                    <h3>{{ __('Unmatched Prefix Patterns & Missing Departments') }}</h3>
                    <p>{{ __('Existing Employee IDs that currently have no active mapping rule or are missing a department') }}</p>
                </div>
            </header>
            <div class="cb">
                <div class="d-flex flex-wrap gap-2">
                    @foreach($preview['missing_prefix_groups'] as $gap)
                        <div class="border rounded px-3 py-2 d-flex align-items-center gap-3 bg-light">
                            <div>
                                <strong>{{ $gap['pattern'] }}</strong>
                                <div class="small text-muted">{{ $gap['count'] }} {{ \Illuminate\Support\Str::plural('employee', $gap['count']) }} ({{ implode(', ', $gap['sample_codes']) }})</div>
                            </div>
                            @if($canCreate)
                                @php
                                    $parts = explode('+', $gap['pattern']);
                                    $suggestedPrefix = trim($parts[0] ?? '');
                                    $suggestedPattern = trim($parts[1] ?? ($parts[0] ?? ''));
                                    if (count($parts) === 1) {
                                        $suggestedPrefix = '';
                                    }
                                @endphp
                                <button
                                    type="button"
                                    class="btn sm"
                                    data-quick-dept
                                    data-prefix="{{ $suggestedPrefix }}"
                                    data-pattern="{{ $suggestedPattern }}"
                                >{{ __('Create Dept + Rule') }}</button>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </section>
    @endif

    <section class="card mb-3" id="dsRulesSection">
        <header class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h3>{{ __('Employee ID → Department Mapping Rules') }}</h3>
                <p>{{ __('Rules match normalized uppercase IDs dynamically. Longer prefix + code patterns take precedence automatically.') }}</p>
            </div>
            <div class="d-flex align-items-center gap-2">
                <input type="search" class="form-control form-control-sm" id="dsRuleSearch" placeholder="{{ __('Filter rules...') }}" style="width:200px">
                @if($canEdit)
                    <button class="btn pr sm" type="button" data-bs-toggle="modal" data-bs-target="#dsRuleModal" id="dsAddRuleBtn">
                        <x-i name="plus" :size="14" />{{ __('Add Rule') }}
                    </button>
                @endif
            </div>
        </header>
        <div class="tw">
            <table>
                <thead>
                    <tr>
                        <th>{{ __('Pattern') }}</th>
                        <th>{{ __('Prefix') }}</th>
                        <th>{{ __('Dept Code') }}</th>
                        <th>{{ __('Example ID') }}</th>
                        <th>{{ __('Assigned Department') }}</th>
                        <th>{{ __('Priority') }}</th>
                        <th>{{ __('Status') }}</th>
                        <th class="text-end">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody id="dsRulesBody">
                    @forelse($rules as $rule)
                        <tr data-rule-search="{{ strtolower($rule->patternLabel().' '.($rule->department?->name ?? '')) }}">
                            <td><strong>{{ $rule->patternLabel() }}</strong></td>
                            <td><code>{{ $rule->prefix !== '' ? $rule->prefix : '—' }}</code></td>
                            <td><code>{{ $rule->code_pattern }}</code></td>
                            <td><code>{{ $rule->exampleCode() }}</code></td>
                            <td>
                                {{ $rule->department?->name ?? '—' }}
                                @if($rule->department && ! $rule->department->is_active)
                                    <span class="b er">{{ __('Dept Inactive') }}</span>
                                @endif
                            </td>
                            <td>{{ $rule->priority }}</td>
                            <td>
                                <span class="b {{ $rule->is_active ? 'ok' : '' }}">{{ $rule->is_active ? __('Active') : __('Inactive') }}</span>
                            </td>
                            <td class="text-end">
                                @if($canEdit)
                                    <div class="d-inline-flex gap-1">
                                        <button
                                            type="button"
                                            class="btn sm"
                                            data-edit-rule
                                            data-url="{{ route('departments.settings.rules.update', $rule) }}"
                                            data-prefix="{{ $rule->prefix }}"
                                            data-pattern="{{ $rule->code_pattern }}"
                                            data-department-id="{{ $rule->department_id }}"
                                            data-priority="{{ $rule->priority }}"
                                            data-active="{{ $rule->is_active ? '1' : '0' }}"
                                            data-notes="{{ $rule->notes }}"
                                        >{{ __('Edit') }}</button>
                                        <button
                                            type="button"
                                            class="btn sm"
                                            data-delete-rule
                                            data-url="{{ route('departments.settings.rules.destroy', $rule) }}"
                                            data-label="{{ $rule->patternLabel() }}"
                                        >{{ __('Delete') }}</button>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">{{ __('No mapping rules configured yet. Click "Add Rule" or "Initialize AT / AUT Defaults".') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="card mb-3" id="dsDepartmentsSection">
        <header class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h3>{{ __('Departments Directory') }}</h3>
                <p>{{ __('Create new departments, edit names/codes, or activate/deactivate existing departments') }}</p>
            </div>
        </header>
        <div class="tw">
            <table>
                <thead>
                    <tr>
                        <th>{{ __('Department') }}</th>
                        <th>{{ __('Code') }}</th>
                        <th>{{ __('Employees') }}</th>
                        <th>{{ __('Rules') }}</th>
                        <th>{{ __('Status') }}</th>
                        <th class="text-end">{{ __('Actions') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($departments as $dept)
                        <tr>
                            <td>
                                <strong>{{ $dept->name }}</strong>
                                @if((int) ($setting->default_department_id ?? 0) === (int) $dept->id)
                                    <span class="b ok">{{ __('Default Fallback') }}</span>
                                @endif
                                @if($dept->description)
                                    <div class="small text-muted">{{ $dept->description }}</div>
                                @endif
                            </td>
                            <td><code>{{ $dept->code }}</code></td>
                            <td>{{ (int) $dept->employees_count }}</td>
                            <td>{{ (int) $dept->assignment_rules_count }}</td>
                            <td><span class="b {{ $dept->is_active ? 'ok' : '' }}">{{ $dept->is_active ? __('Active') : __('Inactive') }}</span></td>
                            <td class="text-end">
                                @if($canEdit)
                                    <div class="d-inline-flex gap-1">
                                        <button
                                            type="button"
                                            class="btn sm"
                                            data-edit-dept
                                            data-url="{{ route('departments.settings.departments.update', $dept) }}"
                                            data-name="{{ $dept->name }}"
                                            data-code="{{ $dept->code }}"
                                            data-description="{{ $dept->description }}"
                                            data-active="{{ $dept->is_active ? '1' : '0' }}"
                                        >{{ __('Edit') }}</button>
                                        <button
                                            type="button"
                                            class="btn sm"
                                            data-toggle-dept
                                            data-url="{{ route('departments.settings.departments.toggle', $dept) }}"
                                            data-name="{{ $dept->name }}"
                                        >{{ $dept->is_active ? __('Deactivate') : __('Activate') }}</button>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    <section class="card" id="dsSyncSection">
        <header class="d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <h3>{{ __('Sync / Reassign Departments') }}</h3>
                <p>{{ __('Scan employees, review mismatches before applying, and protect manually assigned departments unless confirmed.') }}</p>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <label class="form-check form-check-inline mb-0 small">
                    <input class="form-check-input" type="checkbox" id="dsIncludeManual">
                    <span class="form-check-label">{{ __('Include manual overrides') }}</span>
                </label>
                <label class="form-check form-check-inline mb-0 small">
                    <input class="form-check-input" type="checkbox" id="dsApplyFallback">
                    <span class="form-check-label">{{ __('Use fallback for unmatched') }}</span>
                </label>
                <button class="btn" type="button" id="dsScanBtn" data-url="{{ route('departments.settings.sync-preview') }}">
                    <x-i name="reset" :size="14" />{{ __('Scan & Preview') }}
                </button>
                @if($canEdit)
                    <button class="btn pr" type="button" id="dsApplySyncBtn" data-url="{{ route('departments.settings.sync-apply') }}">
                        <x-i name="check" :size="14" />{{ __('Confirm & Apply Sync') }}
                    </button>
                @endif
            </div>
        </header>
        <div class="cb pb-2">
            <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-2">
                <div class="d-flex flex-wrap gap-2 small" id="dsSyncStats">
                    <span class="b wn">{{ __('Ready:') }} <strong id="dsStatReady">{{ $preview['counts']['ready'] }}</strong></span>
                    <span class="b">{{ __('Manual skipped:') }} <strong id="dsStatManual">{{ $preview['counts']['manual_skipped'] }}</strong></span>
                    <span class="b ok">{{ __('Unchanged:') }} <strong id="dsStatUnchanged">{{ $preview['counts']['unchanged'] }}</strong></span>
                    <span class="b er">{{ __('Unmatched:') }} <strong id="dsStatUnmatched">{{ $preview['counts']['unmatched'] }}</strong></span>
                </div>
                <div class="d-flex gap-2">
                    <select class="form-select form-select-sm" id="dsPreviewFilter" style="width:190px">
                        <option value="changes">{{ __('Only Changes & Unmatched') }}</option>
                        <option value="all">{{ __('All Employees') }}</option>
                        <option value="unmatched">{{ __('Unmatched Only') }}</option>
                        <option value="manual_skipped">{{ __('Manual Overrides Only') }}</option>
                    </select>
                </div>
            </div>
        </div>
        <div class="tw">
            <table>
                <thead>
                    <tr>
                        <th style="width:36px"><input type="checkbox" id="dsSelectAll" checked></th>
                        <th>{{ __('Employee ID') }}</th>
                        <th>{{ __('Name') }}</th>
                        <th>{{ __('Current Dept') }}</th>
                        <th>{{ __('Matched Rule') }}</th>
                        <th>{{ __('Target Dept') }}</th>
                        <th>{{ __('Status') }}</th>
                    </tr>
                </thead>
                <tbody id="dsSyncBody"></tbody>
            </table>
        </div>
    </section>

    @if($canCreate || $canEdit)
        <div class="modal fade" id="dsDeptModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" id="dsDeptForm">
                    <div class="modal-header">
                        <h5 class="modal-title" id="dsDeptModalTitle">{{ __('New Department') }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" id="dsDeptAction" value="{{ route('departments.settings.departments.store') }}">
                        <input type="hidden" id="dsDeptMethod" value="POST">
                        <div class="g c2 mb-3">
                            <div>
                                <label class="form-label" for="dsDeptName">{{ __('Department Name') }}</label>
                                <input type="text" class="form-control" id="dsDeptName" name="name" required maxlength="120">
                            </div>
                            <div>
                                <label class="form-label" for="dsDeptCode">{{ __('Department Code') }}</label>
                                <input type="text" class="form-control" id="dsDeptCode" name="code" required maxlength="40">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="dsDeptDesc">{{ __('Description') }}</label>
                            <textarea class="form-control" id="dsDeptDesc" name="description" rows="2" maxlength="500"></textarea>
                        </div>
                        <div class="g c2 mb-3" id="dsDeptRuleQuickWrap" hidden>
                            <div>
                                <label class="form-label" for="dsDeptRulePrefix">{{ __('Auto-Rule Prefix') }}</label>
                                <input type="text" class="form-control" id="dsDeptRulePrefix" name="rule_prefix" maxlength="20">
                            </div>
                            <div>
                                <label class="form-label" for="dsDeptRulePattern">{{ __('Auto-Rule Code') }}</label>
                                <input type="text" class="form-control" id="dsDeptRulePattern" name="rule_pattern" maxlength="40">
                            </div>
                        </div>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="dsDeptActive" name="is_active" value="1" checked>
                            <label class="form-check-label" for="dsDeptActive">{{ __('Active') }}</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button type="submit" class="btn pr">{{ __('Save Department') }}</button>
                    </div>
                </form>
            </div>
        </div>

        <div class="modal fade" id="dsRuleModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" id="dsRuleForm">
                    <div class="modal-header">
                        <h5 class="modal-title" id="dsRuleModalTitle">{{ __('Add Mapping Rule') }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <input type="hidden" id="dsRuleAction" value="{{ route('departments.settings.rules.store') }}">
                        <input type="hidden" id="dsRuleMethod" value="POST">
                        <div class="g c2 mb-3">
                            <div>
                                <label class="form-label" for="dsRulePrefix">{{ __('Employee Prefix') }}</label>
                                <input type="text" class="form-control" id="dsRulePrefix" name="prefix" placeholder="e.g. AT or AUT" maxlength="20">
                                <div class="form-text">{{ __('Leave blank to match without company prefix') }}</div>
                            </div>
                            <div>
                                <label class="form-label" for="dsRulePattern">{{ __('Department Code Pattern') }}</label>
                                <input type="text" class="form-control" id="dsRulePattern" name="code_pattern" placeholder="e.g. 7D, O, B, CAD" required maxlength="40">
                            </div>
                        </div>
                        <div class="g c2 mb-3">
                            <div>
                                <label class="form-label" for="dsRuleDept">{{ __('Target Department') }}</label>
                                <select class="form-select" id="dsRuleDept" name="department_id" required>
                                    <option value="">{{ __('Select department') }}</option>
                                    @foreach($departments as $dept)
                                        <option value="{{ $dept->id }}">{{ $dept->name }} ({{ $dept->code }})@if(! $dept->is_active) — {{ __('Inactive') }}@endif</option>
                                    @endforeach
                                </select>
                            </div>
                            <div>
                                <label class="form-label" for="dsRulePriority">{{ __('Priority (lower = first)') }}</label>
                                <input type="number" class="form-control" id="dsRulePriority" name="priority" value="50" min="1" max="9999">
                            </div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="dsRuleNotes">{{ __('Notes (optional)') }}</label>
                            <input type="text" class="form-control" id="dsRuleNotes" name="notes" maxlength="255">
                        </div>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="dsRuleActive" name="is_active" value="1" checked>
                            <label class="form-check-label" for="dsRuleActive">{{ __('Rule active') }}</label>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button type="submit" class="btn pr">{{ __('Save Rule') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
@endsection

@push('scripts')
<script>
(function ($) {
    const csrf = $('meta[name="csrf-token"]').attr('content') || '';
    let previewData = @json($preview);

    function toastMsg(msg, kind) {
        if (window.toast) window.toast(msg, kind || 'ok');
    }

    function errMsg(xhr, fallback) {
        const json = xhr && xhr.responseJSON;
        if (json && json.errors) {
            const firstKey = Object.keys(json.errors)[0];
            if (firstKey && json.errors[firstKey][0]) return json.errors[firstKey][0];
        }
        return (json && json.message) ? json.message : fallback;
    }

    $('#dsSettingsForm').on('submit', function (e) {
        e.preventDefault();
        const form = $(this);
        $.ajax({
            url: form.attr('action'),
            method: 'PUT',
            dataType: 'json',
            headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            data: {
                default_department_id: $('#default_department_id').val(),
                auto_assign_department_on_create: $('#autoAssignCreate').is(':checked') ? 1 : 0,
                auto_assign_department_on_code_update: $('#autoAssignUpdate').is(':checked') ? 1 : 0
            }
        }).done(function (res) {
            toastMsg(res.message || @json(__('Settings saved.')));
        }).fail(function (xhr) {
            toastMsg(errMsg(xhr, @json(__('Could not save settings.'))), 'er');
        });
    });

    $('#dsBootstrapBtn').on('click', function () {
        const btn = $(this).prop('disabled', true);
        $.ajax({
            url: btn.data('url'),
            method: 'POST',
            dataType: 'json',
            headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }
        }).done(function (res) {
            toastMsg(res.message || @json(__('Defaults initialized.')));
            window.setTimeout(() => window.location.reload(), 500);
        }).fail(function (xhr) {
            btn.prop('disabled', false);
            toastMsg(errMsg(xhr, @json(__('Could not initialize defaults.'))), 'er');
        });
    });

    function runTestMatch() {
        const code = String($('#dsTestCode').val() || '').trim();
        const box = $('#dsTestResult');
        if (!code) {
            box.text(@json(__('Enter an Employee ID above to preview the normalized code, matched rule, and resulting department.')));
            return;
        }
        $.ajax({
            url: $('#dsTestBtn').data('url'),
            method: 'POST',
            dataType: 'json',
            headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            data: { employee_code: code }
        }).done(function (res) {
            if (res.matched && res.department_name) {
                box.html('<strong>' + $('<div>').text(res.normalized_code).html() + '</strong> &rarr; <span class="b ok">' + $('<div>').text(res.department_name).html() + '</span> <span class="small text-muted ms-1">(' + $('<div>').text(res.pattern_label).html() + ')</span>');
            } else if (res.is_fallback && res.department_name) {
                box.html('<strong>' + $('<div>').text(res.normalized_code).html() + '</strong> &rarr; <span class="b wn">' + $('<div>').text(res.department_name).html() + '</span> <span class="small text-muted ms-1">(' + @json(__('No rule matched — Fallback department')) + ')</span>');
            } else {
                box.html('<strong>' + $('<div>').text(res.normalized_code).html() + '</strong> &rarr; <span class="b er">' + @json(__('Unmatched (no rule or fallback configured)')) + '</span>');
            }
        });
    }
    $('#dsTestBtn').on('click', runTestMatch);
    $('#dsTestCode').on('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); runTestMatch(); } });

    $('#dsRuleSearch').on('input', function () {
        const term = String($(this).val() || '').trim().toLowerCase();
        $('#dsRulesBody tr[data-rule-search]').each(function () {
            const hay = this.getAttribute('data-rule-search') || '';
            $(this).toggle(!term || hay.includes(term));
        });
    });

    // Department Modal Handlers
    const deptModalEl = document.getElementById('dsDeptModal');
    const deptModal = deptModalEl && window.bootstrap ? bootstrap.Modal.getOrCreateInstance(deptModalEl) : null;

    $('#dsAddDeptBtn').on('click', function () {
        $('#dsDeptModalTitle').text(@json(__('New Department')));
        $('#dsDeptAction').val(@json(route('departments.settings.departments.store')));
        $('#dsDeptMethod').val('POST');
        $('#dsDeptName, #dsDeptCode, #dsDeptDesc, #dsDeptRulePrefix, #dsDeptRulePattern').val('');
        $('#dsDeptRuleQuickWrap').prop('hidden', true);
        $('#dsDeptActive').prop('checked', true);
    });

    $(document).on('click', '[data-quick-dept]', function () {
        const btn = $(this);
        $('#dsDeptModalTitle').text(@json(__('Create Missing Department & Rule')));
        $('#dsDeptAction').val(@json(route('departments.settings.departments.store')));
        $('#dsDeptMethod').val('POST');
        $('#dsDeptName, #dsDeptCode, #dsDeptDesc').val('');
        $('#dsDeptRulePrefix').val(btn.data('prefix') || '');
        $('#dsDeptRulePattern').val(btn.data('pattern') || '');
        $('#dsDeptCode').val(btn.data('pattern') || '');
        $('#dsDeptRuleQuickWrap').prop('hidden', false);
        $('#dsDeptActive').prop('checked', true);
        if (deptModal) deptModal.show();
    });

    $(document).on('click', '[data-edit-dept]', function () {
        const btn = $(this);
        $('#dsDeptModalTitle').text(@json(__('Edit Department')));
        $('#dsDeptAction').val(btn.data('url'));
        $('#dsDeptMethod').val('PUT');
        $('#dsDeptName').val(btn.data('name') || '');
        $('#dsDeptCode').val(btn.data('code') || '');
        $('#dsDeptDesc').val(btn.data('description') || '');
        $('#dsDeptRulePrefix, #dsDeptRulePattern').val('');
        $('#dsDeptRuleQuickWrap').prop('hidden', true);
        $('#dsDeptActive').prop('checked', String(btn.data('active')) === '1');
        if (deptModal) deptModal.show();
    });

    $('#dsDeptForm').on('submit', function (e) {
        e.preventDefault();
        $.ajax({
            url: $('#dsDeptAction').val(),
            method: $('#dsDeptMethod').val(),
            dataType: 'json',
            headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            data: {
                name: $('#dsDeptName').val(),
                code: $('#dsDeptCode').val(),
                description: $('#dsDeptDesc').val(),
                is_active: $('#dsDeptActive').is(':checked') ? 1 : 0,
                rule_prefix: $('#dsDeptRulePrefix').val(),
                rule_pattern: $('#dsDeptRulePattern').val()
            }
        }).done(function (res) {
            toastMsg(res.message || @json(__('Department saved.')));
            if (deptModal) deptModal.hide();
            window.setTimeout(() => window.location.reload(), 450);
        }).fail(function (xhr) {
            toastMsg(errMsg(xhr, @json(__('Could not save department.'))), 'er');
        });
    });

    $(document).on('click', '[data-toggle-dept]', function () {
        const btn = $(this);
        $.ajax({
            url: btn.data('url'),
            method: 'PATCH',
            dataType: 'json',
            headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }
        }).done(function (res) {
            toastMsg(res.message || @json(__('Updated.')));
            window.setTimeout(() => window.location.reload(), 400);
        }).fail(function (xhr) {
            toastMsg(errMsg(xhr, @json(__('Could not update department status.'))), 'er');
        });
    });

    // Mapping Rule Modal Handlers
    const ruleModalEl = document.getElementById('dsRuleModal');
    const ruleModal = ruleModalEl && window.bootstrap ? bootstrap.Modal.getOrCreateInstance(ruleModalEl) : null;

    $('#dsAddRuleBtn').on('click', function () {
        $('#dsRuleModalTitle').text(@json(__('Add Mapping Rule')));
        $('#dsRuleAction').val(@json(route('departments.settings.rules.store')));
        $('#dsRuleMethod').val('POST');
        $('#dsRulePrefix, #dsRulePattern, #dsRuleNotes').val('');
        $('#dsRuleDept').val('');
        $('#dsRulePriority').val('50');
        $('#dsRuleActive').prop('checked', true);
    });

    $(document).on('click', '[data-edit-rule]', function () {
        const btn = $(this);
        $('#dsRuleModalTitle').text(@json(__('Edit Mapping Rule')));
        $('#dsRuleAction').val(btn.data('url'));
        $('#dsRuleMethod').val('PUT');
        $('#dsRulePrefix').val(btn.data('prefix') || '');
        $('#dsRulePattern').val(btn.data('pattern') || '');
        $('#dsRuleDept').val(btn.data('department-id') || '');
        $('#dsRulePriority').val(btn.data('priority') || '50');
        $('#dsRuleNotes').val(btn.data('notes') || '');
        $('#dsRuleActive').prop('checked', String(btn.data('active')) === '1');
        if (ruleModal) ruleModal.show();
    });

    $('#dsRuleForm').on('submit', function (e) {
        e.preventDefault();
        $.ajax({
            url: $('#dsRuleAction').val(),
            method: $('#dsRuleMethod').val(),
            dataType: 'json',
            headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
            data: {
                prefix: $('#dsRulePrefix').val(),
                code_pattern: $('#dsRulePattern').val(),
                department_id: $('#dsRuleDept').val(),
                priority: $('#dsRulePriority').val(),
                notes: $('#dsRuleNotes').val(),
                is_active: $('#dsRuleActive').is(':checked') ? 1 : 0
            }
        }).done(function (res) {
            toastMsg(res.message || @json(__('Rule saved.')));
            if (ruleModal) ruleModal.hide();
            window.setTimeout(() => window.location.reload(), 450);
        }).fail(function (xhr) {
            toastMsg(errMsg(xhr, @json(__('Could not save mapping rule.'))), 'er');
        });
    });

    $(document).on('click', '[data-delete-rule]', function () {
        const btn = $(this);
        const label = btn.data('label') || '';
        const doDelete = function () {
            $.ajax({
                url: btn.data('url'),
                method: 'DELETE',
                dataType: 'json',
                headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }
            }).done(function (res) {
                toastMsg(res.message || @json(__('Rule removed.')));
                window.setTimeout(() => window.location.reload(), 400);
            }).fail(function (xhr) {
                toastMsg(errMsg(xhr, @json(__('Could not delete rule.'))), 'er');
            });
        };
        if (window.askConfirm) {
            window.askConfirm(@json(__('Delete mapping rule')) + ' "' + label + '"?', { label: @json(__('Delete')), danger: true })
                .then(function (ok) { if (ok) doDelete(); });
        } else {
            doDelete();
        }
    });

    // Sync Preview & Apply
    function esc(text) {
        return $('<div>').text(text == null ? '' : String(text)).html();
    }

    function statusBadge(row) {
        if (row.status === 'ready') return '<span class="b wn">' + @json(__('Update Ready')) + '</span>';
        if (row.status === 'manual_override_ready') return '<span class="b wn">' + @json(__('Manual Override (Confirmed)')) + '</span>';
        if (row.status === 'fallback_ready') return '<span class="b wn">' + @json(__('Fallback Ready')) + '</span>';
        if (row.status === 'manual_skipped') return '<span class="b">' + @json(__('Manual Lock (Skipped)')) + '</span>';
        if (row.status === 'unmatched') return '<span class="b er">' + @json(__('Unmatched')) + '</span>';
        return '<span class="b ok">' + @json(__('Synced')) + '</span>';
    }

    function renderSync(data) {
        previewData = data;
        const c = data.counts || {};
        $('#dsStatReady, #dsKpiReady').text(c.ready || 0);
        $('#dsStatManual, #dsKpiManual').text(c.manual_skipped || 0);
        $('#dsStatUnchanged').text(c.unchanged || 0);
        $('#dsStatUnmatched, #dsKpiUnmatched').text(c.unmatched || 0);

        const filter = $('#dsPreviewFilter').val() || 'changes';
        const rows = (data.rows || []).filter(function (r) {
            if (filter === 'changes') return r.status !== 'unchanged';
            if (filter === 'unmatched') return r.status === 'unmatched';
            if (filter === 'manual_skipped') return r.status === 'manual_skipped';
            return true;
        });

        const body = $('#dsSyncBody');
        if (!rows.length) {
            body.html('<tr><td colspan="7" class="text-center text-muted py-4">' + @json(__('No matching employees for this filter.')) + '</td></tr>');
            return;
        }

        const html = rows.map(function (r) {
            const actionable = r.status === 'ready' || r.status === 'manual_override_ready' || r.status === 'fallback_ready';
            const checkbox = actionable
                ? '<input type="checkbox" class="ds-sync-cb" value="' + r.id + '"' + (r.selected_by_default ? ' checked' : '') + '>'
                : '';
            return '<tr>'
                + '<td>' + checkbox + '</td>'
                + '<td><code>' + esc(r.employee_code) + '</code></td>'
                + '<td>' + esc(r.full_name) + (r.is_manual ? ' <span class="badge bg-secondary ms-1">' + @json(__('Manual')) + '</span>' : '') + '</td>'
                + '<td>' + esc(r.current_department) + '</td>'
                + '<td><code>' + esc(r.matched_pattern) + '</code></td>'
                + '<td><strong>' + esc(r.target_department) + '</strong></td>'
                + '<td>' + statusBadge(r) + '</td>'
                + '</tr>';
        }).join('');

        body.html(html);
    }

    function scanSync() {
        $.getJSON($('#dsScanBtn').data('url'), {
            include_manual: $('#dsIncludeManual').is(':checked') ? 1 : 0,
            apply_fallback: $('#dsApplyFallback').is(':checked') ? 1 : 0
        }).done(function (res) {
            renderSync(res);
        }).fail(function (xhr) {
            toastMsg(errMsg(xhr, @json(__('Could not scan employees.'))), 'er');
        });
    }

    $('#dsScanBtn, #dsIncludeManual, #dsApplyFallback').on('click change', function (e) {
        if (this.type === 'button') e.preventDefault();
        scanSync();
    });
    $('#dsPreviewFilter').on('change', function () { renderSync(previewData); });
    $('#dsSelectAll').on('change', function () {
        const checked = $(this).is(':checked');
        $('#dsSyncBody .ds-sync-cb').prop('checked', checked);
    });

    $('#dsApplySyncBtn').on('click', function () {
        const ids = $('#dsSyncBody .ds-sync-cb:checked').map(function () { return Number(this.value); }).get();
        if (!ids.length) {
            toastMsg(@json(__('Select at least one employee with an update ready.')), 'er');
            return;
        }
        const includeManual = $('#dsIncludeManual').is(':checked');
        const applyFallback = $('#dsApplyFallback').is(':checked');
        const promptText = includeManual
            ? @json(__('Apply department updates to')) + ' ' + ids.length + ' ' + @json(__('selected employees (including manually assigned overrides)?'))
            : @json(__('Apply department updates to')) + ' ' + ids.length + ' ' + @json(__('selected employees?'));

        const execute = function () {
            const btn = $('#dsApplySyncBtn').prop('disabled', true);
            $.ajax({
                url: btn.data('url'),
                method: 'POST',
                dataType: 'json',
                headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' },
                data: {
                    employee_ids: ids,
                    include_manual: includeManual ? 1 : 0,
                    apply_fallback: applyFallback ? 1 : 0,
                    confirmed: 1
                }
            }).done(function (res) {
                toastMsg(res.message || @json(__('Departments synced.')));
                if (res.preview) renderSync(res.preview);
            }).fail(function (xhr) {
                toastMsg(errMsg(xhr, @json(__('Sync failed.'))), 'er');
            }).always(function () {
                btn.prop('disabled', false);
            });
        };

        if (window.askConfirm) {
            window.askConfirm(promptText, { label: @json(__('Confirm & Sync')), danger: includeManual })
                .then(function (ok) { if (ok) execute(); });
        } else {
            execute();
        }
    });

    renderSync(previewData);
})(jQuery);
</script>
@endpush
