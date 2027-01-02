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

    function updateShiftClocks() {
        const preview = root.querySelector('[data-dept-preview]');
        if (!preview) return;
        const custom = root.querySelector('input[name="mode"]:checked')?.value === 'own';
        const department = JSON.parse(preview.dataset.clocks);
        const clock = name => (custom ? root.querySelector('[data-own-hours] input[name="' + name + '"]')?.value : department[name]) || '…';
        for (const kind of ['day', 'night']) {
            const label = root.querySelector('[data-shift-card="' + kind + '"] small');
            if (!label) continue;
            const prefix = kind === 'night' ? 'night_' : '';
            const pair = day => clock(prefix + day + '_start') + '–' + clock(prefix + day + '_end');
            const sunday = root.querySelector('[data-' + kind + '-sunday]:enabled')?.checked;
            label.textContent = 'Mon–Sat ' + pair('weekday') + ' · Sunday ' + (sunday ? pair('sunday') : 'Off');
        }
    }

    root.addEventListener('shiftloaded', updateShiftClocks);

    function bind(scope) {
        if (window.HRMS && typeof window.HRMS.initTimePickers === 'function') {
            window.HRMS.initTimePickers(scope);
        }
        paintMode(scope);
        updateShiftClocks();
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
        updateShiftClocks();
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
            const firstError = errors && Object.values(errors)[0] && Object.values(errors)[0][0];
            const message = firstError || (xhr.responseJSON && xhr.responseJSON.message) || 'Could not save';
            window.toast(message, 'er');
        }).always(function () {
            if (button) button.disabled = false;
        });
    });

    bind(root);
})(jQuery);
</script>
