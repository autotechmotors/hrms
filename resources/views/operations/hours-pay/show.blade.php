@extends('layouts.app')
@section('title', $employee->full_name.' — Hours & pay')
@section('content')
    <div class="ph">
        <div>
            <x-back :href="route('hours-pay.index')" :label="__('Hours & pay')" />
            <h1>{{ $employee->full_name }}</h1>
            <p>{{ $employee->employee_code }} · {{ $employee->department?->name ?? 'No department' }}</p>
        </div>
    </div>
    <div class="hp" id="hpDetail">
        @include('operations.hours-pay._detail')
    </div>
@endsection

@push('scripts')
<script>
(function ($) {
    const root = document.getElementById('hpDetail');
    if (!root) return;

    function pickDates(scope) {
        if (typeof flatpickr !== 'function') return;
        scope.querySelectorAll('input[type="date"]').forEach((input) => {
            if (input.dataset.picked) return;
            input.dataset.picked = '1';
            flatpickr(input, {
                dateFormat: 'Y-m-d',
                altInput: true,
                altFormat: 'd M Y',
                altInputClass: 'in form-control',
                allowInput: true,
                disableMobile: true
            });
        });
    }

    function paintSundaySwitch(scope, kind) {
        const boxes = scope.querySelectorAll('[data-' + kind + '-sunday]');
        if (!boxes.length) return;
        const box = Array.from(boxes).find((el) => !el.disabled) || boxes[0];
        const on = box.checked;
        scope.querySelectorAll('[data-' + kind + '-sunday-times]').forEach((el) => { el.hidden = !on; });
        scope.querySelectorAll('[data-' + kind + '-sunday-off]').forEach((el) => { el.hidden = on; });
        scope.querySelectorAll('[data-' + kind + '-sunday-times] input[name]').forEach((input) => {
            if (input.closest('[hidden]')) return;
            window.HRMS.setTimeFieldState(input, {
                disabled: !on,
                required: on && input.name.indexOf('break') === -1,
            });
        });
        scope.querySelectorAll('[data-' + kind + '-sunday-label]').forEach((label) => {
            label.textContent = on ? 'On' : 'Off';
        });
        boxes.forEach((el) => { el.checked = on; });
    }

    function setEnabled(nodes, on) {
        nodes.forEach((field) => {
            field.disabled = !on;
            if (!on) field.required = false;
        });
    }

    function paintMode(scope) {
        const own = scope.querySelector('[data-own-hours]');
        const preview = scope.querySelector('[data-dept-preview]');
        const selected = scope.querySelector('input[name="mode"]:checked');
        if (!own || !selected) return;
        const custom = selected.value === 'own';
        own.hidden = !custom;
        if (preview) preview.hidden = custom;

        setEnabled(scope.querySelectorAll('[data-dept-sunday-field]'), !custom);
        setEnabled(scope.querySelectorAll('[data-own-sunday-field]'), custom);

        own.querySelectorAll('input[name]').forEach((field) => {
            if (field.matches('[data-own-sunday-field]') || field.closest('[data-day-sunday-times]') || field.closest('[data-night-sunday-times]')) return;
            window.HRMS.setTimeFieldState(field, {
                disabled: !custom,
                required: custom && field.name.indexOf('break') === -1,
            });
        });

        paintSundaySwitch(scope, 'day');
        paintSundaySwitch(scope, 'night');

        const dayOn = !!(custom && scope.querySelector('[data-own-hours] [data-day-sunday]')?.checked);
        const nightOn = !!(custom && scope.querySelector('[data-own-hours] [data-night-sunday]')?.checked);
        scope.querySelectorAll('[data-own-hours] [data-day-sunday-times] input[name]').forEach((input) => {
            window.HRMS.setTimeFieldState(input, {
                disabled: !dayOn,
                required: dayOn && input.name.indexOf('break') === -1,
            });
        });
        scope.querySelectorAll('[data-own-hours] [data-night-sunday-times] input[name]').forEach((input) => {
            window.HRMS.setTimeFieldState(input, {
                disabled: !nightOn,
                required: nightOn && input.name.indexOf('break') === -1,
            });
        });
    }

    function bind(scope) {
        if (window.HRMS && typeof window.HRMS.initTimePickers === 'function') {
            window.HRMS.initTimePickers(scope);
        }
        paintMode(scope);
        pickDates(scope);
    }

    root.addEventListener('change', function (event) {
        if (event.target.name === 'mode' || event.target.matches('[data-day-sunday], [data-night-sunday]')) {
            if (event.target.matches('[data-day-sunday], [data-night-sunday]')) {
                const kind = event.target.matches('[data-day-sunday]') ? 'day' : 'night';
                const on = event.target.checked;
                root.querySelectorAll('[data-' + kind + '-sunday]').forEach((el) => { el.checked = on; });
            }
            paintMode(root);
        }
    });

    root.addEventListener('submit', function (event) {
        const form = event.target.closest('form');
        if (!form || form.id === 'empShiftForm') return;
        event.preventDefault();
        const button = form.querySelector('button[type="submit"]');
        if (button) button.disabled = true;
        $.ajax({
            url: form.action,
            method: 'POST',
            data: $(form).serialize(),
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).done(function (body) {
            if (window.closeShiftCalendars) window.closeShiftCalendars(root);
            root.innerHTML = body.html;
            bind(root);
            if (window.bindShiftDates) window.bindShiftDates(document.getElementById('empShift'));
            if (window.paintEmpShift) window.paintEmpShift(document.getElementById('empShift'));
            window.toast(body.message);
        }).fail(function (xhr) {
            const errors = xhr.responseJSON && xhr.responseJSON.errors;
            const message = errors ? Object.values(errors)[0][0] : 'Could not save';
            window.toast(message, 'er');
        }).always(function () {
            if (button) button.disabled = false;
        });
    });

    bind(root);
})(jQuery);
</script>
@endpush
