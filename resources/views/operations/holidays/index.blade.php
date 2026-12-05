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
            <div class="modal-dialog">
                <form class="modal-content" method="post" action="{{ route('holidays.store') }}">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">Add holiday</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <x-text-field name="holiday_date" :label="__('Date')" type="date" :value="old('holiday_date')" required />
                        <x-text-field name="name" :label="__('Holiday name')" :value="old('name')" required placeholder="{{ __('e.g. Republic Day') }}" />
                        <x-select-field name="kind" :label="__('Kind')" required>
                            <option value="public" @selected(old('kind', 'public') === 'public')>Public — paid day for everyone</option>
                            <option value="cutoff" @selected(old('kind') === 'cutoff')>Cutoff — cut this day from everyone’s salary</option>
                        </x-select-field>
                        <p class="hc-paid-note" data-public="Paid day for everyone. No punch needed." data-cutoff="This day is cut from everyone’s salary. No punch needed.">Paid day for everyone. No punch needed.</p>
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
                    <div class="hc-view">
                        <span class="b" id="holidayViewKind">Public</span>
                        <b id="holidayViewName">—</b>
                        <small id="holidayViewDate">—</small>
                        <p class="hc-paid-note" id="holidayViewHelp"></p>
                    </div>
                </div>
                <div class="modal-footer">
                    @if($canEdit)
                        <form id="holidayDeleteForm" method="post" action="#">
                            @csrf @method('delete')
                            <button class="btn" type="submit" style="color:var(--er);border-color:#f0c9cf">{{ __('Remove') }}</button>
                        </form>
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
        const applyFromModal = function (event) {
            const trigger = event ? triggerEl(event) : null;
            const date = isoFrom(trigger) || addModal.dataset.selectedDate || '';
            if (date) {
                addModal.dataset.selectedDate = date;
            }
            markSelected(addModal.dataset.selectedDate || '');
            setHolidayDate(addModal.querySelector('[name="holiday_date"]'), addModal.dataset.selectedDate || '');
            const kind = addModal.querySelector('[name="kind"]');
            if (kind) {
                kind.value = 'public';
                if (window.jQuery && jQuery(kind).data('select2')) {
                    jQuery(kind).val('public').trigger('change.select2');
                }
            }
            paintKind();
        };

        const paintKind = function () {
            const kind = addModal.querySelector('[name="kind"]');
            const note = addModal.querySelector('.hc-paid-note');
            if (!kind || !note) return;
            note.textContent = kind.value === 'cutoff' ? note.getAttribute('data-cutoff') : note.getAttribute('data-public');
        };
        addModal.querySelector('[name="kind"]')?.addEventListener('change', paintKind);

        addModal.addEventListener('show.bs.modal', applyFromModal);
        addModal.addEventListener('shown.bs.modal', function () {
            applyFromModal();
        });
        addModal.addEventListener('hidden.bs.modal', function () {
            markSelected('');
        });
    }

    const viewModal = document.getElementById('holidayViewModal');
    if (!viewModal) return;

    viewModal.addEventListener('show.bs.modal', function (event) {
        const trigger = triggerEl(event);
        if (!trigger) return;
        markSelected(isoFrom(trigger));
        document.getElementById('holidayViewTitle').textContent = trigger.getAttribute('data-name') || 'Holiday';
        document.getElementById('holidayViewName').textContent = trigger.getAttribute('data-name') || '—';
        document.getElementById('holidayViewDate').textContent = trigger.getAttribute('data-date') || '—';
        const kind = trigger.getAttribute('data-kind') || 'public';
        const kindEl = document.getElementById('holidayViewKind');
        kindEl.textContent = trigger.getAttribute('data-kind-label') || kind;
        kindEl.className = 'b ' + (kind === 'cutoff' ? 'er' : kind === 'public' ? 'ok' : 'wn');
        const help = document.getElementById('holidayViewHelp');
        if (help) help.textContent = trigger.getAttribute('data-kind-help') || '';

        const form = document.getElementById('holidayDeleteForm');
        if (form) {
            const action = trigger.getAttribute('data-delete');
            form.action = action || '#';
            form.hidden = !action;
        }
    });

    viewModal.addEventListener('hidden.bs.modal', function () {
        markSelected('');
    });

    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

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
            const next = new URL(window.location.href);
            next.searchParams.set('year', year);
            next.searchParams.set('month', month);
            next.searchParams.delete('partial');
            window.history.replaceState({}, '', next.pathname + '?' + next.searchParams.toString());
        });
    }

    function postForm(form, method) {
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
