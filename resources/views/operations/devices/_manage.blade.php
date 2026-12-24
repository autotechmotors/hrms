@once
    @push('scripts')
        <script>
            (function ($) {
                if (!$) return;
                const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
                const board = function () { return document.getElementById('dvDeviceBoard'); };

                const bindConfirm = function (root) {
                    if (!root) return;
                    root.querySelectorAll('form[data-confirm]').forEach(function (form) {
                        if (form.dataset.confirmBound === '1') return;
                        form.dataset.confirmBound = '1';
                        form.addEventListener('submit', function (event) {
                            if (form.dataset.confirmed === '1') return;
                            event.preventDefault();
                            if (!window.askConfirm) return;
                            window.askConfirm(form.dataset.confirm || '').then(function (ok) {
                                if (!ok) return;
                                form.dataset.confirmed = '1';
                                form.requestSubmit();
                            });
                        });
                    });
                };

                const hideModal = function (el) {
                    if (!el || !window.bootstrap) return;
                    const instance = bootstrap.Modal.getInstance(el);
                    if (instance) instance.hide();
                };

                const refreshShow = function () {
                    const facts = document.getElementById('dvShowFacts');
                    if (!facts) return;
                    $.ajax({
                        url: window.location.href,
                        method: 'GET',
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    }).done(function (html) {
                        const wrap = document.createElement('div');
                        wrap.innerHTML = html;
                        const next = wrap.querySelector('#dvShowFacts');
                        if (next) facts.replaceWith(next);
                        const title = wrap.querySelector('.ph h1');
                        const heading = document.querySelector('.ph h1');
                        if (title && heading) heading.textContent = title.textContent;
                        const nextDelete = wrap.querySelector('[data-device-delete]');
                        const deleteButton = document.querySelector('[data-device-delete]');
                        if (nextDelete && deleteButton) deleteButton.dataset.name = nextDelete.dataset.name || '';
                    });
                };

                const refreshDevices = function () {
                    const root = board();
                    if (!root) return $.Deferred().resolve().promise();
                    return $.ajax({
                        url: @json(route('devices.index')),
                        method: 'GET',
                        data: { partial: 1 },
                        headers: { 'X-Requested-With': 'XMLHttpRequest' },
                    }).done(function (html) {
                        const wrap = document.createElement('div');
                        wrap.innerHTML = html;
                        const next = wrap.querySelector('#dvDeviceBoard');
                        if (next) root.replaceWith(next);
                        const tiles = document.querySelectorAll('#dvDeviceBoard .dv-tile').length;
                        document.querySelectorAll('.dv-kpi b').forEach(function (node, index) {
                            if (index === 0) node.textContent = String(tiles);
                        });
                        const overview = document.querySelector('.dv-overview-title p');
                        if (overview) overview.textContent = overview.textContent.replace(/^\d+/, String(tiles));
                        const listLead = document.querySelector('.dv-list-head p');
                        if (listLead) listLead.textContent = listLead.textContent.replace(/^\d+/, String(tiles));
                        bindConfirm(document.getElementById('dvDeviceBoard'));
                        if (window.dvReloadDeviceCounts) window.dvReloadDeviceCounts();
                    });
                };

                const failMessage = function (xhr) {
                    const errors = xhr.responseJSON && xhr.responseJSON.errors;
                    if (errors) {
                        const first = Object.values(errors)[0];
                        if (first && first[0]) return first[0];
                    }
                    return (xhr.responseJSON && xhr.responseJSON.message) || @json(__('Could not save the device.'));
                };

                $(document).on('submit', 'form.dv-device-form', function (event) {
                    event.preventDefault();
                    const form = this;
                    const button = form.querySelector('[type="submit"]');
                    if (button) button.disabled = true;
                    $.ajax({
                        url: form.action,
                        method: 'POST',
                        data: $(form).serialize(),
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                    }).done(function (res) {
                        hideModal(form.closest('.modal'));
                        if (window.toast) window.toast(res.message || @json(__('Saved')), 'ok');
                        if (board()) {
                            refreshDevices();
                        } else {
                            refreshShow();
                        }
                    }).fail(function (xhr) {
                        if (window.toast) window.toast(failMessage(xhr), 'er');
                    }).always(function () {
                        if (button) button.disabled = false;
                    });
                });

                $(document).on('click', '[data-device-view]', function () {
                    const button = this;
                    const set = function (key, value) {
                        const node = document.querySelector('#viewDeviceModal [data-view="' + key + '"]');
                        if (node) node.textContent = value || '—';
                    };
                    set('name', button.dataset.name);
                    set('place', button.dataset.place);
                    set('role', button.dataset.role);
                    set('status', button.dataset.status ? button.dataset.status.charAt(0).toUpperCase() + button.dataset.status.slice(1) : '');
                    set('register', button.dataset.register);
                    set('lan', button.dataset.lan);
                    set('ip', button.dataset.ip);
                    set('port', button.dataset.port);
                    set('username', button.dataset.username);
                    set('password', button.dataset.password === '1' ? @json(__('Saved')) : @json(__('Not saved')));
                    const lead = document.getElementById('viewDeviceLead');
                    if (lead) lead.textContent = button.dataset.name || '—';
                    const people = document.getElementById('viewDevicePeople');
                    if (people) people.href = button.dataset.show || '#';
                    const edit = document.getElementById('viewDeviceEdit');
                    if (edit) edit.dataset.edit = button.dataset.edit || '';
                    const modal = document.getElementById('viewDeviceModal');
                    if (modal && window.bootstrap) bootstrap.Modal.getOrCreateInstance(modal).show();
                });

                $(document).on('click', '#viewDeviceEdit', function () {
                    const target = this.dataset.edit;
                    hideModal(document.getElementById('viewDeviceModal'));
                    const modal = target ? document.querySelector(target) : null;
                    if (modal && window.bootstrap) {
                        setTimeout(function () { bootstrap.Modal.getOrCreateInstance(modal).show(); }, 200);
                    }
                });

                $(document).on('click', '[data-device-delete]', function () {
                    const button = this;
                    const name = button.dataset.name || '';
                    const message = @json(__('Remove :name? People enrolled on it are removed from this list.')).replace(':name', name);
                    const run = function () {
                        $.ajax({
                            url: button.dataset.url,
                            method: 'POST',
                            data: { _token: csrf, _method: 'DELETE' },
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                        }).done(function (res) {
                            if (window.toast) window.toast(res.message || @json(__('Device removed.')), res.warning ? 'wn' : 'ok');
                            if (board()) refreshDevices();
                            else window.location.href = @json(route('devices.index'));
                        }).fail(function (xhr) {
                            if (window.toast) window.toast(failMessage(xhr), 'er');
                        });
                    };
                    if (window.askConfirm) {
                        window.askConfirm(message, { danger: true, label: @json(__('Delete')) }).then(function (ok) {
                            if (ok) run();
                        });
                    }
                });
            })(window.jQuery);
        </script>
    @endpush
@endonce
