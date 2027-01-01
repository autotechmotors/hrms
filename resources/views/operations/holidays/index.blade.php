@extends('layouts.app')
@section('title', __('Holidays'))
@section('content')
    <div class="ph">
        <div>
            <h1>{{ __('Holidays') }}</h1>
            <p>This month’s dates. Public pays everyone. Cutoff takes that day off everyone’s salary.</p>
        </div>
        <div class="ac">
            @if($canEdit)
                <button class="btn" type="button" data-bs-toggle="modal" data-bs-target="#personHolidayModal">
                    <x-i name="plus" :size="14" />One person’s paid day
                </button>
                <button class="btn pr" type="button" data-bs-toggle="modal" data-bs-target="#holidayModal" data-date="{{ now()->toDateString() }}">
                    <x-i name="plus" :size="14" />Add holiday
                </button>
            @endif
        </div>
    </div>

    @include('operations.errors')

    <div id="hcBody">
    @include('operations.holidays._body')
    </div>


    @if($canEdit)
        <div class="modal fade" id="holidayModal" tabindex="-1" aria-hidden="true" data-bs-focus="false">
            <div class="modal-dialog modal-lg">
                <form class="modal-content" method="post" action="{{ route('holidays.store') }}">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">Add holiday</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <div class="hc-split-2">
                            <x-text-field name="holiday_date" :label="__('Date')" type="date" :value="old('holiday_date')" required />
                            <x-text-field name="name" :label="__('Holiday name')" :value="old('name')" required placeholder="{{ __('e.g. Republic Day') }}" />
                        </div>

                        <div class="hc-split-3">
                            <x-select-field name="kind" :label="__('Kind')" required>
                                <option value="public" @selected(old('kind', 'public') === 'public')>Public — paid day for everyone</option>
                                <option value="cutoff" @selected(old('kind') === 'cutoff')>Cutoff — cut this day from everyone’s salary</option>
                            </x-select-field>

                            <div class="mb-3">
                                <label class="form-label" for="hcDuration">{{ __('Duration') }}</label>
                                <select class="form-select" id="hcDuration" name="duration_type">
                                    <option value="full_day">Full Day</option>
                                    <option value="half_day">Half Day</option>
                                </select>
                            </div>

                            <div class="mb-3">
                                <label class="form-label" for="hcShift">{{ __('Shift') }}</label>
                                <select class="form-select" id="hcShift" name="shift_kind">
                                    <option value="all">All Shifts (Day & Night)</option>
                                    <option value="day">Day Shift</option>
                                    <option value="night">Night Shift</option>
                                </select>
                            </div>
                        </div>

                        <div class="hc-time-wrap" id="hcTimeWrap" hidden>
                            <div class="hc-time-head">
                                <b>{{ __('Holiday shift timing') }}</b>
                                <span>{{ __('Auto-filled from Settings · Editable') }}</span>
                            </div>
                            <div class="hc-time-row">
                                <div class="mb-2">
                                    <label class="form-label" for="hcStartTime">{{ __('Start time') }}</label>
                                    <input class="form-control" id="hcStartTime" type="time" name="start_time" value="">
                                </div>
                                <div class="mb-2">
                                    <label class="form-label" for="hcEndTime">{{ __('End time') }}</label>
                                    <input class="form-control" id="hcEndTime" type="time" name="end_time" value="">
                                </div>
                            </div>
                            <p class="hc-time-note" id="hcTimeNote"></p>
                        </div>

                        <div class="hc-scope-card">
                            <div class="hc-scope-head">
                                <b>{{ __('Target scope') }}</b>
                                <span id="hcScopeSummary">Applies to everyone</span>
                            </div>
                            <div class="hc-scope-grid">
                                <div>
                                    <label class="form-label" for="hcDepartments">{{ __('Departments') }}</label>
                                    <select class="form-select" id="hcDepartments" name="department_ids[]" multiple data-all-option="all">
                                        <option value="all" selected>{{ __('All Departments') }}</option>
                                        @foreach($departments as $dept)
                                            <option value="{{ $dept->id }}">{{ $dept->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="form-label" for="hcRoles">{{ __('Roles') }}</label>
                                    <select class="form-select" id="hcRoles" name="role_ids[]" multiple data-all-option="all">
                                        <option value="all" selected>{{ __('All Roles') }}</option>
                                        @foreach($roles as $role)
                                            <option value="{{ $role->id }}">{{ $role->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <div class="mt-2">
                                <label class="form-label" for="hcEmployees">{{ __('Employees (filtered by Dept & Role)') }}</label>
                                <select class="form-select" id="hcEmployees" name="employee_ids[]" multiple data-all-option="all">
                                    <option value="all" selected>{{ __('All matching employees') }}</option>
                                </select>
                            </div>
                        </div>

                        <p class="hc-paid-note" data-public="Paid day for matching employees. Those who work on a paid holiday earn full day salary + Overtime." data-cutoff="Unpaid cutoff day for matching employees. No punch needed.">Paid day for matching employees. Those who work on a paid holiday earn full day salary + Overtime.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button class="btn pr" type="submit">Save holiday</button>
                    </div>
                </form>
            </div>
        </div>
        <div class="modal fade" id="personHolidayModal" tabindex="-1" aria-hidden="true" data-bs-focus="false">
            <div class="modal-dialog">
                <form id="personHolidayForm" class="modal-content" method="post" action="{{ route('employee-holidays.store') }}">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">One person’s paid day</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <x-select-field name="employee_id" :label="__('Person')" required>
                            <option value="">{{ __('Select') }}</option>
                            @foreach($employees as $person)
                                <option value="{{ $person->id }}">{{ $person->employee_code }} · {{ $person->full_name }}</option>
                            @endforeach
                        </x-select-field>
                        <div class="hc-range">
                            <x-text-field name="starts_on" :label="__('From')" type="date" required />
                            <x-text-field name="ends_on" :label="__('To')" type="date" required />
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="person_reason">Reason <span class="text-danger">*</span></label>
                            <input class="form-control" id="person_reason" name="name" maxlength="120" required placeholder="{{ __('e.g. Sunday off') }}">
                        </div>
                        <p class="hc-paid-note">Pays only this person for each day in the range. Everyone else still works.</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button class="btn pr" type="submit">{{ __('Save') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <div class="modal fade" id="holidayViewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="holidayViewTitle">Holiday</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body">
                    <div class="hc-view" id="holidayViewSingle">
                        <div class="hc-view-badges">
                            <span class="b" id="holidayViewKind">Public</span>
                            <span class="b" id="holidayViewDuration">Full Day</span>
                            <span class="b" id="holidayViewShift">All Shifts</span>
                        </div>
                        <b id="holidayViewName">—</b>
                        <small id="holidayViewDate">—</small>
                        <small class="hc-view-meta" id="holidayViewWindow" hidden></small>
                        <small class="hc-view-meta" id="holidayViewScope"></small>
                        <p class="hc-paid-note" id="holidayViewHelp"></p>
                    </div>
                    <div class="hc-view-list" id="holidayViewList" hidden></div>
                </div>
                <div class="modal-footer">
                    @if($canEdit)
                        <form id="holidayDeleteForm" method="post" action="#">
                            @csrf @method('delete')
                            <button class="btn" type="submit" style="color:var(--er);border-color:#f0c9cf">{{ __('Remove') }}</button>
                        </form>
                        <button type="button" class="btn" id="holidayViewAddAnother">
                            <x-i name="plus" :size="14" />{{ __('Add another on this date') }}
                        </button>
                    @endif
                    <button type="button" class="btn pr" data-bs-dismiss="modal">{{ __('Close') }}</button>
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
<script>
(function () {
    const isoPattern = /^\d{4}-\d{2}-\d{2}$/;
    const allEmployees = @json($employeeOptions);
    let shiftDefaults = @json($shiftDefaults);

    function refreshShiftDefaultsFromDom() {
        const bar = document.querySelector('[data-shift-defaults]');
        if (!bar) return;
        try {
            shiftDefaults = JSON.parse(bar.getAttribute('data-shift-defaults') || '{}');
        } catch (e) {}
    }

    function triggerEl(event) {
        const el = event.relatedTarget;
        return el?.closest?.('[data-date],[data-iso]') || el || null;
    }

    function isoFrom(el) {
        if (!el) return '';
        const iso = el.getAttribute('data-iso') || '';
        if (isoPattern.test(iso)) return iso;
        const date = el.getAttribute('data-date') || '';
        return isoPattern.test(date) ? date : '';
    }

    function markSelected(iso) {
        document.querySelectorAll('.hc-day.is-selected').forEach((day) => day.classList.remove('is-selected'));
        if (!iso) return;
        document.querySelectorAll('.hc-day[data-iso="' + iso + '"], .hc-day[data-date="' + iso + '"]').forEach((day) => {
            day.classList.add('is-selected');
        });
    }

    function setHolidayDate(input, date) {
        if (!input || !date) return;
        const picker = input._flatpickr;
        if (picker) {
            picker.setDate(date, true, 'Y-m-d');
            picker.jumpToDate(date);
            picker.redraw();
            return;
        }
        input.value = date;
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    const addModal = document.getElementById('holidayModal');
    if (addModal) {
        addModal.querySelectorAll('select').forEach((sel) => sel.setAttribute('data-native', '1'));

        const kindEl = addModal.querySelector('[name="kind"]');
        const deptEl = document.getElementById('hcDepartments');
        const roleEl = document.getElementById('hcRoles');
        const empEl = document.getElementById('hcEmployees');
        const durEl = document.getElementById('hcDuration');
        const shiftEl = document.getElementById('hcShift');
        const timeWrap = document.getElementById('hcTimeWrap');
        const timeNote = document.getElementById('hcTimeNote');
        const startInput = document.getElementById('hcStartTime');
        const endInput = document.getElementById('hcEndTime');
        const scopeSummary = document.getElementById('hcScopeSummary');

        if (window.HRMS && typeof window.HRMS.initTimePickers === 'function') {
            window.HRMS.initTimePickers(addModal);
        }

        function setClockStateAndValue(input, val, disabled) {
            if (!input) return;
            if (!input.dataset.picked && window.HRMS && typeof window.HRMS.initTimePickers === 'function') {
                window.HRMS.initTimePickers(timeWrap || addModal);
            }
            if (window.HRMS && typeof window.HRMS.setTimeFieldState === 'function') {
                window.HRMS.setTimeFieldState(input, { disabled: Boolean(disabled), required: false });
            } else {
                input.disabled = Boolean(disabled);
            }
            if (val !== undefined) {
                if (window.HRMS && typeof window.HRMS.setTimeFieldValue === 'function') {
                    window.HRMS.setTimeFieldValue(input, val || '');
                } else {
                    input.value = val || '';
                }
                if (input.value !== (val || '') && !input._flatpickr) {
                    input.value = val || '';
                }
                const alt = input._flatpickr && input._flatpickr.altInput;
                if (alt) {
                    alt.disabled = Boolean(disabled);
                }
            }
        }

        function setupSingleSelect(el, onChange) {
            if (!el) return;
            if (window.jQuery && jQuery.fn.select2) {
                const $el = jQuery(el);
                if ($el.data('select2')) $el.select2('destroy');
                $el.select2({
                    width: '100%',
                    dropdownParent: jQuery('#holidayModal'),
                    minimumResultsForSearch: Infinity
                });
                $el.off('change.hc select2:select.hc').on('change.hc select2:select.hc', function () {
                    onChange();
                });
            } else {
                el.addEventListener('change', onChange);
            }
        }

        function setSingleValue(el, val) {
            if (!el) return;
            el.value = val;
            if (window.jQuery && jQuery(el).data('select2')) {
                jQuery(el).val(val).trigger('change.select2');
            }
        }

        function selectedValues(el) {
            if (!el) return [];
            return Array.from(el.selectedOptions || []).map((o) => o.value).filter(Boolean);
        }

        function setSelectValues(el, vals) {
            if (!el) return;
            const set = new Set((vals && vals.length) ? vals : ['all']);
            Array.from(el.options).forEach((opt) => { opt.selected = set.has(opt.value); });
            if (window.jQuery && jQuery(el).data('select2')) {
                jQuery(el).trigger('change.select2');
            }
        }

        function setupScopeSelect(el, onChange) {
            if (!el || !window.jQuery || !jQuery.fn.select2) {
                el?.addEventListener('change', onChange);
                return;
            }
            const $el = jQuery(el);
            if ($el.data('select2')) $el.select2('destroy');
            $el.select2({
                width: '100%',
                dropdownParent: jQuery('#holidayModal'),
                closeOnSelect: false
            });
            $el.on('select2:select', function (e) {
                const picked = e.params?.data?.id;
                let vals = selectedValues(el);
                if (picked === 'all') {
                    vals = ['all'];
                } else {
                    vals = vals.filter((v) => v !== 'all');
                }
                setSelectValues(el, vals);
                onChange();
            });
            $el.on('select2:unselect', function () {
                const vals = selectedValues(el).filter((v) => v !== 'all');
                if (vals.length === 0) {
                    setSelectValues(el, ['all']);
                }
                onChange();
            });
        }

        function matchingEmployees() {
            const depts = selectedValues(deptEl).filter((v) => v !== 'all').map(Number);
            const roles = selectedValues(roleEl).filter((v) => v !== 'all').map(Number);
            return allEmployees.filter((emp) => {
                if (depts.length > 0 && !depts.includes(Number(emp.department_id))) {
                    return false;
                }
                if (roles.length > 0) {
                    const empRoles = Array.isArray(emp.role_ids) ? emp.role_ids.map(Number) : [];
                    if (!roles.some((r) => empRoles.includes(r))) return false;
                }
                return true;
            });
        }

        function rebuildEmployeeOptions() {
            if (!empEl) return;
            const prevSelected = new Set(selectedValues(empEl).filter((v) => v !== 'all'));
            const matched = matchingEmployees();
            empEl.innerHTML = '';

            const allOpt = document.createElement('option');
            allOpt.value = 'all';
            allOpt.textContent = matched.length === allEmployees.length
                ? 'All matching employees (' + matched.length + ')'
                : 'All ' + matched.length + ' matching employees';
            empEl.appendChild(allOpt);

            const kept = [];
            matched.forEach((emp) => {
                const opt = document.createElement('option');
                opt.value = String(emp.id);
                opt.textContent = emp.code + ' · ' + emp.name;
                if (prevSelected.has(String(emp.id))) {
                    opt.selected = true;
                    kept.push(String(emp.id));
                }
                empEl.appendChild(opt);
            });
            allOpt.selected = kept.length === 0;
            if (window.jQuery && jQuery(empEl).data('select2')) {
                jQuery(empEl).trigger('change.select2');
            }
            updateScopeSummary(matched.length, kept.length);
        }

        function updateScopeSummary(matchedCount, specificCount) {
            if (!scopeSummary) return;
            if (specificCount > 0) {
                scopeSummary.textContent = specificCount + (specificCount === 1 ? ' selected employee' : ' selected employees');
            } else {
                scopeSummary.textContent = 'Applies to ' + matchedCount + ' matching ' + (matchedCount === 1 ? 'employee' : 'employees');
            }
        }

        function syncTimings(autoFillValues) {
            refreshShiftDefaultsFromDom();
            const dur = durEl ? durEl.value : 'full_day';
            const shift = shiftEl ? shiftEl.value : 'all';
            const showTiming = dur === 'half_day' || shift !== 'all';

            if (timeWrap) {
                timeWrap.hidden = !showTiming;
            }
            if (!startInput || !endInput) return;

            if (!showTiming) {
                setClockStateAndValue(startInput, autoFillValues ? '' : undefined, true);
                setClockStateAndValue(endInput, autoFillValues ? '' : undefined, true);
                return;
            }

            const key = shift === 'night' ? 'night' : 'day';
            const cfg = (shiftDefaults && shiftDefaults[key]) ? shiftDefaults[key] : { start: '08:00', end: '19:00', half_end: '13:30' };
            const targetStart = autoFillValues ? (cfg.start || '08:00') : undefined;
            const targetEnd = autoFillValues ? (dur === 'half_day' ? (cfg.half_end || '13:30') : (cfg.end || '19:00')) : undefined;

            setClockStateAndValue(startInput, targetStart, false);
            setClockStateAndValue(endInput, targetEnd, false);

            if (timeNote) {
                timeNote.textContent = dur === 'half_day'
                    ? 'Paid holiday period (working during these hours counts as Overtime; the rest of the shift stays expected work).'
                    : 'Applies to ' + (shift === 'night' ? 'Night Shift' : 'Day Shift') + ' employees using these editable shift timings.';
            }
        }

        const paintKind = function () {
            const note = addModal.querySelector('.hc-paid-note');
            if (!kindEl || !note) return;
            note.textContent = kindEl.value === 'cutoff' ? note.getAttribute('data-cutoff') : note.getAttribute('data-public');
        };

        setupSingleSelect(kindEl, paintKind);
        setupSingleSelect(durEl, () => syncTimings(true));
        setupSingleSelect(shiftEl, () => syncTimings(true));
        setupScopeSelect(deptEl, rebuildEmployeeOptions);
        setupScopeSelect(roleEl, rebuildEmployeeOptions);
        setupScopeSelect(empEl, function () {
            const matched = matchingEmployees().length;
            const specific = selectedValues(empEl).filter((v) => v !== 'all').length;
            updateScopeSummary(matched, specific);
        });

        const applyFromModal = function (event) {
            const trigger = event ? triggerEl(event) : null;
            const date = isoFrom(trigger) || addModal.dataset.selectedDate || '';
            if (date) {
                addModal.dataset.selectedDate = date;
            }
            markSelected(addModal.dataset.selectedDate || '');
            setHolidayDate(addModal.querySelector('[name="holiday_date"]'), addModal.dataset.selectedDate || '');
            if (event) {
                setSingleValue(kindEl, 'public');
                setSingleValue(durEl, 'full_day');
                setSingleValue(shiftEl, 'all');
                setSelectValues(deptEl, ['all']);
                setSelectValues(roleEl, ['all']);
                rebuildEmployeeOptions();
                syncTimings(true);
            } else {
                syncTimings(false);
            }
            paintKind();
        };

        addModal.addEventListener('show.bs.modal', applyFromModal);
        addModal.addEventListener('shown.bs.modal', function () {
            if (window.HRMS && typeof window.HRMS.initTimePickers === 'function') {
                window.HRMS.initTimePickers(addModal);
            }
            applyFromModal();
        });
        addModal.addEventListener('hidden.bs.modal', function () {
            markSelected('');
        });
    }

    const viewModal = document.getElementById('holidayViewModal');
    if (!viewModal) return;

    const viewSingle = document.getElementById('holidayViewSingle');
    const viewList = document.getElementById('holidayViewList');
    const addAnotherBtn = document.getElementById('holidayViewAddAnother');
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

    function removeHolidayUrl(url, triggerModalHide) {
        if (!url || url === '#') return;
        window.askConfirm(@json(__('Remove this holiday? That day becomes a working day again.')), { label: @json(__('Remove')), danger: true }).then(function (ok) {
            if (!ok) return;
            window.jQuery.ajax({
                url: url,
                method: 'POST',
                data: { _method: 'DELETE', _token: token },
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            }).done(function (body) {
                if (triggerModalHide) {
                    window.bootstrap.Modal.getInstance(viewModal)?.hide();
                }
                window.toast(body.message || 'Removed');
                reloadHolidays();
            }).fail(function () {
                window.toast('Could not remove this holiday', 'er');
            });
        });
    }

    viewModal.addEventListener('show.bs.modal', function (event) {
        const trigger = triggerEl(event);
        if (!trigger) return;
        const iso = isoFrom(trigger);
        markSelected(iso);
        viewModal.dataset.iso = iso;

        let items = null;
        const rawItems = trigger.getAttribute('data-items');
        if (rawItems) {
            try { items = JSON.parse(rawItems); } catch (e) {}
        }

        const form = document.getElementById('holidayDeleteForm');
        if (Array.isArray(items) && items.length > 1) {
            document.getElementById('holidayViewTitle').textContent = (trigger.getAttribute('data-date') || 'Holidays') + ' · ' + items.length + ' holidays';
            if (viewSingle) viewSingle.hidden = true;
            if (viewList) {
                viewList.hidden = false;
                viewList.innerHTML = '';
                items.forEach(function (item) {
                    const card = document.createElement('div');
                    card.className = 'hc-view-card';
                    const kindCls = item.kind === 'cutoff' ? 'er' : item.kind === 'public' ? 'ok' : 'wn';
                    card.innerHTML =
                        '<div class="hc-view-card-top">' +
                            '<div class="hc-view-badges">' +
                                '<span class="b ' + kindCls + '"></span>' +
                                '<span class="b"></span>' +
                                '<span class="b"></span>' +
                            '</div>' +
                            (item.delete ? '<button type="button" class="btn sm hc-view-item-del" style="color:var(--er);border-color:#f0c9cf"></button>' : '') +
                        '</div>' +
                        '<b class="hc-view-card-name"></b>' +
                        '<small class="hc-view-meta hc-view-card-meta"></small>';
                    const badges = card.querySelectorAll('.hc-view-badges .b');
                    badges[0].textContent = item.kind_label || item.kind;
                    badges[1].textContent = item.duration || 'Full Day';
                    badges[2].textContent = item.shift || 'All Shifts';
                    card.querySelector('.hc-view-card-name').textContent = item.name || '—';
                    card.querySelector('.hc-view-card-meta').textContent = [item.window, item.scope].filter(Boolean).join(' · ');
                    const delBtn = card.querySelector('.hc-view-item-del');
                    if (delBtn && item.delete) {
                        delBtn.textContent = @json(__('Remove'));
                        delBtn.addEventListener('click', function () {
                            removeHolidayUrl(item.delete, true);
                        });
                    }
                    viewList.appendChild(card);
                });
            }
            if (form) form.hidden = true;
            return;
        }

        if (viewSingle) viewSingle.hidden = false;
        if (viewList) viewList.hidden = true;

        const name = trigger.getAttribute('data-name') || 'Holiday';
        document.getElementById('holidayViewTitle').textContent = name;
        document.getElementById('holidayViewName').textContent = name;
        document.getElementById('holidayViewDate').textContent = trigger.getAttribute('data-date') || '—';

        const kind = trigger.getAttribute('data-kind') || 'public';
        const kindEl = document.getElementById('holidayViewKind');
        kindEl.textContent = trigger.getAttribute('data-kind-label') || kind;
        kindEl.className = 'b ' + (kind === 'cutoff' ? 'er' : kind === 'public' ? 'ok' : 'wn');

        const durBadge = document.getElementById('holidayViewDuration');
        if (durBadge) durBadge.textContent = trigger.getAttribute('data-duration') || 'Full Day';
        const shiftBadge = document.getElementById('holidayViewShift');
        if (shiftBadge) shiftBadge.textContent = trigger.getAttribute('data-shift') || 'All Shifts';

        const winEl = document.getElementById('holidayViewWindow');
        const winText = trigger.getAttribute('data-window') || '';
        if (winEl) {
            winEl.hidden = !winText;
            winEl.textContent = winText ? 'Time: ' + winText : '';
        }
        const scopeEl = document.getElementById('holidayViewScope');
        if (scopeEl) {
            scopeEl.textContent = trigger.getAttribute('data-scope') || '';
        }
        const help = document.getElementById('holidayViewHelp');
        if (help) help.textContent = trigger.getAttribute('data-kind-help') || '';

        if (form) {
            const action = trigger.getAttribute('data-delete');
            form.action = action || '#';
            form.hidden = !action;
        }
    });

    if (addAnotherBtn && addModal) {
        addAnotherBtn.addEventListener('click', function () {
            const iso = viewModal.dataset.iso || '';
            if (window.bootstrap) {
                window.bootstrap.Modal.getInstance(viewModal)?.hide();
                if (iso) addModal.dataset.selectedDate = iso;
                window.bootstrap.Modal.getOrCreateInstance(addModal).show();
            }
        });
    }

    viewModal.addEventListener('hidden.bs.modal', function () {
        markSelected('');
    });

    function viewedMonth() {
        const bar = document.querySelector('[data-hc-year]');
        return {
            year: bar ? bar.getAttribute('data-hc-year') : @json($year),
            month: bar ? bar.getAttribute('data-hc-month') : @json($month)
        };
    }

    function reloadHolidays(year, month) {
        if (!window.jQuery) return;
        const current = viewedMonth();
        year = year || current.year;
        month = month || current.month;
        window.jQuery.ajax({
            url: @json(route('holidays.index')),
            data: { year: year, month: month, partial: 1 },
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).done(function (html) {
            const body = document.getElementById('hcBody');
            if (body) body.innerHTML = html;
            refreshShiftDefaultsFromDom();
            const next = new URL(window.location.href);
            next.searchParams.set('year', year);
            next.searchParams.set('month', month);
            next.searchParams.delete('partial');
            window.history.replaceState({}, '', next.pathname + '?' + next.searchParams.toString());
        });
    }

    function postForm(form, method) {
        if (document.activeElement && form.contains(document.activeElement) && document.activeElement.tagName === 'INPUT') {
            document.activeElement.blur();
        }
        const button = form.querySelector('button[type="submit"]');
        if (button) button.disabled = true;
        window.jQuery.ajax({
            url: form.action,
            method: method || 'POST',
            data: window.jQuery(form).serialize(),
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token }
        }).done(function (body) {
            const modal = form.closest('.modal');
            if (modal && window.bootstrap) window.bootstrap.Modal.getInstance(modal)?.hide();
            window.toast(body.message || 'Saved');
            reloadHolidays(body.year, body.month);
        }).fail(function (xhr) {
            const errors = xhr.responseJSON && xhr.responseJSON.errors;
            const message = errors ? Object.values(errors)[0][0] : 'Could not save';
            window.toast(message, 'er');
        }).always(function () {
            if (button) button.disabled = false;
        });
    }

    const addForm = document.querySelector('#holidayModal form');
    if (addForm) {
        addForm.addEventListener('submit', function (event) {
            event.preventDefault();
            postForm(addForm, 'POST');
        });
    }

    const deleteForm = document.getElementById('holidayDeleteForm');
    if (deleteForm) {
        deleteForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (!deleteForm.action || deleteForm.action.endsWith('#')) return;
            window.askConfirm(@json(__('Remove this holiday? That day becomes a working day again.')), { label: @json(__('Remove')), danger: true }).then(function (ok) {
                const button = deleteForm.querySelector('button');
                if (!ok) {
                    if (button) button.disabled = false;
                    return;
                }
                if (button) button.disabled = true;
                window.jQuery.ajax({
                    url: deleteForm.action,
                    method: 'POST',
                    data: { _method: 'DELETE', _token: token },
                    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
                }).done(function (body) {
                    window.bootstrap.Modal.getInstance(viewModal)?.hide();
                    window.toast(body.message || 'Removed');
                    reloadHolidays();
                }).fail(function () {
                    window.toast('Could not remove this holiday', 'er');
                }).always(function () {
                    if (button) button.disabled = false;
                });
            });
        });
    }

    const personForm = document.getElementById('personHolidayForm');
    if (personForm) {
        personForm.addEventListener('submit', function (event) {
            event.preventDefault();
            postForm(personForm, 'POST');
        });
    }

    const personSelect = document.querySelector('#personHolidayModal select[name="employee_id"]');
    if (personSelect && window.jQuery && jQuery.fn.select2) {
        const field = jQuery(personSelect);
        if (field.data('select2')) field.select2('destroy');
        field.select2({
            width: '100%',
            dropdownParent: jQuery('#personHolidayModal'),
            placeholder: 'Select',
            minimumResultsForSearch: field.find('option').length > 8 ? 0 : Infinity
        });
    }

    document.addEventListener('click', function (event) {
        const link = event.target.closest('a.hc-month-nav');
        if (!link) return;
        event.preventDefault();
        const url = new URL(link.href, window.location.origin);
        reloadHolidays(url.searchParams.get('year'), url.searchParams.get('month'));
    });

    document.addEventListener('click', function (event) {
        const button = event.target.closest('.hc-person-remove');
        if (!button) return;
        window.askConfirm(@json(__('Remove this paid day? That person works that day again.')), { label: @json(__('Remove')), danger: true }).then(function (ok) {
            if (!ok) return;
            window.jQuery.ajax({
                url: button.getAttribute('data-url'),
                method: 'POST',
                data: { _method: 'DELETE', _token: token },
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            }).done(function (body) {
                window.toast(body.message || 'Removed');
                reloadHolidays();
            }).fail(function () {
                window.toast('Could not remove this paid day', 'er');
            });
        });
    });
})();
</script>
@endpush
