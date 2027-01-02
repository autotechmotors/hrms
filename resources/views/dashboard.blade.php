@extends('layouts.app')
@section('title', __('Dashboard'))
@section('content')
    @include('dashboard._panel')
@endsection

@push('scripts')
<script>
(function ($) {
    let req = null;
    let pollReq = null;

    function currentStamp() {
        const panel = document.getElementById('dashPanel');
        return panel ? String(panel.getAttribute('data-since') || '') : '';
    }

    function bindPicker() {
        const input = document.getElementById('dashDates');
        if (!input || typeof flatpickr !== 'function' || input._flatpickr) return;
        const from = document.getElementById('dashFrom');
        const to = document.getElementById('dashTo');
        flatpickr(input, {
            mode: 'range',
            dateFormat: 'Y-m-d',
            altInput: true,
            altFormat: 'd M Y',
            locale: { rangeSeparator: ' – ' },
            altInputClass: 'in form-control',
            allowInput: false,
            disableMobile: true,
            maxDate: 'today',
            onReady: function (_, __, picker) {
                picker.altInput.setAttribute('aria-label', input.getAttribute('aria-label'));
            },
            onClose: function (dates, _, picker) {
                if (dates.length !== 2) picker.setDate([from.value, to.value], false);
            },
            defaultDate: [from.value, to.value],
            onChange: function (selected, value, instance) {
                if (selected.length !== 2) return;
                const start = instance.formatDate(selected[0], 'Y-m-d');
                const end = instance.formatDate(selected[1], 'Y-m-d');
                if (start === from.value && end === to.value) return;
                loadDash({ from: start, to: end });
            }
        });
    }

    function buildDashUrl(overrides) {
        const opts = overrides || {};
        const fromEl = document.getElementById('dashFrom');
        const toEl = document.getElementById('dashTo');
        const scopeEl = document.getElementById('dashScopeInput');
        const deptEl = document.getElementById('dashDeptFilter');

        const from = opts.from ?? (fromEl ? fromEl.value : '');
        const to = opts.to ?? (toEl ? toEl.value : '');
        const scope = opts.scope ?? (scopeEl ? scopeEl.value : '');
        const dept = Object.prototype.hasOwnProperty.call(opts, 'department_id')
            ? opts.department_id
            : (deptEl ? deptEl.value : '');

        const url = new URL(@json(route('dashboard')), window.location.origin);
        if (from) url.searchParams.set('from', from);
        if (to) url.searchParams.set('to', to);
        if (scope) url.searchParams.set('scope', scope);
        if (dept) url.searchParams.set('department_id', dept);
        url.searchParams.set('partial', '1');

        return url;
    }

    let timerState = {
        hasEmployee: false,
        running: false,
        workedSeconds: 0,
        syncedMonoMs: performance.now(),
        date: '',
        state: 'clock',
        statusLabel: 'Live',
        metaText: ''
    };

    function formatHms(totalSeconds) {
        const s = Math.max(0, Math.floor(Number(totalSeconds) || 0));
        const hrs = String(Math.floor(s / 3600)).padStart(2, '0');
        const mins = String(Math.floor((s % 3600) / 60)).padStart(2, '0');
        const secs = String(s % 60).padStart(2, '0');
        return hrs + ':' + mins + ':' + secs;
    }

    function readTimerFromPill() {
        const pill = document.getElementById('dashLivePill');
        if (!pill) return;
        const metaEl = document.getElementById('dashLiveMeta');
        const stateEl = document.getElementById('dashLiveState');
        timerState = {
            hasEmployee: pill.getAttribute('data-has-employee') === '1',
            running: pill.getAttribute('data-running') === '1',
            workedSeconds: parseInt(pill.getAttribute('data-worked') || '0', 10) || 0,
            syncedMonoMs: performance.now(),
            date: String(pill.getAttribute('data-date') || ''),
            state: String(pill.getAttribute('data-state') || 'clock'),
            statusLabel: stateEl ? stateEl.textContent : 'Live',
            metaText: metaEl && !metaEl.hidden ? metaEl.textContent : ''
        };
    }

    function paintLivePill(nowDisplayOverride) {
        const pill = document.getElementById('dashLivePill');
        const stateEl = document.getElementById('dashLiveState');
        const clockEl = document.getElementById('dashFresh');
        const metaEl = document.getElementById('dashLiveMeta');
        if (!pill || !clockEl) return;

        pill.classList.remove('is-idle', 'is-working', 'is-gate_pass', 'is-checked_out', 'is-clock');
        pill.classList.add('is-' + (timerState.state || 'clock'));
        if (stateEl && timerState.statusLabel) {
            stateEl.textContent = timerState.statusLabel;
        }
        if (timerState.hasEmployee) {
            const elapsedSinceSync = timerState.running
                ? Math.max(0, Math.floor((performance.now() - timerState.syncedMonoMs) / 1000))
                : 0;
            clockEl.textContent = formatHms(timerState.workedSeconds + elapsedSinceSync);
        } else if (nowDisplayOverride) {
            clockEl.textContent = nowDisplayOverride;
        }
        if (metaEl) {
            if (timerState.metaText) {
                metaEl.textContent = timerState.metaText;
                metaEl.hidden = false;
            } else {
                metaEl.textContent = '';
                metaEl.hidden = true;
            }
        }
    }

    function applyServerTimer(payload, fallbackClock) {
        if (!payload) {
            paintLivePill(fallbackClock);
            return;
        }
        let metaText = '';
        if (payload.in_label) {
            metaText = @json(__('IN')) + ' ' + payload.in_label;
            if (payload.gate_pass_out_label) {
                metaText += ' · ' + @json(__('GP')) + ' ' + payload.gate_pass_out_label;
            } else if (payload.out_label) {
                metaText += ' · ' + @json(__('OUT')) + ' ' + payload.out_label;
            }
        }
        timerState = {
            hasEmployee: !!payload.has_employee,
            running: !!payload.running,
            workedSeconds: parseInt(payload.worked_seconds || 0, 10) || 0,
            syncedMonoMs: performance.now(),
            date: String(payload.date || ''),
            state: String(payload.state || 'clock'),
            statusLabel: String(payload.status_label || @json(__('Live'))),
            metaText: metaText
        };
        paintLivePill(payload.formatted || fallbackClock);
    }

    function replacePanel(html) {
        const picker = document.getElementById('dashDates')?._flatpickr;
        if (picker) picker.destroy();
        $('#dashPanel').replaceWith(html);
        bindPicker();
        readTimerFromPill();
        paintLivePill();
    }

    function loadDash(overrides) {
        const url = buildDashUrl(overrides);

        if (req) req.abort();
        if (pollReq) pollReq.abort();
        const panel = document.getElementById('dashPanel');
        if (panel) panel.classList.add('is-loading');

        req = $.ajax({
            url: url.toString(),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).done(function (html) {
            replacePanel(html);
            const clean = new URL(url);
            clean.searchParams.delete('partial');
            history.replaceState(null, '', clean.pathname + clean.search);
        }).fail(function (xhr) {
            if (xhr.statusText === 'abort') return;
            if (panel) panel.classList.remove('is-loading');
            const picker = document.getElementById('dashDates')?._flatpickr;
            if (picker) picker.setDate([$('#dashFrom').val(), $('#dashTo').val()], false);
            if (window.toast) window.toast(@json(__('Could not load this view.')), 'er');
        });
    }

    function pollLiveDash() {
        if (document.hidden || (req && req.readyState !== 4) || (pollReq && pollReq.readyState !== 4)) return;
        if (document.querySelector('.flatpickr-calendar.open, #dashFilters[open]')) return;

        const url = buildDashUrl();
        url.searchParams.set('since', currentStamp());

        pollReq = $.ajax({
            url: url.toString(),
            dataType: 'json',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).done(function (res) {
            if (!res || document.querySelector('.flatpickr-calendar.open, #dashFilters[open]')) return;
            if (res.unchanged) {
                applyServerTimer(res.self_timer, res.refreshed_at);
                return;
            }
            if (res.html) {
                replacePanel(res.html);
            }
        });
    }

    $(document).on('click', '#dashFilterOpen', function () {
        const sheet = document.getElementById('dashFilters');
        sheet.querySelector('form').reset();
        sheet.querySelector('[type=submit]').disabled = false;
        sheet.showModal();
    });
    $(document).on('click', '#dashFilterClose', function () {
        this.closest('dialog').close();
    });
    $(document).on('click', '#dashFilters', function (event) {
        if (event.target === this) this.close();
    });
    $(document).on('click', '#dashFilterReset', function () {
        const form = this.form;
        if (form.elements.scope) form.elements.scope.value = 'assigned';
        if (form.elements.department_id) form.elements.department_id.value = '';
    });
    $(document).on('submit', '#dashFilterForm', function (event) {
        event.preventDefault();
        const scope = this.elements.scope?.value || $('#dashScopeInput').val();
        const department = scope === 'self' ? '' : (this.elements.department_id?.value || '');
        this.closest('dialog').close();
        loadDash({ scope: scope, department_id: department });
    });
    $(document).on('keydown', '[data-dash-dept][role="button"]', function (event) {
        if (event.key === 'Enter' || event.key === ' ') {
            event.preventDefault();
            this.click();
        }
    });

    $(document).on('click', '#dashPanel [data-dash-dept]', function () {
        const deptId = String($(this).attr('data-dash-dept') || '');
        const current = String($('#dashDeptFilter').val() || '');
        const nextDept = (deptId !== '' && deptId === current) ? '' : deptId;
        loadDash({ department_id: nextDept });
    });

    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) pollLiveDash();
    });
    window.addEventListener('focus', pollLiveDash);

    bindPicker();
    readTimerFromPill();
    paintLivePill();
    if (document.getElementById('dashLivePill')) {
        setInterval(function () {
            if (timerState.hasEmployee && timerState.running) paintLivePill();
        }, 1000);
    }
    setInterval(pollLiveDash, 5000);
})(jQuery);
</script>
@endpush
