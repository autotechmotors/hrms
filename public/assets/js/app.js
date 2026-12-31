(function () {
    const host = () => document.getElementById('toastHost');
    const icons = {
        ok: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>',
        er: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M15 9l-6 6M9 9l6 6"/></svg>',
        wn: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M12 9v4M12 17h.01"/><path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0z"/></svg>',
        info: '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><path d="M12 16v-4M12 8h.01"/></svg>',
    };

    window.toast = function toast(message, type = 'ok', duration = 4200) {
        const root = host();
        if (!root || !message) {
            return;
        }
        const kind = icons[type] ? type : 'info';
        const item = document.createElement('div');
        item.className = `toast-item ${kind}`;
        item.setAttribute('role', 'status');

        const ico = document.createElement('span');
        ico.className = 'toast-ico';
        ico.innerHTML = icons[kind];

        const copy = document.createElement('div');
        copy.className = 'toast-copy';
        const text = document.createElement('p');
        text.textContent = String(message);
        copy.appendChild(text);

        const close = document.createElement('button');
        close.className = 'toast-x';
        close.type = 'button';
        close.setAttribute('aria-label', 'Dismiss');
        close.textContent = '×';

        item.style.setProperty('--toast-ms', `${Math.max(1200, duration)}ms`);
        item.append(ico, copy, close);

        const dismiss = () => {
            if (item.classList.contains('out')) {
                return;
            }
            item.classList.add('out');
            window.setTimeout(() => item.remove(), 220);0
        };
        close.addEventListener('click', dismiss);
        root.appendChild(item);
        requestAnimationFrame(() => {
            requestAnimationFrame(() => item.classList.add('in'));
        });
        if (duration > 0) {
            window.setTimeout(dismiss, duration);
        }
        return item;
    };
})();

(function () {
    const standalone = () => window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    const ios = () => {
        const ua = navigator.userAgent || '';
        return /iPhone|iPod|iPad/i.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    };
    const iosSafari = () => ios() && /Safari/i.test(navigator.userAgent || '') && !/CriOS|FxiOS|EdgiOS|OPiOS/i.test(navigator.userAgent || '');
    let deferredPrompt = null;

    const buttons = () => document.querySelectorAll('[data-pwa-install]');
    const reveal = () => {
        if (standalone()) {
            return;
        }
        buttons().forEach((button) => {
            button.hidden = false;
        });
    };
    const hide = () => {
        buttons().forEach((button) => {
            button.hidden = true;
        });
        const sheet = document.getElementById('pwaSheet');
        if (sheet) {
            sheet.hidden = true;
        }
    };
    const closeSheet = () => {
        const sheet = document.getElementById('pwaSheet');
        if (sheet) {
            sheet.hidden = true;
        }
    };
    const openIosSheet = () => {
        const sheet = document.getElementById('pwaSheet');
        const steps = document.getElementById('pwaSteps');
        if (!sheet || !steps) {
            return;
        }
        const lines = iosSafari()
            ? ['Tap the Share button in Safari.', 'Tap Add to Home Screen.', 'Tap Add.']
            : ['Open this page in Safari.', 'Tap the Share button.', 'Tap Add to Home Screen, then Add.'];
        steps.replaceChildren(...lines.map((text) => {
            const item = document.createElement('li');
            item.textContent = text;
            return item;
        }));
        sheet.hidden = false;
    };

    window.addEventListener('beforeinstallprompt', (event) => {
        event.preventDefault();
        deferredPrompt = event;
        reveal();
    });
    window.addEventListener('appinstalled', () => {
        deferredPrompt = null;
        hide();
    });
    document.addEventListener('click', (event) => {
        if (event.target.closest('[data-pwa-close]') || event.target.id === 'pwaSheet') {
            closeSheet();
            return;
        }
        const opener = event.target.closest('[data-pwa-install]');
        if (!opener) {
            return;
        }
        event.preventDefault();
        if (deferredPrompt) {
            const prompt = deferredPrompt;
            deferredPrompt = null;
            prompt.prompt();
            prompt.userChoice.then((choice) => {
                if (choice.outcome === 'accepted') {
                    hide();
                }
            });
            return;
        }
        if (ios()) {
            openIosSheet();
            return;
        }
        if (window.toast) {
            window.toast('Use the browser menu to install HRMS.', 'info');
        }
    });
    document.addEventListener('DOMContentLoaded', () => {
        if (standalone()) {
            hide();
            return;
        }
        if (ios()) {
            reveal();
        }
    });
})();

document.addEventListener('show.bs.modal', (event) => {
    const modal = event.target;
    if (!modal || !modal.classList || !modal.classList.contains('modal')) {
        return;
    }
    if (modal.parentElement !== document.body) {
        document.body.appendChild(modal);
    }
});

