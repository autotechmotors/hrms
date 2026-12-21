<script>
(function ($) {
    if (window.sgAdvanceBound) return;
    window.sgAdvanceBound = true;
    var token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    var modalEl = document.getElementById('sgAdvModal');
    if (!modalEl) return;

    function money(value) {
        return '₹' + Number(value || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    }

    function reasonValue(form) {
        var pick = form.find('[name="reason_pick"]').val();
        if (pick === 'other') return $.trim(form.find('[name="reason_other"]').val());
        return pick || '';
    }

    function paint() {
        var form = $('#sgAdvForm');
        var opening = Number(form.data('opening') || 0);
        var previous = Number(form.data('default') || 0);
        var amount = Number(form.find('[name="amount"]').val() || 0);
        var remaining = Math.max(0, opening - amount);
        var month = form.data('month') || '';
        $('#sgAdvConfirm').html(
            '<table class="sg-adv-table"><tbody>'
            + '<tr><td>Total outstanding advance</td><td>' + money(opening) + '</td></tr>'
            + '<tr><td>Previous default deduction</td><td>' + money(previous) + '</td></tr>'
            + '<tr><td>New monthly deduction</td><td>' + money(amount) + '</td></tr>'
            + '<tr><td>Remaining balance</td><td>' + money(remaining) + '</td></tr>'
            + '<tr><td>Current month</td><td>' + month + '</td></tr>'
            + '</tbody></table>'
            + '<p>' + money(amount) + ' will be deducted from ' + month + ' salary. The remaining ' + money(remaining) + ' will be carried forward to future months.</p>'
        );
        var needReason = amount + 0.001 < previous;
        $('#sgAdvReasonWrap').toggle(needReason);
    }

    $(document).on('click', '.sg-adv-edit', function () {
        var button = $(this);
        var form = $('#sgAdvForm');
        form.data('url', button.data('url'));
        form.data('advance', button.data('advance'));
        form.data('opening', button.data('opening'));
        form.data('default', button.data('default'));
        form.data('month', button.data('month'));
        $('#sgAdvName').text(button.data('name') + ' · ' + button.data('title'));
        form.find('[name="amount"]').val(button.data('amount')).attr('max', button.data('opening'));
        form.find('[name="reason_pick"]').val('');
        form.find('[name="reason_other"]').val('').prop('hidden', true);
        paint();
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    });

    $(document).on('input', '#sgAdvForm [name="amount"]', paint);
    $(document).on('change', '#sgAdvForm [name="reason_pick"]', function () {
        $('#sgAdvForm [name="reason_other"]').prop('hidden', $(this).val() !== 'other');
    });

    $(document).on('submit', '#sgAdvForm', function (event) {
        event.preventDefault();
        var form = $(this);
        var opening = Number(form.data('opening') || 0);
        var previous = Number(form.data('default') || 0);
        var amount = Number(form.find('[name="amount"]').val());
        if (isNaN(amount) || amount < 0) {
            window.toast('Deduction cannot be negative.', 'er');
            return;
        }
        if (amount - opening > 0.001) {
            window.toast('Deduction cannot be more than the outstanding advance.', 'er');
            return;
        }
        var reason = reasonValue(form);
        if (amount + 0.001 < previous && reason.length < 3) {
            window.toast('A reason is required when the deduction is reduced or skipped.', 'er');
            return;
        }
        var button = form.find('[type="submit"]').prop('disabled', true);
        $.ajax({
            url: form.data('url'),
            method: 'POST',
            dataType: 'json',
            data: {
                _token: token,
                advance_id: form.data('advance'),
                amount: amount,
                reason: reason,
                confirmed: 1
            }
        }).done(function (res) {
            bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            window.toast(res.message || 'Advance deduction saved.');
            var card = document.querySelector('[data-line="' + res.line_id + '"]');
            if (card && res.html) {
                card.outerHTML = res.html;
            }
            if (res.totals) {
                var earned = document.querySelector('[data-stat="earned"]');
                var advance = document.querySelector('[data-stat="advance"]');
                var deductions = document.querySelector('[data-stat="deductions"]');
                var net = document.querySelector('[data-stat="net"]');
                if (earned) earned.textContent = money(res.totals.earned);
                if (advance) advance.textContent = money(res.totals.advance);
                if (deductions) deductions.textContent = money(res.totals.deductions);
                if (net) net.textContent = money(res.totals.net);
            }
        }).fail(function (xhr) {
            var message = xhr.responseJSON && xhr.responseJSON.errors
                ? (Object.values(xhr.responseJSON.errors)[0] || [])[0]
                : (xhr.responseJSON && xhr.responseJSON.message);
            window.toast(message || 'Could not save the advance deduction.', 'er');
        }).always(function () {
            button.prop('disabled', false);
        });
    });
})(jQuery);
</script>
