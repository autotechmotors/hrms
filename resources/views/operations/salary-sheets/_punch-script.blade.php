{{-- Salary sheet day grid: info cards, and Check-In / Check-Out edit in a modal. --}}
<script>
    (function ($) {
        if (!$) return;
        const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
        const halfUpRupees = (value) => {
    const num = Number(value) || 0;
    const sign = num < 0 ? -1 : 1;
    const twoDp = Math.round(Math.abs(num) * 100) / 100;
    const whole = sign * Math.round(twoDp);
    return whole === 0 ? 0 : whole;
};
const money = (value) => '₹' + halfUpRupees(value).toLocaleString('en-IN');
        const modalEl = document.getElementById('sgPunchModal');
        const form = document.getElementById('sgPunchForm');
        if (!modalEl || !form || !window.bootstrap) return;
        const modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        const title = document.getElementById('sgPunchTitle');
        const sub = document.getElementById('sgPunchSub');
        const hourInput = form.querySelector('[name="hour"]');
        const minuteInput = form.querySelector('[name="minute"]');
        const apInput = form.querySelector('[name="ap"]');
        let active = null;

        // ---- Info tooltips live in shared _tip-script ----
        const closeTip = () => {
            if (typeof window.__sgCloseTip === 'function') window.__sgCloseTip();
        };

        // ---- Double-click opens the edit popup ----
        const split = (time) => {
            if (!time) return {h: '', m: '00', ap: 'AM'};
            const parts = String(time).split(':');
            const hour = parseInt(parts[0], 10);
            return {h: hour % 12 === 0 ? 12 : hour % 12, m: String(parts[1] || '00').padStart(2, '0'), ap: hour >= 12 ? 'PM' : 'AM'};
        };
        $(document).on('dblclick', 'td.sg-edit', function () {
            const $td = $(this);
            const $wrap = $td.closest('.sg-grid-wrap');
            const field = $td.data('field');
            const date = $td.data('date');
            const label = field === 'in' ? @json(__('Check-In')) : @json(__('Check-Out'));
            const now = split($td.attr('data-time'));
            active = {td: $td, wrap: $wrap, field: field, date: date, label: label};
            title.textContent = label;
            sub.textContent = @json(__('Date')) + ': ' + date;
            hourInput.value = now.h;
            minuteInput.value = now.m;
            apInput.value = now.ap;
            closeTip();
            modal.show();
            setTimeout(() => hourInput.focus(), 200);
        });
        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (!active) return;
            const hour = parseInt(hourInput.value, 10);
            const minute = parseInt(minuteInput.value, 10);
            const ap = apInput.value;
            if (!(hour >= 1 && hour <= 12) || !(minute >= 0 && minute <= 59)) {
                window.toast(@json(__('Enter a time from 1:00 to 12:59, then pick AM or PM.')), 'er');
                return;
            }
            const text = hour + ':' + String(minute).padStart(2, '0') + ' ' + ap;
            window.askConfirm(
                @json(__('Are you sure you want to change')) + ' ' + active.label + ' ' + @json(__('on')) + ' ' + active.date + ' ' + @json(__('to')) + ' ' + text + '?',
                {label: @json(__('Yes'))}
            ).then((ok) => {
                if (!ok) return;
                const $td = active.td;
                const $wrap = active.wrap;
                const field = active.field;
                const date = active.date;
                $td.addClass('is-saving');
                modal.hide();
                $.ajax({
                    url: $wrap.data('punch-url'),
                    type: 'POST',
                    dataType: 'json',
                    data: {date: date, field: field, time: text},
                    headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'},
                    success(res) {
                        closeTip();
                        active = null;
                        const $card = $('[data-line="' + res.line_id + '"]');
                        if ($card.length) $card.replaceWith(res.html);
                        Object.keys(res.totals || {}).forEach((key) => {
                            $('[data-stat="' + key + '"]').text(money(res.totals[key]));
                        });
                        window.toast(res.message, 'ok');
                    },
                    error(xhr) {
                        $td.removeClass('is-saving');
                        const errors = xhr.responseJSON && xhr.responseJSON.errors;
                        const first = errors ? Object.values(errors)[0][0] : null;
                        window.toast(first || (xhr.responseJSON && xhr.responseJSON.message) || @json(__('Could not save the time.')), 'er');
                    }
                });
            });
        });
        modalEl.addEventListener('hidden.bs.modal', function () {
            if (active && active.td) active.td.removeClass('is-saving');
            form.reset();
        });
    })(window.jQuery);
</script>