(function () {
    function initTimePickers(scope) {
        (scope || document).querySelectorAll('input[type="time"]').forEach((input) => {
            if (input.dataset.picked || input.hasAttribute('data-native') || typeof flatpickr !== 'function') {
                return;
            }
            input.dataset.picked = '1';
            const modal = input.closest('.modal');
            const fp = flatpickr(input, {
                enableTime: true,
                noCalendar: true,
                dateFormat: 'H:i',
                altInput: true,
                altFormat: 'h:i K',
                altInputClass: 'in form-control',
                time_24hr: false,
                minuteIncrement: 1,
                allowInput: true,
                ignoreReadonly: true,
                disableMobile: true,
                appendTo: modal || undefined,
            });
            if (fp && fp.altInput) {
                fp.altInput.dataset.sourceName = input.name || '';
                fp.altInput.disabled = input.disabled;
                fp.altInput.required = !input.disabled && input.required;
                if (!fp.altInput.required) {
                    fp.altInput.removeAttribute('required');
                }
            }
        });
    }

    function setTimeFieldState(input, options) {
        if (!input) {
            return;
        }
        const disabled = Boolean(options && options.disabled);
        const required = !disabled && Boolean(options && options.required);
        input.disabled = disabled;
        input.required = required;
        if (!required) {
            input.removeAttribute('required');
        }
        const alt = input._flatpickr && input._flatpickr.altInput;
        if (disabled && input._flatpickr && input._flatpickr.isOpen) {
            input._flatpickr.close();
        }
        if (alt) {
            alt.disabled = disabled;
            alt.required = required;
            if (!required) {
                alt.removeAttribute('required');
            }
        }
    }

    function setTimeFieldValue(input, value) {
        if (!input) {
            return;
        }
        if (input._flatpickr) {
            input._flatpickr.setDate(value || '', false, 'H:i');
        } else {
            input.value = value || '';
        }
    }

    function destroySelect2(el) {
        if (!window.jQuery || !jQuery.fn.select2) {
            return;
        }
        const select = jQuery(el);
        if (select.hasClass('select2-hidden-accessible')) {
            select.select2('destroy');
        }
    }

    function bindSelect2LabelGuard() {
        if (window.__hrmsSelect2LabelGuard) {
            return;
        }
        window.__hrmsSelect2LabelGuard = true;
        document.addEventListener('click', (event) => {
            const label = event.target?.closest?.('label');
            if (!label) {
                return;
            }
            const ctrl = label.control || (label.htmlFor ? document.getElementById(label.htmlFor) : null);
            if (!ctrl || ctrl.tagName !== 'SELECT' || !ctrl.classList.contains('select2-hidden-accessible')) {
                return;
            }
            // Prevent wrapping or for="id" <label> from triggering OS native <select> popup alongside Select2.
            if (event.target.closest('.select2-container')) {
                event.preventDefault();
                return;
            }
            if (event.target.closest('input, textarea, button, a')) {
                return;
            }
            event.preventDefault();
            if (!ctrl.disabled && window.jQuery) {
                jQuery(ctrl).select2('open');
            }
        });
    }

    function initSelect2(scope) {
        if (!window.jQuery || !jQuery.fn.select2) {
            return;
        }
        bindSelect2LabelGuard();
        jQuery(scope || document).find('select').not('[data-native]').each(function bindSelect() {
            const el = this;
            if (el.closest('[hidden]')) {
                return;
            }
            const select = jQuery(el);
            if (select.prop('multiple') && select.closest('.tw').length) {
                return;
            }
            destroySelect2(el);
            const optionCount = el.querySelectorAll('option').length;
            const alwaysSearch = !!el.closest('#employeeForm') || select.is('[data-search]');
            const blank = select.find('option[value=""]').first();
            select.select2({
                width: '100%',
                dropdownParent: jQuery(document.body),
                minimumResultsForSearch: (alwaysSearch || optionCount > 5) ? 0 : Infinity,
                placeholder: select.attr('data-placeholder') || (blank.length ? blank.text() : undefined),
                scrollAfterSelect: false,
            });
            el.setAttribute('tabindex', '-1');
            select.off('mousedown.hrms-guard click.hrms-guard select2:open.hrms select2:close.hrms change.hrms-filter');
            select.on('mousedown.hrms-guard click.hrms-guard', (event) => {
                event.preventDefault();
                event.stopPropagation();
                if (!el.disabled) {
                    select.select2('open');
                }
            });
            select.on('select2:open.hrms', () => {
                document.body.classList.add('select2-open');
                window.requestAnimationFrame(() => {
                    if (select.is('[data-parent-list], [data-role-list]')) {
                        const menu = document.querySelector('.select2-container--open .select2-dropdown');
                        const holder = document.querySelector('body > .select2-container--open');
                        const field = select.next('.select2-container')[0];
                        menu?.classList.add('parent-menu');
                        menu?.classList.remove('select2-dropdown--above');
                        menu?.classList.add('select2-dropdown--below');
                        if (holder && field) {
                            const rect = field.getBoundingClientRect();
                            holder.style.top = `${rect.bottom + window.scrollY}px`;
                            holder.style.left = `${rect.left + window.scrollX}px`;
                            holder.style.width = `${rect.width}px`;
                            if (menu) {
                                menu.style.width = `${rect.width}px`;
                            }
                        }
                    }
                    const search = document.querySelector('.select2-container--open .select2-search__field');
                    search?.focus({ preventScroll: true });
                });
            });
            select.on('select2:close.hrms', () => {
                if (!document.querySelector('.select2-container--open')) {
                    document.body.classList.remove('select2-open');
                }
            });
            if (select.is('[data-submit]') && !select.closest('[data-ajax-filter]').length) {
                select.on('change.hrms-filter', function submitFilter() {
                    this.form?.submit();
                });
            }
        });
    }

    // Export synchronously so inline @stack('scripts') views running before DOMContentLoaded can use window.HRMS immediately.
    window.HRMS = Object.assign(window.HRMS || {}, {
        destroySelect2,
        initSelect2,
        initTimePickers,
        setTimeFieldState,
        setTimeFieldValue,
    });
})();

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('a[data-back]').forEach((link) => {
        link.addEventListener('click', (event) => {
            const ref = document.referrer;
            if (!ref || window.history.length < 2) {
                return;
            }
            try {
                const from = new URL(ref);
                if (from.origin !== window.location.origin || from.pathname === window.location.pathname) {
                    return;
                }
                event.preventDefault();
                window.history.back();
            } catch (error) {
                return;
            }
        });
    });
    const moreBtn = document.getElementById('tabMoreBtn');
    const moreSheet = document.getElementById('tabMore');
    if (moreBtn && moreSheet) {
        moreBtn.addEventListener('click', () => {
            const open = moreSheet.classList.toggle('open');
            moreSheet.hidden = !open;
            moreBtn.classList.toggle('on', open);
            moreBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }
    if ('serviceWorker' in navigator && window.isSecureContext) {
        navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(() => {});
    }

    (window.__TOASTS__ || []).forEach((item) => {
        window.toast(item.message, item.type || 'ok');
    });

    const confirmModal = document.getElementById('confirmModal');
    const confirmText = document.getElementById('confirmText');
    const confirmButton = document.getElementById('confirmButton');
    let pendingForm = null;
    let pendingResolve = null;
    let returnModal = null;

    const revealConfirm = () => {
        if (!confirmModal) return;
        bootstrap.Modal.getOrCreateInstance(confirmModal).show();
    };

    const showConfirm = (message) => {
        if (confirmText) {
            confirmText.textContent = message;
        }
        const open = Array.from(document.querySelectorAll('.modal.show')).find((node) => node !== confirmModal);
        if (!open) {
            returnModal = null;
            revealConfirm();
            return;
        }
        returnModal = open;
        open.addEventListener('hidden.bs.modal', function openedNext() {
            open.removeEventListener('hidden.bs.modal', openedNext);
            revealConfirm();
        });
        bootstrap.Modal.getOrCreateInstance(open).hide();
    };

    window.askConfirm = function askConfirm(message, options) {
        const settings = typeof options === 'string' ? { label: options } : (options || {});
        return new Promise((resolve) => {
            pendingForm = null;
            pendingResolve = resolve;
            if (confirmButton) {
                confirmButton.textContent = settings.label || confirmButton.getAttribute('data-default') || 'Continue';
                confirmButton.classList.toggle('is-danger', Boolean(settings.danger));
            }
            showConfirm(message || (confirmText && confirmText.getAttribute('data-empty')) || 'Please confirm');
        });
    };

    document.querySelectorAll('form[data-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (form.dataset.confirmed === '1') {
                return;
            }
            event.preventDefault();
            pendingResolve = null;
            pendingForm = form;
            showConfirm(form.dataset.confirm || (confirmText && confirmText.getAttribute('data-empty')) || 'Please confirm');
        });
    });

    confirmButton?.addEventListener('click', () => {
        returnModal = null;
        if (pendingForm) {
            const form = pendingForm;
            pendingForm = null;
            if (form.dataset.confirmed === '1') {
                return;
            }
            form.dataset.confirmed = '1';
            const submitted = new Event('submit', { bubbles: true, cancelable: true });
            if (form.dispatchEvent(submitted)) {
                form.submit();
            }
            return;
        }
        if (pendingResolve) {
            const resolve = pendingResolve;
            pendingResolve = null;
            bootstrap.Modal.getOrCreateInstance(confirmModal).hide();
            resolve(true);
        }
    });

    confirmModal?.addEventListener('hidden.bs.modal', () => {
        if (confirmButton) {
            confirmButton.textContent = confirmButton.getAttribute('data-default') || 'Continue';
            confirmButton.classList.remove('is-danger');
        }
        if (pendingResolve) {
            const resolve = pendingResolve;
            pendingResolve = null;
            resolve(false);
        }
        pendingForm = null;
        if (returnModal) {
            const back = returnModal;
            returnModal = null;
            bootstrap.Modal.getOrCreateInstance(back).show();
        }
    });

    document.querySelectorAll('form').forEach((form) => {
        form.addEventListener('submit', () => {
            const button = form.querySelector('[type="submit"]');
            if (!button) {
                return;
            }
            window.setTimeout(() => {
                button.disabled = true;
            }, 0);
        });
    });

    const filterCompany = (select) => {
        const companyId = select.value;
        document.querySelectorAll('[data-depends-on="company"]').forEach((child) => {
            let selectedStillVisible = false;
            Array.from(child.options).forEach((option) => {
                if (!option.value) {
                    option.hidden = false;
                    return;
                }
                const visible = !companyId || option.dataset.company === companyId;
                option.hidden = !visible;
                if (visible && option.selected) {
                    selectedStillVisible = true;
                }
            });
            if (!selectedStillVisible) {
                child.value = '';
            }
            if (window.jQuery && jQuery(child).data('select2')) {
                jQuery(child).trigger('change.select2');
            }
        });

        document.querySelectorAll('[data-company-panel]').forEach((panel) => {
            panel.hidden = panel.dataset.companyPanel !== companyId;
        });
    };

    document.querySelectorAll('[data-company-filter]').forEach((select) => {
        select.addEventListener('change', () => filterCompany(select));
        filterCompany(select);
    });

    const themeButtons = document.querySelectorAll('[data-theme-set]');
    const paintTheme = (theme) => {
        const next = theme === 'dark' ? 'dark' : 'light';
        document.documentElement.setAttribute('data-theme', next);
        localStorage.setItem('hrms-theme', next);
        const meta = document.querySelector('meta[name="theme-color"]');
        if (meta) {
            meta.setAttribute('content', next === 'dark' ? '#141216' : '#E10613');
        }
        themeButtons.forEach((button) => {
            button.classList.toggle('on', button.getAttribute('data-theme-set') === next);
        });
    };
    paintTheme(document.documentElement.getAttribute('data-theme') || 'light');
    themeButtons.forEach((button) => {
        button.addEventListener('click', () => paintTheme(button.getAttribute('data-theme-set')));
    });

    document.getElementById('mb')?.addEventListener('click', () => {
        const desktop = window.hrmsDesktopShell ? window.hrmsDesktopShell() : window.innerWidth > 900;
        document.body.classList.toggle(desktop ? 'col' : 'mo');
    });
    window.addEventListener('hrms:shell', () => {
        document.body.classList.remove('mo');
    });
    document.body.addEventListener('click', (event) => {
        if (event.target === document.body && document.body.classList.contains('mo')) {
            document.body.classList.remove('mo');
        }
    });

    document.querySelectorAll('.gh').forEach((button) => {
        button.addEventListener('click', () => button.classList.toggle('cl'));
    });

    document.querySelectorAll('[data-dd]').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.stopPropagation();
            const menu = document.getElementById(button.dataset.dd);
            document.querySelectorAll('.dw').forEach((item) => {
                if (item !== menu) {
                    item.classList.remove('open');
                }
            });
            menu?.classList.toggle('open');
        });
    });

    const search = document.getElementById('q');
    const results = document.getElementById('sres');
    search?.addEventListener('input', () => {
        const term = search.value.trim().toLowerCase();
        const pages = [...document.querySelectorAll('.nv .ni')];
        const matches = pages.filter((link) => ((link.dataset.page || '') + ' ' + (link.textContent || '')).toLowerCase().includes(term));
        const none = (window.__I18N && window.__I18N.none) || 'No results';
        results.innerHTML = term
            ? (matches.map((link) => `<a href="${link.getAttribute('href')}">${link.querySelector('.lb')?.textContent || ''}</a>`).join('') || `<div class="nt"><small>${none}</small></div>`)
            : '';
        search.closest('.dw')?.classList.toggle('open', term.length > 0);
    });

    document.addEventListener('click', (event) => {
        if (!event.target.closest('.dw')) {
            document.querySelectorAll('.dw').forEach((item) => item.classList.remove('open'));
        }
    });

    document.querySelectorAll('input[type="date"]').forEach((input) => {
        if (input.dataset.picked || input.closest('#empShift') || typeof flatpickr !== 'function') {
            return;
        }
        input.dataset.picked = '1';
        const modal = input.closest('.modal');
        const inline = input.dataset.inlineCalendar === '1';
        const locked = input.readOnly || input.hasAttribute('readonly');
        flatpickr(input, {
            dateFormat: 'Y-m-d',
            altInput: true,
            altFormat: 'd M Y',
            altInputClass: 'in form-control',
            allowInput: !locked,
            allowInvalidPreload: true,
            disableMobile: true,
            monthSelectorType: 'static',
            inline,
            static: inline,
            appendTo: modal || undefined,
            clickOpens: !locked,
            ignoreReadonly: !locked,
        });
    });
    if (window.bindShiftDates) {
        window.bindShiftDates(document.getElementById('empShift'));
    }

    if (window.HRMS && typeof window.HRMS.initTimePickers === 'function') {
        window.HRMS.initTimePickers(document);
    }
    if (window.HRMS && typeof window.HRMS.initSelect2 === 'function') {
        window.HRMS.initSelect2(document);
    }

    document.querySelectorAll('input[type="file"]').forEach((input) => {
        if (input.closest('.file') || input.hasAttribute('data-plain-file')) {
            return;
        }
        const wrap = document.createElement('label');
        wrap.className = 'file';
        const mark = document.createElement('i');
        mark.textContent = '+';
        const copy = document.createElement('span');
        const title = document.createElement('b');
        title.textContent = 'Choose a file';
        const hint = document.createElement('small');
        hint.textContent = 'or drop it here';
        copy.append(title, hint);
        input.parentNode.insertBefore(wrap, input);
        wrap.append(input, mark, copy);
        const show = () => {
            title.textContent = input.files?.[0]?.name || 'Choose a file';
            hint.textContent = input.files?.length ? 'Ready to upload' : 'or drop it here';
        };
        input.addEventListener('change', show);
        ['dragover', 'dragleave', 'drop'].forEach((name) => {
            wrap.addEventListener(name, (event) => {
                event.preventDefault();
                wrap.classList.toggle('over', name === 'dragover');
                if (name === 'drop' && event.dataTransfer?.files?.length) {
                    input.files = event.dataTransfer.files;
                    input.dispatchEvent(new Event('change'));
                }
            });
        });
    });

    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
    const badges = document.querySelectorAll('[data-notif-count]');
    const paintBadges = (count) => {
        badges.forEach((el) => {
            el.textContent = count > 99 ? '99+' : String(count);
            el.classList.toggle('show', count > 0);
        });
    };
    const refreshNotifications = async () => {
        if (!badges.length) {
            return;
        }
        try {
            const res = await fetch('/notifications/unread-count', { headers: { Accept: 'application/json' } });
            if (!res.ok) {
                return;
            }
            const data = await res.json();
            paintBadges(Number(data.count || 0));
            const latest = data.latest;
            if (latest && latest.id && latest.type && String(latest.type).indexOf('advance_') === 0) {
                const seen = sessionStorage.getItem('hrms-notice');
                if (seen !== latest.id) {
                    sessionStorage.setItem('hrms-notice', latest.id);
                    if (window.toast) {
                        window.toast((latest.title ? latest.title + '. ' : '') + (latest.body || ''), latest.type === 'advance_rejected' ? 'er' : 'wn', 7000);
                    }
                }
            }
        } catch (_) {}
    };
    if (badges.length) {
        refreshNotifications();
        window.setInterval(refreshNotifications, 45000);
    }
});

