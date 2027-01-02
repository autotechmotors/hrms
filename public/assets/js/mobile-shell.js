(() => {
    const root = document.documentElement;
    const main = document.querySelector('main.pg');
    const panel = document.getElementById('mobileLoading');
    const indicator = document.getElementById('mobileRefresh');
    if (!main || !panel || !indicator) return;

    const mobile = () => root.dataset.shell !== 'land' && matchMedia('(max-width: 700px)').matches;
    const tabs = [...document.querySelectorAll('.tabbar a')];
    const home = panel.dataset.home.replace(/\/$/, '');
    const header = document.querySelector('.mn > .tb');
    const preview = panel.querySelector('.ms-preview');
    const bar = '<i></i>';
    const lines = '<div class="ms-lines"><i></i><i></i></div>';
    const person = '<div class="ms-row"><i class="ms-avatar"></i>' + lines + '<i></i></div>';
    const filters = '<div class="ms-filters"><i></i><i></i></div>';
    const metrics = '<div class="ms-metrics">' + ('<section>' + lines + '</section>').repeat(4) + '</div>';
    const card = content => '<section>' + content + '</section>';
    const fields = '<div class="ms-fields">' + bar.repeat(4) + '</div>';

    function shape(path) {
        if (!path || path === '/') {
            return filters + metrics + card(lines + '<div class="ms-chart">' + bar.repeat(7) + '</div>') + card(lines + fields);
        }
        if (path === '/more') return lines + card(person) + card(person.repeat(3)) + card(person) + card(person.repeat(3));
        if (path === '/profile' || /\/(edit|create|settings)$/.test(path)) {
            return card(person) + card(lines + fields).repeat(3);
        }
        if (path === '/employees') return filters + card(person + '<div class="ms-tags"><i></i><i></i><i></i></div>' + lines).repeat(5);
        if (path === '/gate-passes') return lines + card(filters + filters) + card(person + filters + lines).repeat(4);
        if (path === '/attendance') return filters + metrics + filters + card(person + filters).repeat(5);
        if (path === '/settings') return lines + card(filters + fields).repeat(3);
        if (path === '/salary-sheets') return lines + card(fields) + filters + card(person + fields).repeat(3);
        return lines + filters + card(person.repeat(8));
    }

    let timeout;
    let start;
    let refreshing = false;
    const position = () => root.style.setProperty('--ms-top', Math.ceil(header.getBoundingClientRect().bottom + 8) + 'px');

    function reset() {
        clearTimeout(timeout);
        cancelPull();
        refreshing = false;
        panel.hidden = indicator.hidden = true;
        indicator.className = '';
        root.classList.remove('ms-loading');
        main.removeAttribute('aria-busy');
        tabs.forEach(tab => tab.classList.remove('ms-target'));
    }

    function show(url) {
        if (!mobile() || url.origin !== location.origin || /\.(pdf|csv|xlsx?|zip|png|jpe?g)$/i.test(url.pathname)
            || /(?:^|[/-])(export|download|excel|pdf|template|print|photo)(?:\/|$)/i.test(url.pathname)) return;
        const path = url.pathname.slice(home.length).replace(/\/$/, '');
        position();
        preview.innerHTML = shape(path);
        panel.hidden = false;
        main.setAttribute('aria-busy', 'true');
        root.classList.add('ms-loading');
        tabs.forEach(tab => tab.classList.toggle('ms-target', tab.pathname === url.pathname));
        clearTimeout(timeout);
        timeout = setTimeout(reset, 15000);
    }

    // Observe real document navigations. AJAX filters and history.replaceState stay in place.
    if (window.navigation) {
        navigation.addEventListener('navigate', event => {
            if (event.destination.sameDocument || event.hashChange || event.downloadRequest != null || event.formData) return;
            show(new URL(event.destination.url));
            event.signal.addEventListener('abort', reset, { once: true });
        });
        navigation.addEventListener('navigateerror', reset);
    } else {
        window.addEventListener('click', event => {
            const link = event.target.closest('a[href]');
            if (!link || event.button || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
                || link.hasAttribute('download') || (link.target && link.target !== '_self')) return;
            if (event.defaultPrevented) {
                if (link.hasAttribute('data-back') && document.referrer) show(new URL(document.referrer));
                return;
            }
            if (link.hash && link.pathname === location.pathname && link.search === location.search) return;
            show(new URL(link.href));
        });
    }
    window.addEventListener('pageshow', reset);
    window.addEventListener('pagehide', reset);
    window.addEventListener('resize', () => {
        if (!mobile()) reset();
        else if (!panel.hidden || !indicator.hidden) position();
    });

    // A drag belongs to the page only when it starts at the top, outside scrollable controls.
    const threshold = 86;
    // Leave edited form fields in place until the user saves or discards them.
    function hasEdits() {
        return [...main.querySelectorAll('form[method="post" i] :is(input, textarea, select)')].some(field => {
            if (field.disabled || field.type === 'hidden') return false;
            if (field.type === 'checkbox' || field.type === 'radio') return field.checked !== field.defaultChecked;
            if (field.tagName === 'SELECT') {
                const initial = [...field.options].filter(option => option.defaultSelected);
                return initial.length || field.multiple
                    ? [...field.options].some(option => option.selected !== option.defaultSelected)
                    : field.selectedIndex > 0;
            }
            return field.value !== field.defaultValue;
        });
    }

    function canPull(target) {
        if (!mobile() || window.scrollY > 0 || !panel.hidden || refreshing || document.body.classList.contains('mo')) return false;
        if (document.querySelector('.modal.show,.offcanvas.show,.el-sheet.open,.select2-container--open,.flatpickr-calendar.open,[role="dialog"][open]')) return false;
        if (target.closest('input,select,textarea,button,[contenteditable],.tabbar,.sb,.dropdown-menu,.select2-container')) return false;
        for (let node = target; node && node !== document.body; node = node.parentElement) {
            if (node.scrollHeight > node.clientHeight && /auto|scroll/.test(getComputedStyle(node).overflowY)) return false;
        }
        return !hasEdits();
    }

    function cancelPull() {
        document.removeEventListener('touchmove', trackPull);
        start = null;
        if (!refreshing) indicator.hidden = true;
    }

    document.addEventListener('touchstart', event => {
        cancelPull();
        if (event.touches.length !== 1 || !canPull(event.target)) return;
        const point = event.touches[0];
        start = { x: point.clientX, y: point.clientY, ready: false };
        document.addEventListener('touchmove', trackPull, { passive: false });
    }, { passive: true });

    function trackPull(event) {
        if (!start) return;
        const dy = event.touches[0].clientY - start.y;
        const dx = Math.abs(event.touches[0].clientX - start.x);
        if (Math.abs(dy) < 7 && dx < 7 && indicator.hidden) return;
        if (event.touches.length !== 1 || dy <= dx || window.scrollY > 0 || !event.cancelable) return cancelPull();
        event.preventDefault();
        if (indicator.hidden) position();
        start.ready = dy >= threshold;
        indicator.hidden = false;
        indicator.classList.toggle('ms-ready', start.ready);
        indicator.style.setProperty('--pull', Math.min(dy / threshold, 1));
    }

    document.addEventListener('touchcancel', cancelPull, { passive: true });
    document.addEventListener('touchend', () => {
        if (!start?.ready || window.scrollY > 0 || !mobile()) return cancelPull();
        refreshing = true;
        cancelPull();
        indicator.classList.add('ms-spin');
        show(new URL(location.href));
        if (panel.hidden) return reset();
        location.reload();
    }, { passive: true });
    root.classList.add('ms-enabled');
})();
