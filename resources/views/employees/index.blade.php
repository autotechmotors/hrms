@extends('layouts.app')
@section('title', __('Employees'))
@section('content')
    <div class="directory-head">
        <x-back :href="route('dashboard')" :label="__('Back')" />
        <span id="elMeta" class="visually-hidden" role="status"></span>
        <div class="ac">
            <button class="btn" type="button" id="elAnalyticsBtn" hidden aria-controls="elSalaryAnalytics" aria-expanded="false">
                <x-i name="chart" :size="14" />{{ __('Analytics') }}
            </button>
            @if(! $mobileList && auth()->user()->hasPermission('employees.import_export'))
                <a class="btn" href="{{ route('employees.import') }}"><x-i name="dl" :size="14" />{{ __('Import') }}</a>
                <a class="btn" id="elExportBtn" href="{{ route('employees.export') }}"><x-i name="dl" :size="14" />{{ __('Export') }}</a>
                <button class="btn" type="button" id="elShareCredentialsBtn" data-bs-toggle="modal" data-bs-target="#shareCredentialsModal"><x-i name="lock" :size="14" />{{ __('Export ID & Password') }}</button>
            @endif
            @permission('employees.create')
                <a class="btn pr directory-add" href="{{ route('employees.create') }}"><x-i name="plus" :size="14" />{{ __('Add employee') }}</a>
            @endpermission
        </div>
    </div>

    <section class="card el" id="employeeList" data-url="{{ route('employees.index') }}">
        <form class="tbar el-bar" id="employeeFilters" data-ajax-filter method="get" action="{{ route('employees.index') }}">
            <input type="hidden" name="blocked" value="{{ in_array((string) request('blocked'), ['0', '1'], true) ? request('blocked') : '' }}">
            <div class="el-find">
                <div class="sr el-search">
                    <span><x-i name="search" /></span>
                    <input type="search" name="q" value="{{ request('q') }}" placeholder="{{ __('Search name, ID, phone…') }}" autocomplete="off">
                </div>
                <button class="btn el-filter-open" id="elFilterOpen" type="button" aria-controls="elFilterSheet" aria-expanded="false" aria-label="{{ __('Filter') }}">
                    <x-i name="set" :size="18" />
                </button>
            </div>
            <div class="el-sheet" id="elFilterSheet">
                <div class="el-sheet-bar">
                    <b>{{ __('Filters') }}</b>
                    <button class="ib" id="elFilterClose" type="button" aria-label="{{ __('Close filters') }}">×</button>
                </div>
                <select class="in" name="role_id" data-filter form="employeeFilters">
                    <option value="">{{ __('All roles') }}</option>
                    @foreach($roles as $roleOption)
                        <option value="{{ $roleOption->id }}" @selected(request('role_id') == $roleOption->id)>{{ $roleOption->name }}</option>
                    @endforeach
                </select>
                <select class="in" name="department_id" data-filter form="employeeFilters">
                    <option value="">{{ __('All departments') }}</option>
                    @foreach($departments as $department)
                        <option value="{{ $department->id }}" @selected(request('department_id') == $department->id)>{{ $department->name }}</option>
                    @endforeach
                </select>
                <select class="in" name="employment_status_id" data-filter form="employeeFilters">
                    <option value="">{{ __('All statuses') }}</option>
                    @foreach($statuses as $status)
                        @continue($mobileList && ($status->is_exit || ! $status->is_active))
                        <option value="{{ $status->id }}" @selected(request('employment_status_id') == $status->id)>{{ $status->name }}</option>
                    @endforeach
                </select>
                <select class="in" name="salary_type" data-filter form="employeeFilters" aria-label="{{ __('Salary type') }}">
                    <option value="">{{ __('All salary types') }}</option>
                    <option value="{{ \App\Models\Employee::SALARY_HOURS }}" @selected(request('salary_type') === \App\Models\Employee::SALARY_HOURS)>{{ __('Salary') }}</option>
                    <option value="{{ \App\Models\Employee::SALARY_PIECE }}" @selected(request('salary_type') === \App\Models\Employee::SALARY_PIECE)>{{ __('Piece') }}</option>
                </select>
                @unless($mobileList)
                <select class="in" name="biometric_sync" data-filter form="employeeFilters">
                    <option value="">{{ __('All IN/OUT sync') }}</option>
                    <option value="mismatch" @selected(request('biometric_sync') === 'mismatch')>{{ __('IN ≠ OUT (Needs sync)') }}</option>
                    <option value="synced" @selected(request('biometric_sync') === 'synced')>{{ __('IN = OUT (Synced)') }}</option>
                    <option value="missing" @selected(request('biometric_sync') === 'missing')>{{ __('No face & finger') }}</option>
                </select>
                @endunless
                <select class="in" name="checklist" data-filter form="employeeFilters" aria-label="{{ __('Docs & Bank checklist') }}">
                    <option value="">{{ __('Docs & Bank (All)') }}</option>
                    {{-- <option value="pending_any" @selected(request('checklist') === 'pending_any')>{{ __('Docs / Bank pending') }}</option> --}}
                    <option value="both_missing" @selected(request('checklist') === 'both_missing')>{{ __('Not filled (No Docs & Bank)') }}</option>
                    <option value="docs_missing" @selected(request('checklist') === 'docs_missing')>{{ __('Docs not filled') }}</option>
                    <option value="bank_missing" @selected(request('checklist') === 'bank_missing')>{{ __('Bank not filled') }}</option>
                    <option value="docs_filled" @selected(request('checklist') === 'docs_filled')>{{ __('Docs filled') }}</option>
                    <option value="bank_filled" @selected(request('checklist') === 'bank_filled')>{{ __('Bank filled') }}</option>
                    <option value="both_filled" @selected(request('checklist') === 'both_filled')>{{ __('Both filled (Docs + Bank)') }}</option>
                </select>
                <div class="el-sal-filters" id="elSalaryDevFilters" hidden>
                    <select class="in" name="salary_sort" data-filter form="employeeFilters" title="{{ __('Salary sort') }}">
                        <option value="">{{ __('Salary sort') }}</option>
                        <option value="high" @selected(request('salary_sort') === 'high')>{{ __('Highest first') }}</option>
                        <option value="low" @selected(request('salary_sort') === 'low')>{{ __('Lowest first') }}</option>
                    </select>
                    <input class="in el-sal-range" type="number" name="salary_min" data-filter form="employeeFilters" min="0" step="1" inputmode="numeric" placeholder="{{ __('Min ₹') }}" value="{{ request('salary_min') }}" title="{{ __('Minimum monthly salary') }}" aria-label="{{ __('Minimum monthly salary') }}">
                    <input class="in el-sal-range" type="number" name="salary_max" data-filter form="employeeFilters" min="0" step="1" inputmode="numeric" placeholder="{{ __('Max ₹') }}" value="{{ request('salary_max') }}" title="{{ __('Maximum monthly salary') }}" aria-label="{{ __('Maximum monthly salary') }}">
                </div>
                <div class="el-sheet-actions">
                    <button class="btn el-reset" type="button" id="employeeReset" title="Reset filters">
                        <x-i name="reset" :size="14" />{{ __('Reset') }}
                    </button>
                    <button class="btn pr" id="elFilterApply" type="button">{{ __('Apply') }}</button>
                </div>
            </div>
            <div class="el-sheet-bg" id="elFilterBg"></div>
            <div class="sp"></div>
            @unless($mobileList)
            <button class="btn" type="button" id="refreshDeviceParity" title="{{ __('Refresh IN & OUT device status') }}">
                <x-i name="reset" :size="15" />{{ __('Check IN/OUT') }}
            </button>
            @endunless
            <div class="el-toggle" role="group" aria-label="{{ __('View mode') }}">
                <button class="ib on" type="button" data-view="list" title="List view" aria-pressed="true"><x-i name="list" :size="16" /></button>
                <button class="ib" type="button" data-view="block" title="Block view" aria-pressed="false"><x-i name="grid" :size="16" /></button>
            </div>
        </form>

        <div class="el-sal-analytics" id="elSalaryAnalytics" hidden>
            <div class="el-sal-kpis">
                <div class="el-sal-kpi">
                    <span>{{ __('Total salary') }}</span>
                    <b id="elSalTotal">₹0</b>
                    <small>{{ __('Monthly · filtered list') }}</small>
                </div>
                <div class="el-sal-kpi">
                    <span>{{ __('With salary set') }}</span>
                    <b id="elSalCount">0</b>
                    <small>{{ __('Hours-based employees') }}</small>
                </div>
                <div class="el-sal-kpi">
                    <span>{{ __('Avg salary') }}</span>
                    <b id="elSalAvg">₹0</b>
                    <small>{{ __('Per employee / month') }}</small>
                </div>
            </div>
        </div>

        @if($canEdit)
            <div class="el-bulk-assign" id="elBulkAssignPanel" data-url="{{ route('employees.bulk-assign') }}" data-options-url="{{ route('employees.bulk-assign.options') }}" hidden>
                <div class="el-ba-head">
                    <div class="el-ba-title">
                        <b>{{ __('Bulk assign Role, Parent & Team') }}</b>
                        <span class="b" id="elBulkAssignBadge">{{ __('0 selected') }}</span>
                        <small>{{ __('Departments auto-fill from Employee ID. Leave Role/Parent on "Keep existing" to skip changing them.') }}</small>
                    </div>
                    <button class="ib" type="button" id="elBulkAssignClose" aria-label="{{ __('Close bulk assign') }}">×</button>
                </div>
                <div class="el-ba-grid">
                    <div class="el-ba-field">
                        <label for="bulkAssignRole">{{ __('Role') }}</label>
                        <select id="bulkAssignRole" class="form-select" data-search>
                            <option value="" data-has-parent="1" data-has-child="0">{{ __('— Keep existing role —') }}</option>
                            <option value="__clear__" data-has-parent="0" data-has-child="0">{{ __('× Clear role (No role)') }}</option>
                            @foreach($assignRoles as $roleOption)
                                <option
                                    value="{{ $roleOption->id }}"
                                    data-has-parent="{{ $roleOption->has_parent ? '1' : '0' }}"
                                    data-has-child="{{ $roleOption->has_child ? '1' : '0' }}"
                                >{{ $roleOption->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="el-ba-field" id="bulkAssignParentWrap">
                        <label for="bulkAssignParent">{{ __('Parent / Reporting Manager') }}</label>
                        <select id="bulkAssignParent" class="form-select" data-search>
                            <option value="">{{ __('— Keep existing parent —') }}</option>
                            <option value="__clear__">{{ __('× Clear parent (None)') }}</option>
                        </select>
                    </div>
                    <div class="el-ba-field el-ba-children" id="bulkAssignChildrenWrap" hidden>
                        <label for="bulkAssignChildren">{{ __('Assign Person (Under this role)') }}</label>
                        <select
                            id="bulkAssignChildren"
                            class="form-select"
                            multiple
                            data-search
                            data-placeholder="{{ __('Search & choose employees to assign under this person...') }}"
                        ></select>
                        <small class="el-ba-note" id="bulkAssignChildrenHint">{{ __('Pick 1 employee row above to assign subordinates under them.') }}</small>
                    </div>
                    <div class="el-ba-field">
                        <label for="bulkAssignReason">{{ __('Reason (optional)') }}</label>
                        <input type="text" id="bulkAssignReason" class="form-control" maxlength="255" placeholder="{{ __('Bulk update from employees list') }}">
                    </div>
                    <div class="el-ba-act">
                        <button type="button" class="btn pr" id="elBulkAssignApply">
                            <x-i name="check" :size="14" /> {{ __('Apply changes') }}
                        </button>
                    </div>
                </div>
                <div class="el-ba-foot">
                    <span class="el-ba-progress" id="elBulkAssignProgress"></span>
                    <div class="el-ba-msg" id="elBulkAssignMsg" hidden></div>
                </div>
            </div>
        @endif

        <div class="el-wrap" id="employeeResults" data-view="list">
            @include($mobileList ? 'employees._mobile-list' : 'employees._list', ['employees' => $employees, 'canEdit' => $canEdit, 'canDelete' => $canDelete, 'canBlock' => $canBlock, 'canSalary' => $canSalary, 'isManagerView' => $isManagerView ?? false, 'devSalary' => $devSalary ?? false, 'salaryAnalytics' => $salaryAnalytics ?? null, 'deviceParity' => $deviceParity ?? [], 'assignedCounts' => $assignedCounts ?? [], 'visibleParentIds' => $visibleParentIds ?? []])
        </div>
    </section>

    <div class="modal fade" id="assignedTeamModal" tabindex="-1" aria-labelledby="assignedTeamTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="assignedTeamTitle">{{ __('Assigned Team') }}</h5>
                        <small class="text-muted" id="assignedTeamSubtitle"></small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body">
                    <div id="assignedTeamSummary" class="at-summary"></div>
                    <div class="mb-2">
                        <input type="search" class="form-control form-control-sm" id="assignedTeamSearch" placeholder="{{ __('Filter assigned employees by name, ID, role or department...') }}" autocomplete="off">
                    </div>
                    <div id="assignedTeamBody" class="at-tree"></div>
                </div>
            </div>
        </div>
    </div>

    <div class="modal fade" id="credentialMachineModal" tabindex="-1" aria-labelledby="credentialMachineTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="credentialMachineTitle">{{ __('Choose a terminal') }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body">
                    <p class="cred-machine-error" id="credentialMachineError" hidden></p>
                    <div class="cred-machines" id="credentialMachineList">
                        @forelse($terminals as $terminal)
                            @php
                                $role = match ($terminal->punch_role) {
                                    'in' => 'In',
                                    'out' => 'Out',
                                    default => 'In and out',
                                };
                                $online = $terminal->status === 'online';
                            @endphp
                            <button type="button" class="cred-machine {{ $online ? 'is-online' : 'is-offline' }}" data-device="{{ $terminal->id }}" data-name="{{ $terminal->name }}" data-online="{{ $online ? '1' : '0' }}">
                                <span class="cred-machine-top">
                                    <b>{{ $terminal->name }}</b>
                                    <em class="cred-machine-state">{{ $online ? __('Online') : __('Offline') }}</em>
                                </span>
                                <small>{{ $role }} · {{ $terminal->ip_address }}</small>
                            </button>
                        @empty
                            <p class="ed-empty">{{ __('Add a face terminal before collecting a credential.') }}</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>

    @if($canImportExport && ! $mobileList)
        @php
            $canSeeCredBlocked = app(\App\Services\AccessScope::class)->seesBlocked(auth()->user());
        @endphp
        <div class="modal fade" id="shareCredentialsModal" tabindex="-1" aria-labelledby="shareCredentialsTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form
                    class="modal-content"
                    method="post"
                    action="{{ route('employees.credentials.export') }}"
                    id="shareCredentialsForm"
                    data-preview-url="{{ route('employees.credentials.export.preview') }}"
                >
                    @csrf
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title" id="shareCredentialsTitle">{{ __('Export Employee ID & Password') }}</h5>
                            <small class="text-muted">{{ __('Download an Excel (.xlsx) sheet to share login credentials.') }}</small>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body sc-form">
                        <div class="sc-field">
                            <label>{{ __('Department scope') }}</label>
                            <div class="sc-scope-grid">
                                <label class="sc-scope-card is-on" data-scope-card="all">
                                    <input type="radio" name="scope" value="all" checked>
                                    <span>
                                        <b>{{ __('All departments') }}</b>
                                        <small>{{ __('Export everyone across all departments in one Excel file.') }}</small>
                                    </span>
                                </label>
                                <label class="sc-scope-card" data-scope-card="single">
                                    <input type="radio" name="scope" value="single">
                                    <span>
                                        <b>{{ __('Single department') }}</b>
                                        <small>{{ __('Choose one specific department to export its staff only.') }}</small>
                                    </span>
                                </label>
                            </div>
                        </div>

                        <div class="sc-field" id="shareCredDeptWrap" hidden>
                            <label for="shareCredDept">{{ __('Select department') }} *</label>
                            <select name="department_id" id="shareCredDept" class="form-select w-100" data-native>
                                <option value="">{{ __('Choose a department...') }}</option>
                                @foreach($departments as $department)
                                    <option value="{{ $department->id }}">{{ $department->name }}@if($department->code) ({{ $department->code }})@endif</option>
                                @endforeach
                            </select>
                        </div>

                        @if($canSeeCredBlocked)
                            <div class="sc-field">
                                <label for="shareCredStatus">{{ __('Employees to include') }}</label>
                                <select name="status" id="shareCredStatus" class="in w-100" data-native>
                                    <option value="active" selected>{{ __('Active employees only') }}</option>
                                    <option value="all">{{ __('All employees (Active + Blocked)') }}</option>
                                    <option value="blocked">{{ __('Blocked employees only') }}</option>
                                </select>
                            </div>
                        @else
                            <input type="hidden" name="status" value="active" id="shareCredStatus">
                        @endif

                        <label class="sc-check">
                            <input type="checkbox" name="auto_generate" id="shareCredAutoGen" value="1" checked>
                            <span>{{ __('Auto-generate login & password for employees missing one') }}</span>
                        </label>

                        <div class="sc-summary" id="shareCredSummary">
                            <span id="shareCredSummaryText">{{ __('Checking matching employees...') }}</span>
                            <div class="sc-summary-badges" id="shareCredSummaryBadges"></div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button type="submit" class="btn pr" id="shareCredSubmit">
                            <x-i name="dl" :size="14" />{{ __('Export Excel') }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <div class="el-devgate" id="elDevGate" hidden>
        <div class="el-devgate-box" role="dialog" aria-modal="true" aria-labelledby="elDevGateTitle">
            <b id="elDevGateTitle">Enter code</b>
            <div class="el-devgate-cells" id="elDevGateCells" role="group" aria-label="6 character code">
                @for($i = 0; $i < 6; $i++)
                    <input class="el-devgate-cell" type="password" inputmode="text" autocomplete="off" maxlength="1" spellcheck="false" aria-label="Character {{ $i + 1 }}" data-i="{{ $i }}">
                @endfor
            </div>
            <p class="el-devgate-err" id="elDevGateErr" hidden>Invalid code</p>
            <div class="el-devgate-ops">
                <button type="button" class="btn" id="elDevGateCancel">Cancel</button>
                <button type="button" class="btn pr" id="elDevGateGo">Unlock</button>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
@php
    $elBulkText = [
        'selectedSuffix' => __('selected'),
        'selectPeopleFirst' => __('Select employees first.'),
        'pickChangeFirst' => __('Choose at least one change: Role, Parent, or Assign Person.'),
        'confirmAssign' => __('Apply changes to :count? (:changes)'),
        'applyLabel' => __('Apply changes'),
        'labelRole' => __('Role'),
        'labelParent' => __('Parent'),
        'labelAssign' => __('Assign Person'),
        'childHintReady' => __('Search and choose one or multiple employees to assign under this selected person.'),
        'childHintSingleOnly' => __('Select exactly 1 employee row above to assign subordinates under them.'),
        'updatedWord' => __('updated'),
        'assignedWord' => __('assigned'),
        'unchangedWord' => __('unchanged'),
        'skippedWord' => __('skipped'),
        'doneFallback' => __('Bulk assignment completed.'),
        'preparing' => __('Loading matching employees...'),
        'genericError' => __('Bulk update could not be saved. Try again.'),
    ];
@endphp
<script>
(function ($) {
    const elBulkText = {{ \Illuminate\Support\Js::from($elBulkText) }};
    const root = $('#employeeList');
    if (!root.length) return;

    const form = $('#employeeFilters');
    const results = $('#employeeResults');
    const meta = $('#elMeta');
    const peopleInScope = @json(__(':count people in your scope', ['count' => ':count']));
    const url = root.data('url');
    const exportBaseUrl = @json(route('employees.export'));
    const csrf = $('meta[name="csrf-token"]').attr('content') || '{{ csrf_token() }}';
    let timer = null;
    let req = null;
    let salaryTimer = null;
    let analyticsOpen = false;
    let detUnlocked = false;

    const phone = () => @json($mobileList) || window.matchMedia('(max-width: 700px)').matches || window.hrmsPhoneUi?.();
    let mobileMode = !!phone();
    document.documentElement.classList.toggle('directory-phone', mobileMode);


    function keepDevModeInUrl() {
        if (!detUnlocked) return;
        const next = new URL(window.location.href);
        if (next.searchParams.get('devmode') === '1') return;
        next.searchParams.set('devmode', '1');
        if (window.history && window.history.replaceState) {
            window.history.replaceState({}, '', next.pathname + next.search);
        }
    }

    function formatInr(amount) {
        const n = Number(amount);
        if (!Number.isFinite(n)) return '₹0';
        return '₹' + n.toLocaleString('en-IN', { maximumFractionDigits: 0 });
    }

    function paintSalaryAnalytics(body) {
        const host = body && body.length ? body : results.find('.el-body');
        if (!host.length || host.attr('data-dev-salary') !== '1') return;
        if (typeof host.attr('data-sal-total') === 'undefined') return;
        $('#elSalTotal').text(formatInr(host.attr('data-sal-total')));
        $('#elSalCount').text(String(host.attr('data-sal-count') || '0'));
        $('#elSalAvg').text(formatInr(host.attr('data-sal-avg')));
    }

    function clearSalaryFilters() {
        const box = $('#elSalaryDevFilters');
        box.find('[name=salary_sort]').val('');
        box.find('[name=salary_min], [name=salary_max]').val('');
    }

    function syncDevSalaryUi() {
        const on = results.find('.el-body').attr('data-dev-salary') === '1';
        $('#elSalaryDevFilters').prop('hidden', !on);
        $('#elAnalyticsBtn').prop('hidden', !on);
        if (!on) {
            analyticsOpen = false;
            $('#elSalaryAnalytics').prop('hidden', true);
            $('#elAnalyticsBtn').removeClass('on').attr('aria-expanded', 'false');
            return;
        }
        $('#elSalaryAnalytics').prop('hidden', !analyticsOpen);
        $('#elAnalyticsBtn').toggleClass('on', analyticsOpen).attr('aria-expanded', analyticsOpen ? 'true' : 'false');
        paintSalaryAnalytics();
    }

    setView(localStorage.getItem('employees.view') || 'list');

    function setView(mode) {
        if (phone()) mode = 'block';
        results.attr('data-view', mode);
        if (!phone()) localStorage.setItem('employees.view', mode);
        form.find('[data-view]').each(function () {
            const on = $(this).data('view') === mode;
            $(this).toggleClass('on', on).attr('aria-pressed', on ? 'true' : 'false');
        });
    }

    function params(extra) {
        const data = form.serializeArray().filter((item) => String(item.value || '').trim() !== '');
        if (phone()) {
            return $.param(data.filter(item => !['blocked', 'per_page', 'biometric_sync'].includes(item.name))
                .concat([{ name: 'blocked', value: '0' }]));
        }
        if (!data.some((item) => item.name === 'per_page')) {
            const size = results.find('[data-page-size]').val() || new URL(window.location.href).searchParams.get('per_page');
            if (size) data.push({ name: 'per_page', value: size });
        }
        if (analyticsOpen && !data.some((item) => item.name === 'salary_analytics')) {
            data.push({ name: 'salary_analytics', value: '1' });
        }
        if (extra) {
            Object.keys(extra).forEach((key) => data.push({ name: key, value: extra[key] }));
        }
        return $.param(data);
    }

    function load(extra) {
        if (req) req.abort();
        results.addClass('is-loading');
        const query = params(extra);
        const nextUrl = url + (query ? '?' + query : '');
        const exportBtn = document.getElementById('elExportBtn');
        if (exportBtn) {
            const filterOnly = form.serializeArray().filter((item) => String(item.value || '').trim() !== '');
            const filterQuery = $.param(filterOnly);
            exportBtn.href = exportBaseUrl + (filterQuery ? '?' + filterQuery : '');
        }

        const current = req = $.ajax({
            url: nextUrl,
            method: 'GET',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            data: { partial: 1, mobile_list: phone() ? 1 : 0 },
        }).done(function (html) {
            results.html(html);
            const shown = results.find('.el-body');
            const total = shown.attr('data-total');
            if (typeof total !== 'undefined') {
                meta.text(peopleInScope.replace(':count', total));
            }
            if (window.history && window.history.replaceState) {
                const stamped = new URL(nextUrl, window.location.origin);
                if (detUnlocked) stamped.searchParams.set('devmode', '1');
                else stamped.searchParams.delete('devmode');
                window.history.replaceState({}, '', stamped.pathname + stamped.search);
            }
            bindRowActions();
            paintFilterMark();
            paintPickCount();
            syncDevSalaryUi();
            if (typeof window.__hrmsSyncSidebarEmployeeTree === 'function') {
                window.__hrmsSyncSidebarEmployeeTree(
                    $(form.get(0).elements.role_id).val(),
                    $(form.get(0).elements.department_id).val(),
                    form.find('[name="blocked"]').val()
                );
            }
        }).fail(function (xhr) {
            if (xhr.statusText === 'abort') return;
            meta.text('Could not refresh the list');
            window.toast?.(@json(__('Could not refresh the list')), 'er');
        }).always(function () {
            if (req !== current) return;
            results.removeClass('is-loading');
            req = null;
        });
    }

    results.on('hrms:list-updated', function () {
        bindRowActions();
        const shown = results.find('.el-body');
        const total = shown.attr('data-total');
        if (typeof total !== 'undefined') {
            meta.text(peopleInScope.replace(':count', total));
        }
        // Pagination / per-page goes through app.js — keep unlock UI and ?devmode=1 in sync.
        if (shown.attr('data-dev-salary') === '1') {
            detUnlocked = true;
        }
        syncDevSalaryUi();
        keepDevModeInUrl();
    });

    function applyBlockedState(row, blocked) {
        row.toggleClass('el-blocked', blocked);
        row.find('.el-block-label').text(blocked ? 'Blocked' : 'Active');
        row.find('.el-block-switch').attr('title', blocked ? 'Blocked — click to unblock' : 'Active — click to block');
    }

    // Both door switches read "checked" as open, the reverse of the saved flag.
    function applyDoorState(rows, field, shut, locked) {
        rows.find('.el-door-toggle[data-field="' + field + '"]').each(function () {
            const toggle = $(this);
            const sw = toggle.closest('.el-block-switch');
            toggle.prop('checked', !shut).prop('disabled', locked);
            sw.find('.el-block-label').text(shut ? toggle.data('off') : toggle.data('on'));
            sw.attr('title', shut ? toggle.data('titleOff') : toggle.data('titleOn'));
        });
    }

    function bindRowActions() {
        results.find('a[data-edit-link]').off('click.elEditReturn').on('click.elEditReturn', function () {
            const linkUrl = new URL(this.href, window.location.origin);
            const current = new URL(window.location.href);
            ['partial', 'refresh_devices', 'salary_analytics', 'devmode', 'append', '_'].forEach((k) => current.searchParams.delete(k));
            const cleanQuery = current.searchParams.toString();
            const cleanReturn = current.pathname + (cleanQuery ? '?' + cleanQuery : '');
            const basePath = new URL(url, window.location.origin).pathname;
            if (cleanReturn !== basePath) {
                linkUrl.searchParams.set('return_to', cleanReturn);
            } else {
                linkUrl.searchParams.delete('return_to');
            }
            this.href = linkUrl.pathname + linkUrl.search;
        });

        results.find('form[data-confirm]').off('submit.el').on('submit.el', function (event) {
            const formEl = this;
            if (formEl.dataset.confirmed === '1') {
                event.preventDefault();
                const modal = document.getElementById('confirmModal');
                if (modal && window.bootstrap) {
                    bootstrap.Modal.getOrCreateInstance(modal).hide();
                }
                const action = formEl.getAttribute('action');
                const token = $(formEl).find('[name=_token]').val();
                $.ajax({
                    url: action,
                    method: 'POST',
                    data: { _token: token, _method: 'DELETE' },
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                }).done(function () {
                    load();
                }).fail(function (xhr) {
                    if (window.toast) toast((xhr.responseJSON && xhr.responseJSON.message) || 'Delete failed.', 'er');
                    if (xhr.status === 404) load();
                });
                return;
            }
            event.preventDefault();
            window.__elPendingDelete = formEl;
            $('#confirmText').text(formEl.dataset.confirm);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmModal')).show();
        });

        results.find('.el-block-toggle').off('change.elBlock').on('change.elBlock', async function () {
            const input = $(this);
            const blocked = input.is(':checked');
            const rowId = input.closest('[data-employee-row]').attr('data-employee-row');
            const rows = results.find('[data-employee-row="' + rowId + '"]');
            const toggles = rows.find('.el-block-toggle');

            if (blocked && window.askConfirm) {
                const ok = await window.askConfirm('Block this person? Their doors and login will be suspended.', { label: 'Block', danger: true });
                if (!ok) {
                    input.prop('checked', false);
                    return;
                }
            }
            toggles.prop('disabled', true);

            $.ajax({
                url: input.data('url'),
                method: 'POST',
                data: {
                    _token: csrf,
                    _method: 'PATCH',
                    is_blocked: blocked ? 1 : 0,
                },
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            }).done(function (res) {
                const nowBlocked = !!(res && res.is_blocked);
                rows.each(function () {
                    applyBlockedState($(this), nowBlocked);
                });
                toggles.prop('checked', nowBlocked);
                applyDoorState(rows, 'in_suspended', !!res.in_suspended, nowBlocked);
                applyDoorState(rows, 'out_door_closed', !!res.out_door_closed, nowBlocked);
                if (window.toast && res.message) toast(res.message, 'ok');
                if (typeof window.__hrmsReloadSidebarEmployeeTree === 'function') {
                    window.__hrmsReloadSidebarEmployeeTree();
                }
                if (String(form.find('[name="blocked"]').val() || '') !== '') {
                    load();
                }
            }).fail(function (xhr) {
                toggles.prop('checked', !blocked);
                if (window.toast) toast((xhr.responseJSON && xhr.responseJSON.message) || 'Could not update block status.', 'er');
            }).always(function () {
                toggles.prop('disabled', false);
            });
        });

        results.find('.el-door-toggle').off('change.elDoor').on('change.elDoor', function () {
            const input = $(this);
            const checked = input.is(':checked');
            const invert = String(input.data('invert') || '') === '1';
            const field = input.data('field');
            const row = input.closest('[data-employee-row]');
            const rowId = row.attr('data-employee-row');
            const allMatching = rowId
                ? results.find('[data-employee-row="' + rowId + '"] .el-door-toggle[data-field="' + field + '"]')
                : input;
            const payload = { _token: csrf, _method: 'PATCH' };
            payload[field] = (invert ? !checked : checked) ? 1 : 0;
            allMatching.prop('disabled', true);

            $.ajax({
                url: input.data('url'),
                method: 'POST',
                data: payload,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            }).done(function (res) {
                const rawValue = !!(res && res[field]);
                const nextChecked = invert ? !rawValue : rawValue;
                allMatching.each(function () {
                    const toggle = $(this);
                    const sw = toggle.closest('.el-block-switch');
                    toggle.prop('checked', nextChecked);
                    sw.find('.el-block-label').text(nextChecked ? toggle.data('on') : toggle.data('off'));
                    const title = nextChecked ? toggle.data('titleOn') : toggle.data('titleOff');
                    if (title) {
                        sw.attr('title', title);
                    }
                });
                if (window.toast && res && res.message) toast(res.message, 'ok');
            }).fail(function (xhr) {
                allMatching.prop('checked', !checked);
                if (window.toast) toast((xhr.responseJSON && xhr.responseJSON.message) || 'Could not update the door.', 'er');
            }).always(function () {
                allMatching.prop('disabled', false);
                row.find('.el-door-toggle').prop('disabled', false);
            });
        });
    }

    function selectedIds() {
        const scope = results.attr('data-view') === 'block' ? '.el-card' : '.el-table';
        const ids = [];
        results.find(scope + ' .el-pick-row:checked').each(function () {
            ids.push(parseInt(this.value, 10));
        });
        return ids.filter(function (id) { return id > 0; });
    }

    function paintPickCount() {
        const everyone = results.find('.el-bulk-all').is(':checked');
        const total = parseInt(results.find('.el-body').attr('data-total') || '0', 10);
        const count = everyone ? total : selectedIds().length;
        results.find('.el-bulk-count').text(count ? count + ' selected' : '');
        const badge = $('#elBulkAssignBadge');
        if (badge.length) {
            badge.text(count + ' ' + elBulkText.selectedSuffix).toggleClass('ok', count > 0);
        }
        const assignOpen = $('#elBulkAssignPanel').length && !$('#elBulkAssignPanel').prop('hidden');
        results.find('[data-bulk-assign-toggle]')
            .attr('aria-expanded', assignOpen ? 'true' : 'false')
            .toggleClass('is-open', assignOpen);
        syncBulkAssignControls();
    }

    results.on('change', '.el-pick-all', function () {
        const on = $(this).is(':checked');
        const scope = results.attr('data-view') === 'block' ? '.el-card' : '.el-table';
        results.find(scope + ' .el-pick-row').prop('checked', on);
        paintPickCount();
    });
    results.on('change', '.el-pick-row, .el-bulk-all', paintPickCount);

    function doorError(xhr) {
        const message = xhr.responseJSON && xhr.responseJSON.message;
        if (!message || /SQLSTATE|Connection: mysql/i.test(message)) {
            return 'The doors could not be saved. Try again.';
        }
        return message;
    }

    let bulkParentsLoaded = false;

    function syncBulkAssignControls() {
        const panel = $('#elBulkAssignPanel');
        if (!panel.length) return;

        const roleEl = $('#bulkAssignRole');
        const parentWrap = $('#bulkAssignParentWrap');
        const parentEl = $('#bulkAssignParent');
        const childrenWrap = $('#bulkAssignChildrenWrap');
        const childrenEl = $('#bulkAssignChildren');
        const childrenHint = $('#bulkAssignChildrenHint');

        const roleVal = String(roleEl.val() || '');
        const selectedOpt = roleEl.find('option:selected');
        const hasParent = selectedOpt.attr('data-has-parent') === '1';
        const hasChild = selectedOpt.attr('data-has-child') === '1';

        const showParent = roleVal === '' || (roleVal !== '__clear__' && hasParent);
        parentWrap.prop('hidden', !showParent);
        if (!showParent && parentEl.val() !== '') {
            parentEl.val('').trigger('change.select2');
        } else if (showParent && !panel.prop('hidden') && !parentEl.hasClass('select2-hidden-accessible')) {
            if (window.HRMS && typeof window.HRMS.initSelect2 === 'function') {
                window.HRMS.initSelect2(parentWrap[0]);
            }
        }

        const everyone = results.find('.el-bulk-all').is(':checked');
        const scope = results.attr('data-view') === 'block' ? '.el-card' : '.el-table';
        const checkedBoxes = results.find(scope + ' .el-pick-row:checked');
        const total = parseInt(results.find('.el-body').attr('data-total') || '0', 10);
        const count = everyone ? total : checkedBoxes.length;

        let allCheckedHaveChild = false;
        if (!everyone && checkedBoxes.length > 0) {
            allCheckedHaveChild = checkedBoxes.toArray().every(function (box) {
                return $(box).closest('[data-employee-row]').attr('data-has-child') === '1';
            });
        }

        const showChildren = roleVal === ''
            ? (!everyone && checkedBoxes.length > 0 && allCheckedHaveChild)
            : (roleVal !== '__clear__' && hasChild);

        childrenWrap.prop('hidden', !showChildren);
        if (!showChildren) {
            if ((childrenEl.val() || []).length) {
                childrenEl.val([]).trigger('change.select2');
            }
            return;
        }

        const singleMode = !everyone && count === 1;
        childrenEl.prop('disabled', !singleMode);
        if (!singleMode && (childrenEl.val() || []).length) {
            childrenEl.val([]).trigger('change.select2');
        }
        if (childrenHint.length) {
            childrenHint.text(singleMode ? elBulkText.childHintReady : elBulkText.childHintSingleOnly)
                .toggleClass('is-warn', !singleMode);
        }
        if (!panel.prop('hidden') && !childrenEl.hasClass('select2-hidden-accessible')) {
            if (window.HRMS && typeof window.HRMS.initSelect2 === 'function') {
                window.HRMS.initSelect2(childrenWrap[0]);
            }
        } else if (childrenEl.hasClass('select2-hidden-accessible')) {
            childrenEl.trigger('change.select2');
        }
    }

    $('#bulkAssignRole').on('change', syncBulkAssignControls);

    results.on('click', '[data-bulk-assign-toggle]', function () {
        const panel = $('#elBulkAssignPanel');
        if (!panel.length) return;
        const willOpen = panel.prop('hidden');
        panel.prop('hidden', !willOpen);
        if (willOpen) {
            syncBulkAssignControls();
            if (window.HRMS && typeof window.HRMS.initSelect2 === 'function') {
                window.HRMS.initSelect2(panel[0]);
            }
            if (!bulkParentsLoaded) {
                const optionsUrl = panel.data('optionsUrl');
                if (optionsUrl) {
                    $.getJSON(optionsUrl).done(function (res) {
                        bulkParentsLoaded = true;
                        if (res) {
                            refreshBulkOptionLists(res.parent_options || null, null, res.child_options || null);
                        }
                    });
                }
            }
        }
        paintPickCount();
    });

    $('#elBulkAssignClose').on('click', function () {
        $('#elBulkAssignPanel').prop('hidden', true);
        paintPickCount();
    });

    function refreshBulkOptionLists(parentOptions, filterRoles, childOptions) {
        if (Array.isArray(parentOptions)) {
            const parentEl = $('#bulkAssignParent');
            if (parentEl.length) {
                const prev = String(parentEl.val() || '');
                parentEl.find('option').filter(function () {
                    const v = String(this.value || '');
                    return v !== '' && v !== '__clear__';
                }).remove();
                parentOptions.forEach(function (item) {
                    $('<option>').val(String(item.id)).text(item.label).appendTo(parentEl);
                });
                parentEl.val(prev && parentEl.find('option[value="' + prev.replace(/"/g, '') + '"]').length ? prev : '');
                if (parentEl.data('select2')) parentEl.trigger('change.select2');
            }
        }
        if (Array.isArray(childOptions)) {
            const childrenEl = $('#bulkAssignChildren');
            if (childrenEl.length) {
                const prevChildren = (childrenEl.val() || []).map(String);
                childrenEl.empty();
                childOptions.forEach(function (item) {
                    $('<option>').val(String(item.id)).text(item.label).appendTo(childrenEl);
                });
                const kept = prevChildren.filter(function (id) {
                    return childrenEl.find('option[value="' + id.replace(/"/g, '') + '"]').length > 0;
                });
                childrenEl.val(kept);
                if (childrenEl.data('select2')) childrenEl.trigger('change.select2');
            }
        }
        if (Array.isArray(filterRoles)) {
            const roleFilter = $(form.get(0).elements.role_id);
            if (roleFilter.length) {
                const prevFilter = String(roleFilter.val() || '');
                roleFilter.find('option').filter(function () { return String(this.value || '') !== ''; }).remove();
                filterRoles.forEach(function (item) {
                    $('<option>').val(String(item.id)).text(item.name).appendTo(roleFilter);
                });
                roleFilter.val(prevFilter && roleFilter.find('option[value="' + prevFilter.replace(/"/g, '') + '"]').length ? prevFilter : '');
                if (roleFilter.data('select2')) roleFilter.trigger('change.select2');
            }
        }
    }

    function bulkAssignError(xhr) {
        const json = xhr.responseJSON || {};
        if (json.errors && typeof json.errors === 'object') {
            const first = Object.values(json.errors).flat()[0];
            if (first) return String(first);
        }
        const msg = json.message;
        if (!msg || /SQLSTATE|Connection: mysql/i.test(msg)) {
            return elBulkText.genericError;
        }
        return msg;
    }

    $('#elBulkAssignApply').on('click', function () {
        const panel = $('#elBulkAssignPanel');
        const applyBtn = $(this);
        if (!panel.length || applyBtn.prop('disabled')) return;

        const everyone = results.find('.el-bulk-all').is(':checked');
        const picked = selectedIds();
        if (!everyone && !picked.length) {
            if (window.toast) toast(elBulkText.selectPeopleFirst, 'er');
            return;
        }

        const roleVal = String($('#bulkAssignRole').val() || '');
        const parentVisible = !$('#bulkAssignParentWrap').prop('hidden');
        const parentVal = parentVisible ? String($('#bulkAssignParent').val() || '') : '';
        const childrenVisible = !$('#bulkAssignChildrenWrap').prop('hidden') && !$('#bulkAssignChildren').prop('disabled');
        const childVals = childrenVisible ? ($('#bulkAssignChildren').val() || []) : [];
        const childIds = childVals.map(function (v) { return parseInt(v, 10); }).filter(function (id) {
            return id > 0 && !(picked.length === 1 && id === picked[0]);
        });
        const reasonVal = String($('#bulkAssignReason').val() || '').trim();

        const roleAction = roleVal === '__clear__' ? 'clear' : (roleVal ? 'set' : 'keep');
        const parentAction = parentVal === '__clear__' ? 'clear' : (parentVal ? 'set' : 'keep');

        if (roleAction === 'keep' && parentAction === 'keep' && !childIds.length) {
            if (window.toast) toast(elBulkText.pickChangeFirst, 'er');
            return;
        }

        const parts = [];
        if (roleAction !== 'keep') parts.push(elBulkText.labelRole + ': ' + $('#bulkAssignRole option:selected').text().trim());
        if (parentAction !== 'keep') parts.push(elBulkText.labelParent + ': ' + $('#bulkAssignParent option:selected').text().trim());
        if (childIds.length) parts.push(elBulkText.labelAssign + ': ' + childIds.length);

        const total = everyone ? parseInt(results.find('.el-body').attr('data-total') || '0', 10) : picked.length;
        const countText = total + ' ' + elBulkText.selectedSuffix;
        const msgEl = $('#elBulkAssignMsg');
        const progressEl = $('#elBulkAssignProgress');
        const urlAssign = panel.data('url');

        window.askConfirm(
            elBulkText.confirmAssign.replace(':count', countText).replace(':changes', parts.join(', ')),
            { label: elBulkText.applyLabel }
        ).then(function (ok) {
            if (!ok) return;

            applyBtn.prop('disabled', true);
            results.find('.el-bulk button').prop('disabled', true);
            msgEl.prop('hidden', true).removeClass('is-ok is-warn').empty();

            let totalUpdated = 0;
            let totalAssigned = 0;
            let totalUnchanged = 0;
            let totalSkipped = 0;
            let allErrors = [];
            let latestParents = null;
            let latestChildren = null;
            let latestRoles = null;
            const chunkSize = 25;
            const childChunkSize = 50;

            const finishBatch = function (failedFatal) {
                applyBtn.prop('disabled', false);
                results.find('.el-bulk button').prop('disabled', false);
                progressEl.text('');
                if (latestParents || latestRoles || latestChildren) {
                    bulkParentsLoaded = true;
                    refreshBulkOptionLists(latestParents, latestRoles, latestChildren);
                }

                if (failedFatal) {
                    msgEl.prop('hidden', false).addClass('is-warn').text(failedFatal);
                    if (window.toast) toast(failedFatal, 'er');
                    return;
                }

                const summaryBits = [];
                if (totalUpdated > 0) summaryBits.push(totalUpdated + ' ' + elBulkText.updatedWord);
                if (totalAssigned > 0) summaryBits.push(totalAssigned + ' ' + elBulkText.assignedWord);
                if (totalUnchanged > 0) summaryBits.push(totalUnchanged + ' ' + elBulkText.unchangedWord);
                if (totalSkipped > 0) summaryBits.push(totalSkipped + ' ' + elBulkText.skippedWord);
                const summaryText = summaryBits.length ? summaryBits.join(' · ') : elBulkText.doneFallback;

                if (totalSkipped > 0 && allErrors.length) {
                    const previewErrors = allErrors.slice(0, 5).map(escHtml).join('<br>');
                    const extraMore = allErrors.length > 5 ? '<br><small>+' + (allErrors.length - 5) + ' more</small>' : '';
                    msgEl.prop('hidden', false).addClass('is-warn').html('<b>' + escHtml(summaryText) + '</b><div>' + previewErrors + extraMore + '</div>');
                    if (window.toast) toast(summaryText, 'wn', 6000);
                } else {
                    msgEl.prop('hidden', false).addClass('is-ok').html('<b>' + escHtml(summaryText) + '</b>');
                    if (window.toast) toast(summaryText, 'ok');
                    $('#bulkAssignRole, #bulkAssignParent').val('').trigger('change.select2');
                    $('#bulkAssignChildren').val([]).trigger('change.select2');
                    $('#bulkAssignReason').val('');
                    syncBulkAssignControls();
                }

                load();
                if (typeof window.__hrmsReloadSidebarEmployeeTree === 'function') {
                    window.__hrmsReloadSidebarEmployeeTree();
                }
            };

            const applyChildChunk = function (parentId, remainingChildren, processedChildren) {
                if (!remainingChildren.length) {
                    finishBatch(null);
                    return;
                }
                const slice = remainingChildren.slice(0, childChunkSize);
                const grandChildTotal = processedChildren + remainingChildren.length;
                progressEl.text(Math.min(processedChildren + slice.length, grandChildTotal) + ' / ' + grandChildTotal);

                $.ajax({
                    url: urlAssign,
                    method: 'POST',
                    data: {
                        _token: csrf,
                        ids: [parentId],
                        role_action: processedChildren === 0 ? roleAction : 'keep',
                        role_id: processedChildren === 0 && roleAction === 'set' ? roleVal : '',
                        parent_action: processedChildren === 0 ? parentAction : 'keep',
                        reporting_manager_id: processedChildren === 0 && parentAction === 'set' ? parentVal : '',
                        child_ids: slice,
                        movement_reason: reasonVal,
                    },
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                }).done(function (res) {
                    totalUpdated += parseInt((res && res.updated) || 0, 10);
                    totalAssigned += parseInt((res && res.assigned) || 0, 10);
                    totalUnchanged += parseInt((res && res.unchanged) || 0, 10);
                    totalSkipped += parseInt((res && res.skipped) || 0, 10);
                    if (res && Array.isArray(res.errors) && res.errors.length) {
                        allErrors = allErrors.concat(res.errors);
                    }
                    if (res && Array.isArray(res.parent_options)) latestParents = res.parent_options;
                    if (res && Array.isArray(res.child_options)) latestChildren = res.child_options;
                    if (res && Array.isArray(res.filter_roles)) latestRoles = res.filter_roles;
                    applyChildChunk(parentId, remainingChildren.slice(childChunkSize), processedChildren + slice.length);
                }).fail(function (xhr) {
                    finishBatch(bulkAssignError(xhr));
                });
            };

            const applyChunk = function (ids, processed) {
                if (!ids.length) {
                    finishBatch(null);
                    return;
                }
                const chunk = ids.slice(0, chunkSize);
                const grandTotal = processed + ids.length;
                progressEl.text(Math.min(processed + chunk.length, grandTotal) + ' / ' + grandTotal);

                $.ajax({
                    url: urlAssign,
                    method: 'POST',
                    data: {
                        _token: csrf,
                        ids: chunk,
                        role_action: roleAction,
                        role_id: roleAction === 'set' ? roleVal : '',
                        parent_action: parentAction,
                        reporting_manager_id: parentAction === 'set' ? parentVal : '',
                        movement_reason: reasonVal,
                    },
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                }).done(function (res) {
                    totalUpdated += parseInt((res && res.updated) || 0, 10);
                    totalAssigned += parseInt((res && res.assigned) || 0, 10);
                    totalUnchanged += parseInt((res && res.unchanged) || 0, 10);
                    totalSkipped += parseInt((res && res.skipped) || 0, 10);
                    if (res && Array.isArray(res.errors) && res.errors.length) {
                        allErrors = allErrors.concat(res.errors);
                    }
                    if (res && Array.isArray(res.parent_options)) latestParents = res.parent_options;
                    if (res && Array.isArray(res.child_options)) latestChildren = res.child_options;
                    if (res && Array.isArray(res.filter_roles)) latestRoles = res.filter_roles;
                    applyChunk(ids.slice(chunkSize), processed + chunk.length);
                }).fail(function (xhr) {
                    finishBatch(bulkAssignError(xhr));
                });
            };

            if (!everyone && picked.length === 1 && childIds.length > 0) {
                applyChildChunk(picked[0], childIds, 0);
                return;
            }

            if (!everyone) {
                applyChunk(picked, 0);
                return;
            }

            const filters = {};
            form.serializeArray().forEach(function (item) {
                if (String(item.value || '').trim() !== '') filters[item.name] = item.value;
            });
            filters._token = csrf;
            filters.preview = 1;
            progressEl.text(elBulkText.preparing);
            $.ajax({
                url: urlAssign,
                method: 'POST',
                data: filters,
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
            }).done(function (res) {
                const resolvedIds = (res && res.ids) || [];
                if (!resolvedIds.length) {
                    finishBatch(elBulkText.selectPeopleFirst);
                    return;
                }
                applyChunk(resolvedIds, 0);
            }).fail(function (xhr) {
                finishBatch(bulkAssignError(xhr));
            });
        });
    });

    results.on('click', '.el-bulk [data-door]', function () {
        const button = $(this);
        const field = button.data('door');
        const value = String(button.data('value')) === '1' ? 1 : 0;
        const everyone = results.find('.el-bulk-all').is(':checked');
        const picked = selectedIds();
        if (!everyone && !picked.length) {
            if (window.toast) toast('Select people first.', 'er');
            return;
        }
        const total = everyone ? parseInt(results.find('.el-body').attr('data-total') || '0', 10) : picked.length;
        const action = field === 'in_suspended'
            ? (value ? 'Suspend' : 'Open')
            : (value ? 'Close' : 'Open');
        const door = field === 'in_suspended' ? 'IN' : 'OUT';
        window.askConfirm(action + ' the ' + door + ' door for ' + total + ' people?', {
            label: action,
            danger: value === 1,
        }).then(function (ok) {
            if (!ok) return;
            const buttons = results.find('.el-bulk [data-door]').prop('disabled', true);
            const progress = results.find('.el-bulk-progress');
            let lastDoorMessage = '';
            const applyChunk = function (ids, doneCount) {
                if (!ids.length) {
                    buttons.prop('disabled', false);
                    progress.text('');
                    if (window.toast) toast(lastDoorMessage || (action + ' saved for ' + doneCount + ' people.'), 'ok');
                    load();
                    return;
                }
                const chunk = ids.slice(0, 20);
                progress.text(Math.min(doneCount + chunk.length, ids.length + doneCount) + ' of ' + (doneCount + ids.length));
                $.ajax({
                    url: results.find('.el-body').data('doors'),
                    method: 'POST',
                    timeout: 120000,
                    data: { _token: csrf, field: field, value: value, ids: chunk },
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                }).done(function (res) {
                    if (res && res.message) lastDoorMessage = res.message;
                    applyChunk(ids.slice(20), doneCount + chunk.length);
                }).fail(function (xhr) {
                    buttons.prop('disabled', false);
                    progress.text('');
                    if (window.toast) toast(doorError(xhr), 'er');
                    load();
                });
            };
            if (!everyone) {
                applyChunk(picked, 0);
                return;
            }
            const filters = {};
            form.serializeArray().forEach(function (item) {
                if (String(item.value || '').trim() !== '') filters[item.name] = item.value;
            });
            filters._token = csrf;
            filters.preview = 1;
            filters.field = field;
            filters.value = value;
            $.ajax({
                url: results.find('.el-body').data('doors'),
                method: 'POST',
                data: filters,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            }).done(function (res) {
                applyChunk((res && res.ids) || [], 0);
            }).fail(function (xhr) {
                buttons.prop('disabled', false);
                if (window.toast) toast(doorError(xhr), 'er');
            });
        });
    });

    $('#refreshDeviceParity').on('click', function () {
        load({ refresh_devices: 1 });
    });

    results.on('click', '[data-sync]', function () {
        const button = $(this);
        if (button.prop('disabled')) return;
        button.prop('disabled', true);
        $.ajax({
            url: button.data('sync'),
            method: 'POST',
            timeout: 120000,
            data: { _token: csrf },
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
        }).done(function (res) {
            if (window.toast) toast((res && res.message) || 'Face and fingerprint synced.', 'ok');
            load();
        }).fail(function (xhr) {
            if (window.toast) toast(doorError(xhr), 'er');
        }).always(function () {
            button.prop('disabled', false);
        });
    });

    results.on('click', '[data-sync-bulk]', function () {
        const everyone = results.find('.el-bulk-all').is(':checked');
        const picked = selectedIds();
        if (!everyone && !picked.length) {
            if (window.toast) toast('Select people first.', 'er');
            return;
        }
        const total = everyone ? parseInt(results.find('.el-body').attr('data-total') || '0', 10) : picked.length;
        window.askConfirm('Sync face and fingerprint for ' + total + ' people?', {
            label: 'Sync',
        }).then(function (ok) {
            if (!ok) return;
            const buttons = results.find('.el-bulk button').prop('disabled', true);
            const progress = results.find('.el-bulk-progress');
            const applyOne = function (ids, doneCount, failed) {
                if (!ids.length) {
                    buttons.prop('disabled', false);
                    progress.text('');
                    const synced = doneCount - failed;
                    const message = failed
                        ? 'Synced ' + synced + ' people. ' + failed + ' could not be synced.'
                        : 'Synced ' + synced + ' people.';
                    if (window.toast) toast(message, failed ? 'er' : 'ok');
                    load();
                    return;
                }
                progress.text((doneCount + 1) + ' of ' + (doneCount + ids.length));
                $.ajax({
                    url: results.find('.el-body').data('biometrics'),
                    method: 'POST',
                    timeout: 120000,
                    data: { _token: csrf, ids: [ids[0]] },
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                }).done(function () {
                    applyOne(ids.slice(1), doneCount + 1, failed);
                }).fail(function () {
                    applyOne(ids.slice(1), doneCount + 1, failed + 1);
                });
            };
            if (!everyone) {
                applyOne(picked, 0, 0);
                return;
            }
            const filters = {};
            form.serializeArray().forEach(function (item) {
                if (String(item.value || '').trim() !== '') filters[item.name] = item.value;
            });
            filters._token = csrf;
            filters.preview = 1;
            $.ajax({
                url: results.find('.el-body').data('biometrics'),
                method: 'POST',
                data: filters,
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            }).done(function (res) {
                applyOne((res && res.ids) || [], 0, 0);
            }).fail(function (xhr) {
                buttons.prop('disabled', false);
                if (window.toast) toast(doorError(xhr), 'er');
            });
        });
    });

    document.getElementById('confirmButton')?.addEventListener('click', function () {
        const pending = window.__elPendingDelete;
        if (!pending) return;
        pending.dataset.confirmed = '1';
        window.__elPendingDelete = null;
        const modal = document.getElementById('confirmModal');
        if (modal && window.bootstrap) {
            bootstrap.Modal.getOrCreateInstance(modal).hide();
        }
        pending.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    }, true);

    form.on('submit', function (event) {
        event.preventDefault();
        load();
    });

    form.find('[name=q]').on('input', function () {
        window.clearTimeout(timer);
        timer = window.setTimeout(function () { load(); }, 280);
    });

    form.on('change', '[data-filter]', function () {
        if (phone()) return;
        if (this.name === 'salary_min' || this.name === 'salary_max') return;
        load();
    });

    form.on('input', '[name=salary_min], [name=salary_max]', function () {
        if (phone()) return;
        window.clearTimeout(salaryTimer);
        salaryTimer = window.setTimeout(function () { load(); }, 500);
    });

    $('#elAnalyticsBtn').on('click', function () {
        if ($(this).prop('hidden')) return;
        analyticsOpen = !analyticsOpen;
        $('#elSalaryAnalytics').prop('hidden', !analyticsOpen);
        $(this).toggleClass('on', analyticsOpen).attr('aria-expanded', analyticsOpen ? 'true' : 'false');
        if (analyticsOpen) {
            load();
        }
    });

    const sheet = document.getElementById('elFilterSheet');
    const sheetBg = document.getElementById('elFilterBg');
    const sheetAnchor = form.find('.el-toggle').get(0);
    function placeSheet() {
        if (!sheet || !sheetAnchor) return;
        if (phone()) {
            document.body.appendChild(sheetBg);
            document.body.appendChild(sheet);
        } else if (sheet.nextElementSibling !== sheetAnchor) {
            sheetAnchor.parentNode.insertBefore(sheet, sheetAnchor);
            sheetAnchor.parentNode.insertBefore(sheetBg, sheetAnchor);
        }
    }
    placeSheet();
    let sheetSnapshot = null;
    function setSheet(open) {
        if (!sheet) return;
        if (open) {
            const els = form.get(0).elements;
            sheetSnapshot = {
                role_id: $(els.role_id).val(),
                department_id: $(els.department_id).val(),
                employment_status_id: $(els.employment_status_id).val(),
                salary_type: $(els.salary_type).val(),
                biometric_sync: els.biometric_sync ? String(els.biometric_sync.value || '') : '',
                checklist: els.checklist ? String(els.checklist.value || '') : '',
                salary_sort: els.salary_sort ? String(els.salary_sort.value || '') : '',
                salary_min: els.salary_min ? String(els.salary_min.value || '') : '',
                salary_max: els.salary_max ? String(els.salary_max.value || '') : '',
            };
        }
        document.body.classList.toggle('directory-filter-open', open);
        sheet.classList.toggle('open', open);
        if (sheetBg) sheetBg.classList.toggle('open', open);
        $('#elFilterOpen').attr('aria-expanded', open ? 'true' : 'false');
    }
    function restoreSheet() {
        if (!sheetSnapshot) return;
        $(form.get(0).elements.role_id).val(sheetSnapshot.role_id).trigger('change.select2');
        $(form.get(0).elements.department_id).val(sheetSnapshot.department_id).trigger('change.select2');
        $(form.get(0).elements.employment_status_id).val(sheetSnapshot.employment_status_id).trigger('change.select2');
        $(form.get(0).elements.salary_type).val(sheetSnapshot.salary_type).trigger('change.select2');
        if (form.get(0).elements.biometric_sync) {
            $(form.get(0).elements.biometric_sync).val(sheetSnapshot.biometric_sync).trigger('change.select2');
        }
        if (form.get(0).elements.checklist) {
            $(form.get(0).elements.checklist).val(sheetSnapshot.checklist).trigger('change.select2');
        }
        if (form.get(0).elements.salary_sort) {
            $(form.get(0).elements.salary_sort).val(sheetSnapshot.salary_sort || '');
        }
        if (form.get(0).elements.salary_min) {
            $(form.get(0).elements.salary_min).value = sheetSnapshot.salary_min || '';
        }
        if (form.get(0).elements.salary_max) {
            $(form.get(0).elements.salary_max).value = sheetSnapshot.salary_max || '';
        }
    }
    $('#elFilterOpen').on('click', function () { setSheet(true); });
    $('#elFilterClose, #elFilterBg').on('click', function () {
        restoreSheet();
        setSheet(false);
    });
    $('#elFilterApply').on('click', function () {
        setSheet(false);
        load();
    });
    function paintFilterMark() {
        const els = form.get(0).elements;
        const active = String(els.role_id?.value || '') !== ''
            || String(els.department_id?.value || '') !== ''
            || String(els.employment_status_id?.value || '') !== ''
            || String(els.salary_type?.value || '') !== ''
            || String(els.biometric_sync?.value || '') !== ''
            || String(els.checklist?.value || '') !== ''
            || String(els.salary_sort?.value || '') !== ''
            || String(els.salary_min?.value || '') !== ''
            || String(els.salary_max?.value || '') !== '';
        $('#elFilterOpen').toggleClass('on', active);
    }
    paintFilterMark();
    syncDevSalaryUi();
    window.addEventListener('resize', function () {
        if (mobileMode !== !!phone()) {
            mobileMode = !!phone();
            document.documentElement.classList.toggle('directory-phone', mobileMode);
            setSheet(false);
            window.__hrmsReloadSidebarEmployeeTree?.();
            load();
        }
        placeSheet();
        setView(localStorage.getItem('employees.view') || 'list');
    });

    $('#employeeReset').on('click', function () {
        form.find('[name=q]').val('');
        form.find('[name="blocked"]').val('');
        $(form.get(0).elements).filter('[data-filter]').each(function () {
            const select = $(this);
            select.val('');
            if (select.data('select2')) {
                select.trigger('change.select2');
            }
        });
        clearSalaryFilters();
        sheetSnapshot = null;
        results.find('[data-page-size]').val('12');
        form.find('input[name=per_page]').val('12');
        setSheet(false);
        load();
    });

    form.find('[data-view]').on('click', function () {
        setView($(this).data('view'));
    });

    results.on('click', '.el-pages a', function (event) {
        event.preventDefault();
        const href = $(this).attr('href');
        if (!href) return;
        const page = new URL(href, window.location.origin).searchParams.get('page');
        load(page ? { page: page } : {});
    });

    results.on('click', 'button.ac-item', function (event) {
        event.preventDefault();
        event.stopPropagation();
        const button = $(this);
        if (button.hasClass('wait')) return;
        if ($(event.target).closest('.ac-x').length) {
            removeCredential(button);
            return;
        }
        const url = this.getAttribute('data-url');
        const kind = this.getAttribute('data-kind');
        if (!url || !kind) return;
        const body = { kind: kind };
        if (kind === 'password') {
            const pin = window.prompt('Terminal password, 4 to 8 digits');
            if (!pin) return;
            body.password = pin;
        }
        const modal = document.getElementById('credentialMachineModal');
        const list = document.getElementById('credentialMachineList');
        if (!modal || !list || !list.querySelector('[data-device]')) {
            if (window.toast) window.toast('Add a face terminal before collecting a credential.', 'er');
            return;
        }
        const labels = { face: 'Face', finger: 'Finger', card: 'Card', password: 'Password' };
        document.getElementById('credentialMachineTitle').textContent = 'Add ' + (labels[kind] || 'credential') + ' on a terminal';
        const err = document.getElementById('credentialMachineError');
        if (err) {
            err.hidden = true;
            err.textContent = '';
        }
        modal.dataset.url = url;
        modal.dataset.kind = kind;
        modal.dataset.password = body.password || '';
        modal.dataset.button = '';
        button.addClass('cred-pending');
        bootstrap.Modal.getOrCreateInstance(modal).show();
    });

    document.getElementById('credentialMachineModal')?.addEventListener('hidden.bs.modal', function () {
        document.querySelectorAll('button.ac-item.cred-pending').forEach(function (node) {
            node.classList.remove('cred-pending');
        });
    });

    document.getElementById('credentialMachineList')?.addEventListener('click', function (event) {
        const choice = event.target.closest('[data-device]');
        const modal = document.getElementById('credentialMachineModal');
        const pending = document.querySelector('button.ac-item.cred-pending');
        const err = document.getElementById('credentialMachineError');
        if (!choice || !modal || !pending || choice.classList.contains('cred-busy')) return;
        if (err) {
            err.hidden = true;
            err.textContent = '';
        }
        const button = $(pending);
        const kind = modal.dataset.kind;
        const body = { kind: kind, device_id: choice.getAttribute('data-device') };
        if (modal.dataset.password) body.password = modal.dataset.password;
        const name = choice.getAttribute('data-name') || 'the terminal';
        const url = modal.dataset.url;
        choice.classList.add('cred-busy');
        button.addClass('wait');
        if ((kind === 'face' || kind === 'finger') && err) {
            err.hidden = false;
            err.className = 'cred-machine-error is-wait';
            err.textContent = kind === 'face'
                ? 'Look at ' + name + ' now. Stay still until the camera finishes.'
                : 'Place one finger on ' + name + '. Wait until it finishes.';
        }
        $.ajax({
            url: url,
            method: 'POST',
            data: body,
            timeout: 75000,
            headers: { 'X-CSRF-TOKEN': csrf }
        }).done(function (data) {
            paintCounts(button.closest('.ac-cred'), data.counts || {}, data.slots || null);
            if (window.toast) window.toast(data.message || 'Sent to the terminal.');
            watchCredentials(button.closest('.ac-cred'));
            choice.classList.remove('is-offline');
            choice.classList.add('is-online');
            choice.setAttribute('data-online', '1');
            const state = choice.querySelector('.cred-machine-state');
            if (state) state.textContent = 'Online';
            pending.classList.remove('cred-pending');
            bootstrap.Modal.getInstance(modal)?.hide();
        }).fail(function (xhr) {
            const message = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'The terminal could not be updated.';
            if (window.toast) window.toast(message, 'er', 9000);
            if (/offline/i.test(message)) {
                choice.classList.remove('is-online');
                choice.classList.add('is-offline');
                choice.setAttribute('data-online', '0');
                const state = choice.querySelector('.cred-machine-state');
                if (state) state.textContent = 'Offline';
            } else {
                choice.classList.remove('is-offline');
                choice.classList.add('is-online');
                choice.setAttribute('data-online', '1');
                const state = choice.querySelector('.cred-machine-state');
                if (state) state.textContent = 'Online';
            }
            if (err) {
                err.className = 'cred-machine-error';
                err.textContent = message;
                err.hidden = false;
            }
        }).always(function () {
            choice.classList.remove('cred-busy');
            button.removeClass('wait');
        });
    });

    function removeCredential(button) {
        const pairs = (button.attr('data-slots') || '').split(',').filter(Boolean).map(function (pair) {
            const parts = pair.split(':');
            return { id: parts[0], slot: parts[1] || parts[0] };
        });
        if (!pairs.length) return;
        const kind = button.attr('data-kind');
        const run = function (target) {
            if (!target) return;
            button.addClass('wait');
            $.ajax({
                url: button.attr('data-remove') + '/' + target.id,
                method: 'DELETE',
                timeout: 60000,
                headers: { 'X-CSRF-TOKEN': csrf }
            }).done(function (data) {
                paintCounts(button.closest('.ac-cred'), data.counts || {}, data.slots || null);
                if (window.toast) window.toast(data.message || 'Removed from the terminal.');
            }).fail(function (xhr) {
                const message = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'The terminal could not remove it.';
                if (window.toast) window.toast(message, 'er');
            }).always(function () {
                button.removeClass('wait');
            });
        };

        if (pairs.length > 1) {
            const answer = window.prompt('Remove which ' + kind + '? ' + pairs.map(function (pair) { return pair.slot; }).join(', '), pairs[pairs.length - 1].slot);
            if (!answer) return;
            run(pairs.find(function (pair) { return pair.slot === answer; }));
            return;
        }

        const label = kind === 'finger' ? @json(__('fingerprint')) : kind;
        window.askConfirm(
            @json(__('Remove this :item from the employee record and the face terminal? This cannot be undone.')).replace(':item', label),
            { label: @json(__('Remove')), danger: true }
        ).then(function (ok) {
            if (ok) run(pairs[0]);
        });
    }

    function paintCounts(box, counts, slots) {
        box.find('.ac-item').each(function () {
            const kind = this.getAttribute('data-kind');
            const total = counts[kind] || 0;
            const item = $(this);
            item.find('b').text(total);
            item.toggleClass('on', total > 0);
            if (slots && slots[kind]) {
                this.setAttribute('data-slots', slots[kind].map(function (row) { return row.id + ':' + row.slot; }).join(','));
            } else if (slots) {
                this.setAttribute('data-slots', '');
            }
            let mark = item.find('.ac-x');
            const removable = total > 0 && (kind === 'face' || kind === 'finger');
            if (removable && !mark.length) {
                mark = $('<span class="ac-x" title="Remove">×</span>');
                item.append(mark);
            }
            mark.toggle(removable);
        });
    }

    function watchCredentials(box) {
        const url = box.attr('data-state');
        if (!url) return;
        const previous = box.data('watchTimer');
        if (previous) window.clearInterval(previous);
        let tries = 0;
        const timer = window.setInterval(function () {
            tries += 1;
            $.getJSON(url).done(function (data) {
                paintCounts(box, data.counts || {}, data.slots || null);
            });
            if (tries >= 36) {
                window.clearInterval(timer);
                box.removeData('watchTimer');
            }
        }, 5000);
        box.data('watchTimer', timer);
    }

    bindRowActions();

    if (mobileMode && !results.find('.directory-mobile').length) load();

    function liveDoorSwitches() {
        if (phone()) return;
        if (document.hidden || results.hasClass('is-loading')) return;
        if (results.find('.el-bulk [data-door]:disabled').length) return;
        if (String(results.find('.el-bulk-progress').text() || '').trim() !== '') return;
        const query = params();
        $.ajax({
            url: url + (query ? '?' + query : ''),
            method: 'GET',
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            data: { partial: 1 },
        }).done(function (html) {
            const incoming = $('<div>').html(html);
            incoming.find('[data-employee-row]').each(function () {
                const srcRow = $(this);
                const rowId = srcRow.attr('data-employee-row');
                const rows = results.find('[data-employee-row="' + rowId + '"]');
                if (!rows.length) return;
                ['in_suspended', 'out_door_closed'].forEach(function (field) {
                    const src = srcRow.find('.el-door-toggle[data-field="' + field + '"]').first();
                    if (!src.length) return;
                    applyDoorState(rows, field, !src.prop('checked'), src.prop('disabled'));
                });
            });
        });
    }
    if (!window.__hrmsEmployeeDoorLive) {
        window.__hrmsEmployeeDoorLive = window.setInterval(liveDoorSwitches, 8000);
    }

    window.__hrmsApplyEmployeeTreeFilter = function (roleId, departmentId, blocked) {
        const roleEl = $(form.get(0).elements.role_id);
        const deptEl = $(form.get(0).elements.department_id);
        roleEl.val(roleId || '');
        deptEl.val(departmentId || '');
        form.find('[name="blocked"]').val(phone() ? '0' : (blocked === '0' || blocked === '1' ? blocked : ''));
        if (roleEl.data('select2')) roleEl.trigger('change.select2');
        if (deptEl.data('select2')) deptEl.trigger('change.select2');
        load();
    };

    const teamModalEl = document.getElementById('assignedTeamModal');
    const teamModal = teamModalEl && window.bootstrap ? bootstrap.Modal.getOrCreateInstance(teamModalEl) : null;
    const teamBody = $('#assignedTeamBody');
    const teamSummary = $('#assignedTeamSummary');
    const teamSubtitle = $('#assignedTeamSubtitle');
    const teamSearch = $('#assignedTeamSearch');
    let currentTeamPayload = null;

    function escHtml(text) {
        return $('<div>').text(text == null ? '' : String(text)).html();
    }

    function filterBranch(nodes, query) {
        if (!query) return nodes;
        const matched = [];
        nodes.forEach(function (node) {
            const hay = [node.full_name, node.employee_code, node.role_name, node.department_name].filter(Boolean).join(' ').toLowerCase();
            const filteredChildren = filterBranch(node.children || [], query);
            if (hay.includes(query) || filteredChildren.length > 0) {
                matched.push(Object.assign({}, node, { children: filteredChildren }));
            }
        });
        return matched;
    }

    function renderBranch(nodes) {
        return nodes.map(function (node) {
            const hasKids = Array.isArray(node.children) && node.children.length > 0;
            const rolePill = node.role_name ? '<span class="b ok">' + escHtml(node.role_name) + '</span>' : '';
            const deptPill = node.department_name ? '<span class="b">' + escHtml(node.department_name) + '</span>' : '';
            const countPill = node.total_count > 0
                ? '<span class="b wn" title="' + @json(__('Subordinates under this person')) + '">+' + escHtml(node.total_count) + '</span>'
                : '';

            return '<div class="at-node">'
                + '<div class="at-card">'
                + '<div class="at-card-main">'
                + (hasKids
                    ? '<button type="button" class="at-toggle" aria-expanded="true" title="' + @json(__('Toggle team')) + '"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button>'
                    : '<span class="at-spacer"></span>')
                + '<div class="at-info">'
                + '<a href="' + escHtml(node.url) + '"><b>' + escHtml(node.full_name) + '</b></a>'
                + '<small>' + escHtml(node.employee_code) + '</small>'
                + '</div>'
                + '</div>'
                + '<div class="at-meta">' + rolePill + deptPill + countPill + '</div>'
                + '</div>'
                + (hasKids ? '<div class="at-children">' + renderBranch(node.children) + '</div>' : '')
                + '</div>';
        }).join('');
    }

    function paintAssignedModal() {
        if (!currentTeamPayload) return;
        const summaryChips = (currentTeamPayload.role_summary || []).map(function (role) {
            const deptText = (role.departments || []).map(function (d) { return d.name + ' (' + d.count + ')'; }).join(', ');
            return '<span class="at-role-chip"><b>' + escHtml(role.role_name) + ' (' + escHtml(role.count) + ')</b>'
                + (deptText ? '<small>' + escHtml(deptText) + '</small>' : '') + '</span>';
        }).join('');
        teamSummary.html(summaryChips);

        const q = String(teamSearch.val() || '').trim().toLowerCase();
        const filtered = filterBranch(currentTeamPayload.tree || [], q);
        if (!filtered.length) {
            teamBody.html('<div class="text-center text-muted py-4">' + @json(__('No assigned employees match.')) + '</div>');
            return;
        }
        teamBody.html(renderBranch(filtered));
    }

    $(document).on('click', '[data-assigned-url]', function (event) {
        event.preventDefault();
        event.stopPropagation();
        const btn = $(this);
        const targetUrl = btn.data('assigned-url');
        const name = btn.data('assigned-name') || '';
        const code = btn.data('assigned-code') || '';
        currentTeamPayload = null;
        teamSearch.val('');
        teamSummary.empty();
        $('#assignedTeamTitle').text(name + ' — ' + @json(__('Assigned Team')));
        teamSubtitle.text(code);
        teamBody.html('<div class="text-center text-muted py-4">' + @json(__('Loading assigned team...')) + '</div>');
        if (teamModal) teamModal.show();

        $.getJSON(targetUrl).done(function (res) {
            currentTeamPayload = res;
            const parentMeta = res.parent ? (res.parent.employee_code + (res.parent.role_name ? ' · ' + res.parent.role_name : '') + (res.parent.department_name ? ' · ' + res.parent.department_name : '')) : code;
            teamSubtitle.text(parentMeta + ' · ' + @json(__('Direct:')) + ' ' + (res.direct_count || 0) + ' · ' + @json(__('Total assigned:')) + ' ' + (res.total_count || 0));
            paintAssignedModal();
        }).fail(function () {
            teamBody.html('<div class="text-center text-danger py-4">' + @json(__('Could not load assigned employees.')) + '</div>');
        });
    });

    teamSearch.on('input', paintAssignedModal);
    teamBody.on('click', '.at-toggle', function () {
        const btn = $(this);
        const kids = btn.closest('.at-node').children('.at-children');
        const open = btn.attr('aria-expanded') === 'true';
        btn.attr('aria-expanded', open ? 'false' : 'true');
        kids.prop('hidden', open);
    });

    const shareCredModalEl = document.getElementById('shareCredentialsModal');
    if (shareCredModalEl) {
        const shareCredForm = $('#shareCredentialsForm');
        const shareCredDeptWrap = $('#shareCredDeptWrap');
        const shareCredDept = $('#shareCredDept');
        const shareCredStatus = $('#shareCredStatus');
        const shareCredAutoGen = $('#shareCredAutoGen');
        const shareCredSummary = $('#shareCredSummary');
        const shareCredSummaryText = $('#shareCredSummaryText');
        const shareCredBadges = $('#shareCredSummaryBadges');
        const shareCredSubmit = $('#shareCredSubmit');
        const previewUrl = shareCredForm.attr('data-preview-url');
        let sharePreviewReq = null;
        let shareCredTotal = 0;

        function currentShareScope() {
            return String(shareCredForm.find('input[name="scope"]:checked').val() || 'all');
        }

        function initShareDeptSelect2() {
            if (!shareCredDept.length || !$.fn.select2) return;
            if (shareCredDept.hasClass('select2-hidden-accessible')) return;
            shareCredDept.select2({
                width: '100%',
                dropdownParent: $('#shareCredentialsModal'),
                minimumResultsForSearch: 0,
                placeholder: @json(__('Choose a department...')),
                scrollAfterSelect: false,
            });
        }

        function syncShareCredScopeUi() {
            const scope = currentShareScope();
            shareCredForm.find('[data-scope-card]').each(function () {
                const card = $(this);
                card.toggleClass('is-on', card.attr('data-scope-card') === scope);
            });
            shareCredDeptWrap.prop('hidden', scope !== 'single');
            shareCredDept.prop('required', scope === 'single');
            if (scope === 'single' && shareCredModalEl.classList.contains('show')) {
                initShareDeptSelect2();
            }
        }

        function refreshShareCredPreview() {
            if (!previewUrl) return;
            const scope = currentShareScope();
            const deptId = String(shareCredDept.val() || '');
            const status = String(shareCredStatus.val() || 'active');

            if (scope === 'single' && !deptId) {
                shareCredTotal = 0;
                shareCredSummary.removeClass('is-empty');
                shareCredSummaryText.text(@json(__('Select a department above to preview matching employees.')));
                shareCredBadges.empty();
                shareCredSubmit.prop('disabled', false);
                return;
            }

            if (sharePreviewReq) sharePreviewReq.abort();
            shareCredSummary.removeClass('is-empty');
            shareCredSummaryText.text(@json(__('Checking matching employees...')));
            shareCredBadges.empty();

            sharePreviewReq = $.getJSON(previewUrl, {
                scope: scope,
                department_id: scope === 'single' ? deptId : '',
                status: status,
            }).done(function (res) {
                const total = Number(res.total || 0);
                const ready = Number(res.with_password || 0);
                const missing = Number(res.missing_password || 0);
                shareCredTotal = total;

                if (total === 0) {
                    shareCredSummary.addClass('is-empty');
                    shareCredSummaryText.text(@json(__('No employees match the selected filters.')));
                    shareCredBadges.empty();
                    shareCredSubmit.prop('disabled', true);
                    return;
                }

                const targetLabel = res.department_name
                    ? res.department_name
                    : @json(__('All departments'));
                shareCredSummary.removeClass('is-empty');
                shareCredSummaryText.text(total + ' ' + (total === 1 ? @json(__('employee')) : @json(__('employees'))) + ' · ' + targetLabel);
                let badges = '<span class="b ok">' + ready + ' ' + @json(__('ready')) + '</span>';
                if (missing > 0) {
                    const willGen = shareCredAutoGen.is(':checked');
                    badges += '<span class="b wn">' + missing + ' ' + (willGen ? @json(__('auto-generate')) : @json(__('no password'))) + '</span>';
                }
                shareCredBadges.html(badges);
                shareCredSubmit.prop('disabled', false);
            }).fail(function (xhr) {
                if (xhr.statusText === 'abort') return;
                shareCredTotal = -1;
                shareCredSummary.addClass('is-empty');
                shareCredSummaryText.text(@json(__('Could not preview count right now.')));
                shareCredBadges.empty();
                shareCredSubmit.prop('disabled', false);
            });
        }

        shareCredModalEl.addEventListener('show.bs.modal', function () {
            const activeDept = String($(form.get(0).elements.department_id).val() || '');
            const activeBlocked = String(form.find('[name="blocked"]').val() || '');
            if (activeDept) {
                shareCredForm.find('input[name="scope"][value="single"]').prop('checked', true);
                shareCredDept.val(activeDept).trigger('change.select2');
            } else {
                shareCredForm.find('input[name="scope"][value="all"]').prop('checked', true);
            }
            if (shareCredStatus.is('select')) {
                const targetStatus = activeBlocked === '1' ? 'blocked' : (activeBlocked === '0' ? 'active' : 'active');
                shareCredStatus.val(targetStatus);
            }
            syncShareCredScopeUi();
        });

        shareCredModalEl.addEventListener('shown.bs.modal', function () {
            if (currentShareScope() === 'single') {
                initShareDeptSelect2();
            }
            refreshShareCredPreview();
        });

        shareCredForm.on('change', 'input[name="scope"]', function () {
            syncShareCredScopeUi();
            refreshShareCredPreview();
        });
        shareCredDept.on('change', refreshShareCredPreview);
        shareCredStatus.on('change', refreshShareCredPreview);
        shareCredAutoGen.on('change', refreshShareCredPreview);

        shareCredForm.on('submit', function (event) {
            const scope = currentShareScope();
            const deptId = String(shareCredDept.val() || '');
            if (scope === 'single' && !deptId) {
                event.preventDefault();
                if (window.toast) toast(@json(__('Please select a department first.')), 'er');
                return;
            }
            if (shareCredTotal === 0) {
                event.preventDefault();
                if (window.toast) toast(@json(__('No employees match the selected department and status.')), 'er');
                return;
            }
            if (window.toast) toast(@json(__('Downloading ID & Password Excel...')), 'ok');
            const modal = window.bootstrap ? bootstrap.Modal.getInstance(shareCredModalEl) : null;
            if (modal) {
                setTimeout(function () { modal.hide(); }, 180);
            }
        });
    }

    // Hidden list salary column: ?devmode=1 → 6-char A–Z/0–9 boxes → unlock until tab hide / refresh.
    // Stay unlocked across list pagination, filters, and per-page changes (partial ajax).
    (function () {
        const want = new URL(window.location.href).searchParams.get('devmode') === '1';
        if (!want) return;

        const gate = $('#elDevGate');
        const cells = gate.find('.el-devgate-cell');
        const err = $('#elDevGateErr');
        const unlockUrl = @json(route('employees.dev-mode.unlock'));
        const lockUrl = @json(route('employees.dev-mode.lock'));
        let locking = false;
        let gateOpen = false;

        function cleanChar(value) {
            const match = String(value || '').toUpperCase().match(/[A-Z0-9]/);
            return match ? match[0] : '';
        }

        function readCode() {
            return cells.map(function () { return cleanChar(this.value); }).get().join('');
        }

        function clearCells() {
            cells.val('').removeClass('is-filled is-bad');
        }

        function focusCell(index) {
            const cell = cells.eq(Math.max(0, Math.min(5, index)));
            cell.trigger('focus').trigger('select');
        }

        function fillFrom(start, text) {
            const chars = String(text || '').toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 6 - start).split('');
            chars.forEach(function (ch, offset) {
                cells.eq(start + offset).val(ch).addClass('is-filled');
            });
            const next = start + chars.length;
            if (next < 6) focusCell(next);
            else {
                focusCell(5);
                if (readCode().length === 6) tryUnlock();
            }
        }

        function openGate() {
            gateOpen = true;
            detUnlocked = false;
            err.prop('hidden', true);
            clearCells();
            gate.prop('hidden', false);
            setTimeout(function () { focusCell(0); }, 30);
        }

        function closeGate() {
            gateOpen = false;
            gate.prop('hidden', true);
            clearCells();
        }

        function lockNow(reloadList) {
            if (locking) return;
            locking = true;
            detUnlocked = false;
            analyticsOpen = false;
            clearSalaryFilters();
            const done = function () {
                locking = false;
                if (reloadList !== false) {
                    load();
                    if (want) openGate();
                } else {
                    syncDevSalaryUi();
                }
            };
            if (reloadList === false) {
                try {
                    const body = new FormData();
                    body.append('_token', csrf);
                    if (navigator.sendBeacon) {
                        navigator.sendBeacon(lockUrl, body);
                        locking = false;
                        syncDevSalaryUi();
                        return;
                    }
                } catch (e) {}
            }
            $.ajax({ url: lockUrl, method: 'POST', data: { _token: csrf }, async: reloadList !== false }).always(done);
        }

        function tryUnlock() {
            const code = readCode();
            if (code.length !== 6) {
                err.prop('hidden', false);
                cells.addClass('is-bad');
                focusCell(code.length || 0);
                return;
            }
            err.prop('hidden', true);
            cells.removeClass('is-bad');
            $.post(unlockUrl, { _token: csrf, code: code })
                .done(function () {
                    detUnlocked = true;
                    closeGate();
                    keepDevModeInUrl();
                    load();
                })
                .fail(function () {
                    err.prop('hidden', false);
                    cells.addClass('is-bad');
                    clearCells();
                    focusCell(0);
                });
        }

        $('#elDevGateGo').on('click', tryUnlock);
        $('#elDevGateCancel').on('click', function () {
            closeGate();
            const next = new URL(window.location.href);
            next.searchParams.delete('devmode');
            window.history.replaceState({}, '', next.pathname + next.search);
        });

        cells.on('focus', function () {
            $(this).trigger('select');
        });

        cells.on('keydown', function (event) {
            const index = Number($(this).data('i'));
            if (event.key === 'Enter') {
                event.preventDefault();
                tryUnlock();
                return;
            }
            if (event.key === 'Backspace') {
                event.preventDefault();
                if (this.value) {
                    this.value = '';
                    $(this).removeClass('is-filled');
                } else if (index > 0) {
                    cells.eq(index - 1).val('').removeClass('is-filled');
                    focusCell(index - 1);
                }
                err.prop('hidden', true);
                cells.removeClass('is-bad');
                return;
            }
            if (event.key === 'ArrowLeft' && index > 0) {
                event.preventDefault();
                focusCell(index - 1);
                return;
            }
            if (event.key === 'ArrowRight' && index < 5) {
                event.preventDefault();
                focusCell(index + 1);
                return;
            }
            if (event.key.length === 1 && !event.ctrlKey && !event.metaKey && !event.altKey) {
                const ch = cleanChar(event.key);
                if (!ch) {
                    event.preventDefault();
                    return;
                }
                event.preventDefault();
                this.value = ch;
                $(this).addClass('is-filled');
                err.prop('hidden', true);
                cells.removeClass('is-bad');
                if (index < 5) focusCell(index + 1);
                else if (readCode().length === 6) tryUnlock();
            }
        });

        cells.on('input', function () {
            const index = Number($(this).data('i'));
            const raw = String(this.value || '');
            if (raw.length > 1) {
                fillFrom(index, raw);
                return;
            }
            const ch = cleanChar(raw);
            this.value = ch;
            $(this).toggleClass('is-filled', !!ch);
            if (ch && index < 5) focusCell(index + 1);
            if (ch && index === 5 && readCode().length === 6) tryUnlock();
        });

        cells.on('paste', function (event) {
            event.preventDefault();
            const index = Number($(this).data('i'));
            const text = (event.originalEvent.clipboardData || window.clipboardData).getData('text');
            fillFrom(index, text);
        });

        // Lock only when the tab is hidden or the document is unloading — not on
        // window blur (pagination / focus changes were incorrectly locking unlock).
        document.addEventListener('visibilitychange', function () {
            if (document.hidden && detUnlocked) lockNow(true);
        });
        window.addEventListener('pagehide', function () {
            if (detUnlocked) lockNow(false);
        });

        openGate();
    })();
})(jQuery);
</script>
@endpush