(function () {
    const phone = () => (window.hrmsPhoneUi ? window.hrmsPhoneUi() : window.matchMedia('(max-width: 700px)').matches);
    const loads = new WeakMap();

    function listNode(html, key) {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const safe = (window.CSS && CSS.escape) ? CSS.escape(key) : key.replace(/["\\]/g, '');
        return doc.querySelector('[data-live-list="' + safe + '"]');
    }

    function paintRange(pager, from) {
        if (!pager || !from) return;
        pager.dataset.from = from;
        const range = pager.querySelector('.el-range');
        const text = window.__I18N && window.__I18N.range;
        if (!range || !text || !pager.dataset.total || pager.dataset.total === '0') return;
        range.textContent = text
            .replace(':from', from)
            .replace(':to', pager.dataset.to || from)
            .replace(':total', pager.dataset.total);
    }

    function finish(host, url, append) {
        const clean = new URL(url, window.location.origin);
        clean.searchParams.delete('partial');
        if (!append && window.history && window.history.replaceState) {
            window.history.replaceState({}, '', clean.pathname + clean.search);
        }
        host.classList.remove('is-loading-more');
        host.dispatchEvent(new CustomEvent('hrms:list-updated', { bubbles: true }));
        window.requestAnimationFrame(scanLists);
    }

    function loadList(host, url, append) {
        if (!host || loads.get(host)) return;
        const key = host.getAttribute('data-live-list');
        if (!key) return;
        const target = new URL(url, window.location.origin);
        target.searchParams.set('partial', '1');
        loads.set(host, true);
        host.classList.add('is-loading-more');
        const from = host.querySelector('.pgn')?.dataset.from;
        $.ajax({
            url: target.toString(),
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).done(function (html) {
            const next = listNode(String(html), key);
            if (!next) return;
            if (!append) {
                const node = document.importNode(next, true);
                host.replaceWith(node);
                finish(node, target.toString(), false);
                return;
            }
            const boxes = host.querySelectorAll('[data-list-rows]');
            const incoming = next.querySelectorAll('[data-list-rows]');
            boxes.forEach(function (box, index) {
                const source = incoming[index];
                if (!source) return;
                Array.from(source.children).forEach(function (child) {
                    if (child.hasAttribute('data-list-empty')) return;
                    box.appendChild(document.importNode(child, true));
                });
            });
            host.dataset.page = next.dataset.page || host.dataset.page;
            host.dataset.last = next.dataset.last || host.dataset.last;
            const pager = host.querySelector('.pgn');
            const nextPager = next.querySelector('.pgn');
            if (pager && nextPager) {
                const node = document.importNode(nextPager, true);
                paintRange(node, from || node.dataset.from);
                pager.replaceWith(node);
            }
            finish(host, target.toString(), true);
        }).fail(function (xhr) {
            if (xhr.statusText === 'abort') return;
            host.classList.remove('is-loading-more');
            if (window.toast) window.toast((window.__I18N && window.__I18N.pageFail) || 'Could not load the next page.', 'er');
        }).always(function () {
            loads.delete(host);
        });
    }

    function rememberPageSize(value) {
        document.querySelectorAll('form').forEach(function (form) {
            const method = (form.getAttribute('method') || 'get').toLowerCase();
            if (method !== 'get') return;
            let field = form.querySelector('input[type="hidden"][name="per_page"]');
            if (!field) {
                field = document.createElement('input');
                field.type = 'hidden';
                field.name = 'per_page';
                form.appendChild(field);
            }
            field.value = value;
        });
    }

    document.addEventListener('change', function (event) {
        const select = event.target.closest('[data-page-size]');
        if (!select) return;
        const host = select.closest('[data-live-list]');
        if (!host) return;
        rememberPageSize(select.value);
        const url = new URL(window.location.href);
        url.searchParams.set('per_page', select.value);
        url.searchParams.delete('page');
        loadList(host, url.toString(), false);
    });

    document.addEventListener('click', function (event) {
        const link = event.target.closest('[data-live-list] .pgn a');
        if (!link) return;
        const host = link.closest('[data-live-list]');
        if (!host) return;
        event.preventDefault();
        event.stopPropagation();
        loadList(host, link.href, false);
    }, true);

    function scanLists() {
        if (!phone()) return;
        document.querySelectorAll('[data-live-list]').forEach(function (host) {
            if (loads.get(host)) return;
            const page = Number(host.dataset.page || 1);
            const last = Number(host.dataset.last || 1);
            if (page >= last) return;
            if (host.getBoundingClientRect().bottom > window.innerHeight + 480) return;
            const next = host.querySelector('.pgn a[rel="next"]');
            if (!next) return;
            loadList(host, next.href, true);
        });
    }

    window.addEventListener('scroll', scanLists, { passive: true });
    window.addEventListener('resize', scanLists);
    window.requestAnimationFrame(scanLists);
})();

(function () {
    async function copyText(value) {
        const text = String(value || '');
        if (!text) return false;
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(text);
                return true;
            }
        } catch (_) {}
        const area = document.createElement('textarea');
        area.value = text;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.left = '-9999px';
        document.body.appendChild(area);
        area.select();
        let ok = false;
        try { ok = document.execCommand('copy'); } catch (_) {}
        area.remove();
        return ok;
    }

    document.addEventListener('click', (event) => {
        const btn = event.target.closest('[data-copy]');
        if (!btn) return;
        event.preventDefault();
        event.stopPropagation();
        copyText(btn.getAttribute('data-copy')).then((ok) => {
            if (!ok) return;
            btn.classList.add('is-copied');
            const label = btn.querySelector('.copy-btn-text');
            const original = label ? label.textContent : '';
            if (label && /copy/i.test(original)) {
                label.textContent = 'Copied';
            }
            if (window.toast) {
                window.toast(btn.getAttribute('data-copy-toast') || 'Copied', 'ok', 2000);
            }
            setTimeout(() => {
                if (label) label.textContent = original;
                btn.classList.remove('is-copied');
            }, 1400);
        });
    });

    document.querySelectorAll('[data-toggle-password]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const input = document.querySelector(btn.dataset.togglePassword);
            if (!input) return;
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.textContent = show ? 'Hide' : 'Show';
        });
    });
})();

