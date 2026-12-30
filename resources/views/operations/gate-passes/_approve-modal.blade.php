<div class="modal fade" id="gateApproveModal" tabindex="-1" aria-labelledby="gpCutTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" id="gpCutForm" action="#" data-live="1">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="gpCutTitle">{{ __('Approve Gate Pass') }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
            </div>
            <div class="modal-body lv-modal-body">
                <p class="lv-modal-help" id="gpCutName"></p>
                <div class="gp-cut-note" id="gpCutNote" aria-live="polite"></div>
                <label class="gp-cut-check" id="gpCutBox" hidden>
                    <input type="checkbox" name="no_cutoff" value="1" id="gpCutCheck">
                    <span>
                        <b>{{ __('No cutoff') }}</b>
                        <small>{{ __('Checked: do not cut working hours for this personal pass. Empty: cut the time outside break.') }}</small>
                    </span>
                </label>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                <button type="submit" class="btn pr" id="gpCutSubmit">{{ __('Approve') }}</button>
            </div>
        </form>
    </div>
</div>

@push('scripts')
<script>
(function ($) {
    const modal = document.getElementById('gateApproveModal');
    if (!modal || !$) return;
    const text = {
        approveTitle: @json(__('Approve Gate Pass')),
        approve: @json(__('Approve')),
        cutTitle: @json(__('Pay cutoff')),
        save: @json(__('Save')),
        loading: @json(__('Checking the break time…')),
        failed: @json(__('Could not load the break check. Empty box cuts the time outside break.')),
        office: @json(__('Office work never cuts working hours. No option is needed.')),
    };
    let request = null;

    modal.addEventListener('show.bs.modal', function (event) {
        const btn = event.relatedTarget;
        if (!btn) return;
        const change = btn.getAttribute('data-mode') === 'change';
        const personal = btn.getAttribute('data-personal') !== '0';
        const note = document.getElementById('gpCutNote');
        const box = document.getElementById('gpCutBox');
        const check = document.getElementById('gpCutCheck');

        document.getElementById('gpCutForm').action = btn.getAttribute('data-action') || '#';
        document.getElementById('gpCutName').textContent = btn.getAttribute('data-name') || '';
        document.getElementById('gpCutTitle').textContent = change ? text.cutTitle : text.approveTitle;
        document.getElementById('gpCutSubmit').textContent = change ? text.save : text.approve;
        check.checked = change && btn.getAttribute('data-no-cutoff') === '1';
        note.textContent = '';
        box.hidden = !personal;
        check.disabled = !personal;
        if (request) request.abort();
        if (!personal) {
            note.textContent = text.office;
            return;
        }

        note.textContent = text.loading;
        request = $.ajax({
            url: btn.getAttribute('data-preview'),
            method: 'GET',
            dataType: 'json',
            headers: {'X-Requested-With': 'XMLHttpRequest'},
        }).done(function (data) {
            note.textContent = '';
            (data.lines || []).forEach(function (line) {
                const p = document.createElement('p');
                p.textContent = line;
                note.appendChild(p);
            });
        }).fail(function (xhr) {
            if (xhr.statusText === 'abort') return;
            note.textContent = text.failed;
        });
    });
})(window.jQuery);
</script>
@endpush
