<script>
(function ($) {
    const pane = document.getElementById('hoursAndPaySection');
    const root = document.getElementById('hpDetail');
    if (!pane || !root) return;

    const baseline = {};
    const shifts = {};
    let currentShift = null;

    const hoursForm = () => root.querySelector('form[action$="/hours"]');
    const salaryForm = () => root.querySelector('form[action$="/salary"]');
    const rentForm = () => root.querySelector('form[action$="/rent"]');
    const shiftForm = () => document.getElementById('empShiftForm');

    function serialize(form) {
        const params = new URLSearchParams($(form).serialize());
        params.delete('_token');
        return params.toString();
    }

    function monthKey(query) {
        const params = new URLSearchParams(query);
        return params.get('year') + '-' + params.get('month');
    }

    function changed(kind, form) {
        return Boolean(form && baseline[kind] !== undefined && serialize(form) !== baseline[kind]);
    }

    function rememberShift() {
        const form = shiftForm();
        if (!form || !currentShift || currentShift.form !== form) return;
        const now = serialize(form);
        if (now === currentShift.base) {
            delete shifts[currentShift.key];
        } else {
            const save = form.querySelector('[data-shift-save]');
            shifts[currentShift.key] = { query: now, valid: !(save && save.disabled) };
        }
    }

    function paint() {
        rememberShift();
        const marks = [
            [hoursForm(), changed('hours', hoursForm())],
            [salaryForm(), changed('salary', salaryForm())],
            [rentForm(), changed('rent', rentForm())],
            [shiftForm(), Object.keys(shifts).length > 0],
        ];
        let any = false;
        marks.forEach(([form, on]) => {
            if (!form) return;
            form.closest('section.card')?.classList.toggle('is-edited', on);
            any = any || on;
        });
        pane.dispatchEvent(new CustomEvent('ef:pay-dirty', { detail: any }));
    }

    function setValue(field, value) {
        if (field._flatpickr) {
            if (value) field._flatpickr.setDate(value, false);
            else field._flatpickr.clear(false);
            return;
        }
        field.value = value ?? '';
    }

    function restorePlain(form, query) {
        const params = new URLSearchParams(query);
        const mode = params.get('mode');
        if (mode) {
            const radio = form.querySelector('input[name="mode"][value="' + (mode === 'own' ? 'own' : 'department') + '"]');
            if (radio) {
                radio.checked = true;
                radio.dispatchEvent(new Event('change', { bubbles: true }));
            }
            [['day_works_sunday', 'day'], ['works_sunday', 'night']].forEach(([name, kind]) => {
                const box = Array.from(form.querySelectorAll('[data-' + kind + '-sunday]')).find((el) => !el.disabled);
                if (box && params.has(name)) {
                    box.checked = params.getAll(name).includes('1');
                    box.dispatchEvent(new Event('change', { bubbles: true }));
                }
            });
        }
        form.querySelectorAll('input[name]').forEach((field) => {
            if (['radio', 'checkbox', '_token'].includes(field.type) || field.name === '_token' || field.name === 'shift_kind') return;
            if (field.type === 'hidden' && !field._flatpickr) return;
            if (params.has(field.name)) setValue(field, params.get(field.name));
        });
    }

    function restoreShift(form, query) {
        const host = form.closest('#empShift');
        const params = new URLSearchParams(query);
        const continuous = params.get('continuous') || '';
        const pick = (selector) => form.querySelector(selector);
        if (continuous === 'day' || continuous === 'night') {
            const other = continuous === 'day' ? 'night' : 'day';
            pick('[data-kind-on="' + continuous + '"]').checked = true;
            pick('[data-all="' + continuous + '"]').checked = true;
            pick('[data-kind-on="' + other + '"]').checked = false;
            pick('[data-all="' + other + '"]').checked = false;
        } else {
            ['day', 'night'].forEach((kind) => {
                pick('[data-kind-on="' + kind + '"]').checked = true;
                pick('[data-all="' + kind + '"]').checked = false;
            });
            const list = pick('[data-ranges]');
            const template = pick('[data-range-template]');
            const rows = [];
            for (let i = 0; params.has('ranges[' + i + '][kind]'); i++) {
                rows.push({
                    kind: params.get('ranges[' + i + '][kind]'),
                    from: params.get('ranges[' + i + '][starts_on]') || '',
                    to: params.get('ranges[' + i + '][ends_on]') || '',
                });
            }
            if (rows.length) {
                window.closeShiftCalendars(list);
                list.replaceChildren(...rows.map((row, i) => {
                    const copy = template.content.firstElementChild.cloneNode(true);
                    const kind = copy.querySelector('[data-range-kind]');
                    const from = copy.querySelector('[data-from]');
                    const to = copy.querySelector('[data-to]');
                    kind.name = 'ranges[' + i + '][kind]';
                    from.name = 'ranges[' + i + '][starts_on]';
                    to.name = 'ranges[' + i + '][ends_on]';
                    kind.value = row.kind;
                    from.value = row.from;
                    to.value = row.to;
                    return copy;
                }));
                window.bindShiftDates(list);
            }
        }
        window.paintEmpShift(host);
    }

    function adoptShift() {
        const form = shiftForm();
        if (!form || (currentShift && currentShift.form === form)) return;
        const base = serialize(form);
        const key = monthKey(base);
        form.noValidate = true;
        currentShift = { form, base, key };
        if (shifts[key]) restoreShift(form, shifts[key].query);
    }

    function fail(form, message) {
        if (form) {
            form.closest('section.card')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            if (!message) form.reportValidity();
        }
        if (message && window.toast) window.toast(message, 'er');
        return false;
    }

    pane.collectChanges = function (target) {
        target.querySelectorAll('[data-pay-change]').forEach((input) => input.remove());
        rememberShift();
        const add = (name, value) => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.value = value;
            input.setAttribute('data-pay-change', '');
            target.appendChild(input);
        };

        const hours = hoursForm();
        const salary = salaryForm();
        const rent = rentForm();
        const salaryType = document.getElementById('salary_type')?.value;
        const sendHours = changed('hours', hours);
        const sendSalary = changed('salary', salary) && salaryType !== 'piece';
        const sendRent = changed('rent', rent);
        if (sendHours && !hours.checkValidity()) return fail(hours);
        if (sendSalary && !salary.checkValidity()) return fail(salary);
        if (sendRent && !rent.checkValidity()) return fail(rent);
        const open = Object.values(shifts).find((month) => !month.valid);
        if (open) return fail(shiftForm(), @json(__('Fill every date in Day and night before saving.')));

        if (sendHours) add('pay_changes[hours]', serialize(hours));
        Object.values(shifts).forEach((month) => add('pay_changes[shift][]', month.query));
        if (sendSalary) add('pay_changes[salary]', serialize(salary));
        if (sendRent) add('pay_changes[rent]', serialize(rent));
        return true;
    };

    // Pressing Enter inside a card saves the whole employee form.
    root.addEventListener('submit', (event) => {
        event.preventDefault();
        event.stopPropagation();
        document.getElementById('employeeForm').requestSubmit();
    }, true);

    root.addEventListener('click', (event) => {
        if (event.target.closest('[data-shift-nav]')) rememberShift();
    }, true);

    const later = () => window.setTimeout(paint, 0);
    ['input', 'change', 'click'].forEach((type) => root.addEventListener(type, later));
    // Flatpickr writes dates without always bubbling from the visible input.
    $(document).on('change', '#hpDetail input, #hpDetail select', later);
    document.addEventListener('click', (event) => {
        if (event.target.closest('.flatpickr-calendar')) window.setTimeout(paint, 50);
    });

    $(function () {
        window.setTimeout(() => {
            root.querySelectorAll('form').forEach((form) => { form.noValidate = true; });
            if (hoursForm()) baseline.hours = serialize(hoursForm());
            if (salaryForm()) baseline.salary = serialize(salaryForm());
            if (rentForm()) baseline.rent = serialize(rentForm());
            let old = {};
            try { old = JSON.parse(pane.dataset.payOld || '{}') || {}; } catch (e) { old = {}; }
            if (old.hours && hoursForm()) restorePlain(hoursForm(), old.hours);
            if (old.salary && salaryForm()) restorePlain(salaryForm(), old.salary);
            if (old.rent && rentForm()) restorePlain(rentForm(), old.rent);
            (Array.isArray(old.shift) ? old.shift : []).forEach((query) => {
                shifts[monthKey(query)] = { query, valid: true };
            });
            adoptShift();
            new MutationObserver(() => {
                const form = shiftForm();
                if (form && (!currentShift || currentShift.form !== form)) {
                    window.setTimeout(() => { adoptShift(); paint(); }, 0);
                }
            }).observe(root, { childList: true, subtree: true });
            if (Object.keys(old).length) paint();
        }, 0);
    });
})(jQuery);
</script>
