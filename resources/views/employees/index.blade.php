@extends('layouts.app')
@section('title', __('Employees'))
@section('content')
    <div class="ph">
        <div>
            <h1>{{ __('Employees') }}</h1>
            <p id="elMeta">{{ __(':count people in your scope', ['count' => $employees->total()]) }}</p>
        </div>
        <div class="ac">
            @permission('employees.create')
                <a class="btn" href="{{ route('employees.import') }}"><x-i name="dl" :size="14" />{{ __('Import') }}</a>
            @endpermission
            @permission('employees.view')
                <a class="btn" id="elExportBtn" href="{{ route('employees.export') }}"><x-i name="dl" :size="14" />{{ __('Export') }}</a>
            @endpermission
            @permission('employees.create')
                <a class="btn pr" href="{{ route('employees.create') }}"><x-i name="plus" :size="14" />{{ __('Add employee') }}</a>
            @endpermission
        </div>
    </div>

    <section class="card el" id="employeeList" data-url="{{ route('employees.index') }}">
        <form class="tbar el-bar" id="employeeFilters" data-ajax-filter method="get" action="{{ route('employees.index') }}">
            <div class="el-find">
                <div class="sr el-search">
                    <span><x-i name="search" /></span>
                    <input type="search" name="q" value="{{ request('q') }}" placeholder="{{ __('Search name, code, email…') }}" autocomplete="off">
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
                        <option value="{{ $status->id }}" @selected(request('employment_status_id') == $status->id)>{{ $status->name }}</option>
                    @endforeach
                </select>
                <select class="in" name="biometric_sync" data-filter form="employeeFilters">
                    <option value="">{{ __('All IN/OUT sync') }}</option>
                    <option value="mismatch" @selected(request('biometric_sync') === 'mismatch')>{{ __('IN ≠ OUT (Needs sync)') }}</option>
                    <option value="synced" @selected(request('biometric_sync') === 'synced')>{{ __('IN = OUT (Synced)') }}</option>
                    <option value="missing" @selected(request('biometric_sync') === 'missing')>{{ __('No face & finger') }}</option>
                </select>
                <div class="el-sheet-actions">
                    <button class="btn el-reset" type="button" id="employeeReset" title="Reset filters">
                        <x-i name="reset" :size="14" />{{ __('Reset') }}
                    </button>
                    <button class="btn pr" id="elFilterApply" type="button">{{ __('Apply') }}</button>
                </div>
            </div>
            <div class="el-sheet-bg" id="elFilterBg"></div>
            <div class="sp"></div>
            <button class="btn" type="button" id="refreshDeviceParity" title="{{ __('Refresh IN & OUT device status') }}">
                <x-i name="reset" :size="15" />{{ __('Check IN/OUT') }}
            </button>
            <div class="el-toggle" role="group" aria-label="{{ __('View mode') }}">
                <button class="ib on" type="button" data-view="list" title="List view" aria-pressed="true"><x-i name="list" :size="16" /></button>
                <button class="ib" type="button" data-view="block" title="Block view" aria-pressed="false"><x-i name="grid" :size="16" /></button>
            </div>
        </form>

        <div class="el-wrap" id="employeeResults" data-view="list">
            @include('employees._list', ['employees' => $employees, 'canEdit' => $canEdit, 'canDelete' => $canDelete, 'canBlock' => $canBlock, 'deviceParity' => $deviceParity ?? [], 'assignedCounts' => $assignedCounts ?? []])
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
@endsection

