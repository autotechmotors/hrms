@once
    @push('scripts')
    <script>
    (function ($) {
        function refreshList() {
            if (typeof window.gpRefreshBoard === 'function') {
                window.gpRefreshBoard();
                return;
            }
            window.location.reload();
        }

        function send(target) {
            const submit = target.querySelector('[type="submit"]');
            const previous = submit ? submit.textContent : '';
            if (submit) {
                submit.disabled = true;
                submit.textContent = target.id === 'gpCutForm' ? 'Approving…' : 'Saving…';
            }
            $.ajax({
                url: target.action,
                method: 'POST',
                data: new FormData(target),
                processData: false,
                contentType: false,
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            }).done(function (body) {
                if (window.toast) window.toast((body && body.message) || 'Saved');
                const reject = bootstrap.Modal.getInstance(document.getElementById('gateRejectModal'));
                if (reject) reject.hide();
                const cancel = bootstrap.Modal.getInstance(document.getElementById('gateCancelModal'));
                if (cancel) cancel.hide();
                const approve = bootstrap.Modal.getInstance(document.getElementById('gateApproveModal'));
                if (approve) approve.hide();
                if (!document.getElementById('gpBoard') && body && body.redirect) {
                    window.location.href = body.redirect;
                    return;
                }
                refreshList();
            }).fail(function (xhr) {
                const errors = xhr.responseJSON && xhr.responseJSON.errors;
                const first = errors ? Object.values(errors)[0] : null;
                if (window.toast) window.toast((first && first[0]) || (xhr.responseJSON && xhr.responseJSON.message) || 'Could not save', 'er');
            }).always(function () {
                if (!submit) return;
                submit.disabled = false;
                submit.textContent = previous;
            });
        }

        document.addEventListener('submit', function (event) {
            const target = event.target;
            if (!target || !target.getAttribute || target.getAttribute('data-live') !== '1') return;
            if (target.id !== 'gateRejectForm' && target.id !== 'gateCancelForm' && target.id !== 'gpCutForm' && !target.classList.contains('gp-row-delete') && !target.classList.contains('gp-show-reject')) return;
            event.preventDefault();
            event.stopPropagation();
            if (target.dataset.confirm) {
                window.askConfirm(target.dataset.confirm, { danger: true, label: 'Delete' }).then(function (ok) {
                    if (ok) send(target);
                });
                return;
            }
            send(target);
        }, true);
    })(jQuery);
    </script>
    @endpush
@endonce
