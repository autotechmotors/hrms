<script>
(function ($) {
    const box = document.getElementById('documents');
    const list = box.querySelector('[data-doc-list]');
    const count = box.querySelector('[data-doc-count]');
    const upload = document.getElementById('efDocUpload');
    const failText = @json(__('Something went wrong'));

    function paint(res) {
        list.innerHTML = res.html || '';
        count.textContent = res.count ?? 0;
        if (window.toast) window.toast(res.message, 'ok');
    }

    function fail(xhr) {
        const body = xhr.responseJSON || {};
        const first = body.errors ? Object.values(body.errors)[0][0] : null;
        if (window.toast) window.toast(first || (xhr.status && xhr.status < 500 && body.message) || failText, 'er');
    }

    if (upload) {
        const file = document.getElementById('efDocFile');
        const title = document.getElementById('efDocTitle');
        const fileName = upload.querySelector('[data-doc-file]');
        const blank = fileName.textContent;
        const opener = box.querySelector('header [data-doc-toggle]');
        const send = upload.querySelector('[type="submit"]');

        function toggle(open) {
            upload.hidden = !open;
            opener.setAttribute('aria-expanded', open ? 'true' : 'false');
            opener.hidden = open;
            if (open) {
                title.focus();
            } else {
                upload.reset();
                fileName.textContent = blank;
            }
        }

        box.querySelectorAll('[data-doc-toggle]').forEach((btn) => {
            btn.addEventListener('click', () => toggle(upload.hidden));
        });

        file.addEventListener('change', () => {
            const picked = file.files && file.files[0];
            fileName.textContent = picked ? picked.name : blank;
            if (picked && !title.value.trim()) title.value = picked.name.replace(/\.[^.]+$/, '');
        });

        $(upload).on('submit', function (event) {
            event.preventDefault();
            if (send.disabled) return;
            send.disabled = true;
            $.ajax({
                url: upload.action,
                method: 'POST',
                data: new FormData(upload),
                processData: false,
                contentType: false,
                dataType: 'json',
            }).done((res) => {
                paint(res);
                toggle(false);
            }).fail(fail).always(() => { send.disabled = false; });
        });
    }

    $(list).on('click', '[data-doc-delete]', function () {
        const btn = this;
        window.askConfirm(@json(__('Delete this document?')), { label: @json(__('Delete')), danger: true }).then((ok) => {
            if (!ok) return;
            btn.disabled = true;
            $.ajax({
                url: btn.dataset.docDelete,
                method: 'POST',
                data: { _token: box.dataset.token, _method: 'DELETE' },
                dataType: 'json',
            }).done(paint).fail((xhr) => {
                btn.disabled = false;
                fail(xhr);
            });
        });
    });

    const viewModal = document.getElementById('docViewModal');
    if (viewModal) {
        const viewTitle = document.getElementById('docViewTitle');
        const viewName = document.getElementById('docViewName');
        const image = document.getElementById('docViewImage');
        const frame = document.getElementById('docViewFrame');
        const fileBox = document.getElementById('docViewFile');
        const download = document.getElementById('docViewDownload');

        viewModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            if (!btn) return;
            const kind = btn.dataset.kind;
            viewTitle.textContent = btn.dataset.title || @json(__('Document'));
            viewName.textContent = btn.dataset.name || '';
            download.href = btn.dataset.download || '#';
            image.hidden = kind !== 'image';
            frame.hidden = kind !== 'pdf';
            fileBox.hidden = kind === 'image' || kind === 'pdf';
            if (kind === 'image') {
                image.src = btn.dataset.src;
                image.alt = viewTitle.textContent;
            } else if (kind === 'pdf') {
                frame.src = btn.dataset.src;
            }
        });

        viewModal.addEventListener('hidden.bs.modal', function () {
            image.removeAttribute('src');
            frame.removeAttribute('src');
        });
    }
})(jQuery);
</script>