@push('scripts')
<script>
(function ($) {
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

    const phone = function () { return window.matchMedia('(max-width: 700px)').matches; };
    let loadingMore = false;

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
        if (!data.some((item) => item.name === 'per_page')) {
            const size = results.find('[data-page-size]').val() || new URL(window.location.href).searchParams.get('per_page');
            if (size) data.push({ name: 'per_page', value: size });
        }
        if (extra) {
            Object.keys(extra).forEach((key) => data.push({ name: key, value: extra[key] }));
        }
        return $.param(data);
    }

    function load(extra, append) {
        if (req) req.abort();
        if (!append) results.addClass('is-loading');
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
            data: { partial: 1 },
        }).done(function (html) {
            const incoming = $('<div>').html(html);
            const body = incoming.find('.el-body');
            if (append) {
                results.find('.el-blocks').append(body.find('.el-card'));
                results.find('tbody').append(body.find('tbody').children());
                const host = results.find('.el-body');
                host.attr('data-page', body.attr('data-page'));
                host.attr('data-last', body.attr('data-last'));
                results.find('.el-pgn').replaceWith(body.find('.el-pgn'));
            } else {
                results.html(html);
            }
            const shown = results.find('.el-body');
            const total = shown.attr('data-total');
            if (typeof total !== 'undefined') {
                meta.text(peopleInScope.replace(':count', total));
            }
            if (!append && window.history && window.history.replaceState) {
                window.history.replaceState({}, '', nextUrl);
            }
            bindRowActions();
            paintFilterMark();
            if (typeof window.__hrmsSyncSidebarEmployeeTree === 'function') {
                window.__hrmsSyncSidebarEmployeeTree(
                    form.find('[name="role_id"]').val(),
                    form.find('[name="department_id"]').val()
                );
            }
        }).fail(function (xhr) {
            if (xhr.statusText === 'abort') return;
            meta.text('Could not refresh the list');
        }).always(function () {
            if (req !== current) return;
            results.removeClass('is-loading');
            loadingMore = false;
            req = null;
        });
    }

    results.on('hrms:list-updated', function () {
        bindRowActions();
    });

    function applyBlockedState(row, blocked) {
        row.toggleClass('el-blocked', blocked);
        row.find('.el-block-label').text(blocked ? 'Blocked' : 'Active');
        row.find('.el-block-switch').attr('title', blocked ? 'Blocked — click to unblock' : 'Active — click to block');
    }

    function bindRowActions() {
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

        results.find('.el-block-toggle').off('change.elBlock').on('change.elBlock', function () {
            const input = $(this);
            const blocked = input.is(':checked');
            const row = input.closest('[data-employee-row]');
            input.prop('disabled', true);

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
                applyBlockedState(row, !!(res && res.is_blocked));
                input.prop('checked', !!(res && res.is_blocked));
            }).fail(function (xhr) {
                input.prop('checked', !blocked);
                if (window.toast) toast((xhr.responseJSON && xhr.responseJSON.message) || 'Could not update block status.', 'er');
            }).always(function () {
                input.prop('disabled', false);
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
            const applyChunk = function (ids, doneCount) {
                if (!ids.length) {
                    buttons.prop('disabled', false);
                    progress.text('');
                    if (window.toast) toast(action + ' saved for ' + doneCount + ' people. The terminals are updating.', 'ok');
                    load();
                    return;
                }
                const chunk = ids.slice(0, 20);
                progress.text(Math.min(doneCount + chunk.length, ids.length + doneCount) + ' of ' + (doneCount + ids.length));
                $.ajax({
                    url: results.find('.el-body').data('doors'),
                    method: 'POST',
                    data: { _token: csrf, field: field, value: value, ids: chunk },
                    headers: { 'X-Requested-With': 'XMLHttpRequest' },
                }).done(function () {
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
        load();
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
            sheetSnapshot = {
                department_id: $(form.get(0).elements.department_id).val(),
                employment_status_id: $(form.get(0).elements.employment_status_id).val(),
            };
        }
        sheet.classList.toggle('open', open);
        if (sheetBg) sheetBg.classList.toggle('open', open);
        $('#elFilterOpen').attr('aria-expanded', open ? 'true' : 'false');
    }
    function restoreSheet() {
        if (!sheetSnapshot) return;
        $(form.get(0).elements.department_id).val(sheetSnapshot.department_id).trigger('change.select2');
        $(form.get(0).elements.employment_status_id).val(sheetSnapshot.employment_status_id).trigger('change.select2');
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
        const active = String($(form.get(0).elements.role_id).val() || '') !== ''
            || String($(form.get(0).elements.department_id).val() || '') !== ''
            || String($(form.get(0).elements.employment_status_id).val() || '') !== '';
        $('#elFilterOpen').toggleClass('on', active);
    }
    paintFilterMark();
    window.addEventListener('resize', function () {
        placeSheet();
        setView(localStorage.getItem('employees.view') || 'list');
    });

    $('#employeeReset').on('click', function () {
        form.find('[name=q]').val('');
        $(form.get(0).elements).filter('[data-filter]').each(function () {
            const select = $(this);
            select.val('');
            if (select.data('select2')) {
                select.trigger('change.select2');
            }
        });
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

    window.__hrmsApplyEmployeeTreeFilter = function (roleId, departmentId) {
        const roleEl = form.find('[name="role_id"]');
        const deptEl = form.find('[name="department_id"]');
        roleEl.val(roleId || '');
        deptEl.val(departmentId || '');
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
})(jQuery);
</script>
@endpush