(function ($) {
    if (!$) return;
    const host = $('#navEmployeesTree');
    const toggle = $('#navEmpTreeToggle');
    if (!host.length || !toggle.length) return;

    const url = host.data('url');
    let loaded = false;
    let loading = false;
    let groups = {};
    let canSeeBlocked = false;
    let totalEmployees = 0;
    const opened = new Set();
    const labels = {
        all: String(host.attr('data-all-label') || 'All Employees'),
        active: String(host.attr('data-active-label') || 'Active'),
        inactive: String(host.attr('data-inactive-label') || 'Inactive'),
        loading: String(host.attr('data-loading-label') || 'Loading…')
    };

    function esc(text) {
        return $('<div>').text(text == null ? '' : String(text)).html();
    }

    function chevron(key, open) {
        return '<button type="button" class="nv-role-btn" data-tree-toggle="' + esc(key) + '" aria-expanded="' + (open ? 'true' : 'false') + '"><svg width="10" height="10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M6 9l6 6 6-6"/></svg></button>';
    }

    function leafLink(item, blocked, active) {
        return '<a class="nv-dept-link' + (active ? ' on' : '') + '" href="' + esc(item.url) + '" data-blocked="' + esc(blocked) + '" data-dept-id="' + esc(item.department_id || '') + '" data-role-id="' + esc(item.role_id || '') + '">'
            + '<span class="nv-node-label" title="' + esc(item.department_name || item.role_name || '') + '">' + esc(item.department_name || item.role_name || '') + '</span>'
            + '<em class="nv-node-cnt">' + esc(item.count) + '</em>'
            + '</a>';
    }

    function branch(key, label, count, href, blocked, roleId, deptId, active, childrenHtml) {
        const open = opened.has(key);
        const hasKids = childrenHtml !== '';
        return '<div class="nv-role-group' + (open ? ' is-open' : '') + '">'
            + '<div class="nv-role-row">'
            + (hasKids ? chevron(key, open) : '<span class="nv-role-spacer"></span>')
            + '<a class="nv-role-link' + (active ? ' on' : '') + '" href="' + esc(href) + '" data-blocked="' + esc(blocked) + '" data-role-id="' + esc(roleId) + '" data-dept-id="' + esc(deptId) + '">'
            + '<span class="nv-node-label" title="' + esc(label) + '">' + esc(label) + '</span>'
            + '<em class="nv-node-cnt">' + esc(count) + '</em>'
            + '</a></div>'
            + (hasKids ? '<div class="nv-depts"' + (open ? '' : ' hidden') + '>' + childrenHtml + '</div>' : '')
            + '</div>';
    }

    function renderTree(activeRole, activeDept, activeBlocked) {
        const curRole = String(activeRole ?? (host.attr('data-active-role') || ''));
        const curDept = String(activeDept ?? (host.attr('data-active-dept') || ''));
        const curBlocked = String(activeBlocked ?? (host.attr('data-active-blocked') || ''));
        const onEmployees = String(host.attr('data-on-employees')) === '1';

        if (!Object.keys(groups).length && totalEmployees <= 0) {
            host.empty().prop('hidden', true);
            toggle.addClass('is-empty');
            return;
        }
        toggle.removeClass('is-empty');

        const statusKeys = canSeeBlocked ? ['active', 'inactive', 'all'] : ['active', 'all'];
        const html = statusKeys.map((key) => {
            const group = groups[key] || { total: 0, url: host.attr('data-all-url') || '/employees', departments: [], roles: [], blocked: key === 'active' ? '0' : (key === 'inactive' ? '1' : '') };
            const blocked = group.blocked == null ? '' : String(group.blocked);
            const statusOpenKey = 'status:' + key;
            const statusActive = onEmployees && curBlocked === blocked && !curRole && !curDept;
            const body = (group.departments || []).map((dept) => {
                const did = String(dept.department_id);
                const deptKey = key + ':dept:' + did;
                const rolesHtml = (dept.roles || []).map((role) => leafLink({
                    url: role.url,
                    role_id: role.role_id,
                    department_id: did,
                    role_name: role.role_name,
                    count: role.count
                }, blocked, onEmployees && curBlocked === blocked && curDept === did && curRole === String(role.role_id))).join('');
                return branch(deptKey, dept.department_name, dept.total, dept.url, blocked, '', did, onEmployees && curBlocked === blocked && curDept === did && !curRole, rolesHtml);
            }).join('');
            return '<div class="nv-status nv-status-' + key + '">'
                + branch(statusOpenKey, labels[key], group.total, group.url, blocked, '', '', statusActive, body)
                + '</div>';
        }).join('');

        host.html(html);
    }

    function loadTree(openAfter) {
        if (loading || !url) return;
        loading = true;
        if (!loaded) {
            host.html('<div class="nv-tree-loading">' + esc(labels.loading) + '</div>').prop('hidden', false);
        }
        $.getJSON(url).done((res) => {
            groups = res && res.groups ? res.groups : {};
            canSeeBlocked = !!(res && res.can_see_blocked);
            totalEmployees = Number((res && res.total_employees) || 0);
            loaded = true;
            if (!Object.keys(groups).length && totalEmployees <= 0) {
                host.empty().prop('hidden', true);
                toggle.attr('aria-expanded', 'false');
                return;
            }
            renderTree();
            if (openAfter) {
                host.prop('hidden', false);
                toggle.attr('aria-expanded', 'true');
            }
        }).fail(() => {
            if (!loaded) host.prop('hidden', true);
        }).always(() => {
            loading = false;
        });
    }

    function setTreeOpen(open) {
        toggle.attr('aria-expanded', open ? 'true' : 'false');
        if (!open) {
            host.prop('hidden', true);
            return;
        }
        if (loaded) {
            if (Object.keys(groups).length || totalEmployees > 0) host.prop('hidden', false);
            return;
        }
        loadTree(true);
    }

    toggle.on('click', (event) => {
        event.preventDefault();
        event.stopPropagation();
        const isOpen = toggle.attr('aria-expanded') === 'true' && !host.prop('hidden');
        setTreeOpen(!isOpen);
    });

    host.on('click', '[data-tree-toggle]', function (event) {
        event.preventDefault();
        event.stopPropagation();
        const key = String($(this).attr('data-tree-toggle') || '');
        const group = $(this).closest('.nv-role-group');
        const list = group.children('.nv-depts');
        const nextOpen = list.prop('hidden');
        list.prop('hidden', !nextOpen);
        group.toggleClass('is-open', nextOpen);
        $(this).attr('aria-expanded', nextOpen ? 'true' : 'false');
        if (nextOpen) opened.add(key);
        else opened.delete(key);
    });

    host.on('click', 'a.nv-role-link, a.nv-dept-link', function (event) {
        if (typeof window.__hrmsApplyEmployeeTreeFilter !== 'function') {
            return;
        }
        event.preventDefault();
        const rid = String($(this).attr('data-role-id') || '');
        const did = String($(this).attr('data-dept-id') || '');
        const blocked = String($(this).attr('data-blocked') || '');
        host.attr('data-active-role', rid).attr('data-active-dept', did).attr('data-active-blocked', blocked);
        renderTree(rid, did, blocked);
        window.__hrmsApplyEmployeeTreeFilter(rid, did, blocked);
    });

    window.__hrmsSyncSidebarEmployeeTree = function (roleId, deptId, blocked) {
        const rid = String(roleId || '');
        const did = String(deptId || '');
        const flag = String(blocked || '');
        host.attr('data-active-role', rid).attr('data-active-dept', did).attr('data-active-blocked', flag);
        if (loaded) renderTree(rid, did, flag);
    };

    window.__hrmsReloadSidebarEmployeeTree = function () {
        if (loaded) {
            loadTree(false);
        }
    };
})(window.jQuery);

// Kotak payout accounts may leave IFSC blank. Mirrors BankName::isKotak.
(function ($) {
    if (!$) return;
    function isKotak(name) {
        const compact = String(name || '').replace(/[^A-Za-z]+/g, '').toUpperCase();
        return compact.indexOf('KOTAK') === 0 || compact === 'KKBK' || compact === 'KKBKBANK';
    }
    function sync(input) {
        const form = input.form;
        const bank = form ? form.querySelector('[name="bank_name"]') : null;
        if (!bank) return;
        const required = !isKotak(bank.value);
        input.required = required;
        const star = $(input).closest('div').find('label .text-danger');
        star.toggle(required);
    }
    $(function () {
        $('[data-ifsc-kotak-optional]').each(function () { sync(this); });
    });
    $(document).on('input change', 'form [name="bank_name"]', function () {
        $(this.form).find('[data-ifsc-kotak-optional]').each(function () { sync(this); });
    });
    $(document).on('shown.bs.modal', function (event) {
        $(event.target).find('[data-ifsc-kotak-optional]').each(function () { sync(this); });
    });
})(window.jQuery);
