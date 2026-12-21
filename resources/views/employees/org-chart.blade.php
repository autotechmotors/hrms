@extends('layouts.app')
@section('title', __('Org Chart'))
@section('content')
    <div class="ph">
        <div>
            <h1>{{ __('Organization Chart') }} <span class="oc-count" id="ocCount">{{ $total }}</span></h1>
            <p>{{ __('Reporting diagram for people in your scope') }}</p>
        </div>
        <div class="ac">
            @if($canCreate)
                <a class="btn pr" href="{{ route('employees.create') }}"><x-i name="plus" :size="14" />{{ __('Add employee') }}</a>
            @endif
        </div>
    </div>

    <section class="card oc-shell" id="orgChart" data-url="{{ route('employees.org-chart') }}">
        <form class="tbar oc-bar" id="ocFilters" method="get" action="{{ route('employees.org-chart') }}" data-ajax-filter>
            <select class="in" name="department_id" id="ocDepartment" data-filter form="ocFilters">
                <option value="">{{ __('All departments') }}</option>
                @foreach($departments as $department)
                    <option value="{{ $department->id }}" @selected((int) $departmentId === (int) $department->id)>{{ $department->name }}</option>
                @endforeach
            </select>
            <label class="oc-search">
                <span>{{ __('Find a person') }}</span>
                <input class="in" type="search" id="ocFind" placeholder="{{ __('Name or employee ID') }}" autocomplete="off">
            </label>
            <div class="oc-tools">
                <button class="btn sm" type="button" id="ocExpand">{{ __('Expand teams') }}</button>
                <button class="btn sm" type="button" id="ocCollapse">{{ __('Collapse teams') }}</button>
            </div>
        </form>
        <div class="oc-body" id="ocBody">
            @include('employees.partials.org-chart-canvas', ['roots' => $roots, 'total' => $total])
        </div>
    </section>
@endsection

@push('scripts')
<script>
(function () {
    var shell = document.getElementById('orgChart');
    var body = document.getElementById('ocBody');
    var count = document.getElementById('ocCount');
    var filters = document.getElementById('ocFilters');
    var find = document.getElementById('ocFind');
    var req = null;
    var scale = 1;
    var min = 0.35;
    var max = 1.45;
    var step = 0.12;
    var pan = { x: 0, y: 0, dragging: false, sx: 0, sy: 0, ox: 0, oy: 0 };

    function world() { return document.getElementById('ocWorld'); }
    function stage() { return document.getElementById('ocStage'); }

    function applyTransform() {
        var el = world();
        if (!el) return;
        el.style.transform = 'translate(' + pan.x + 'px,' + pan.y + 'px) scale(' + scale + ')';
    }

    function centerRoot() {
        var st = stage();
        var root = document.querySelector('.oc-forest > .oc-node > .oc-card-wrap');
        if (!st || !root) return;
        var stageBox = st.getBoundingClientRect();
        var rootBox = root.getBoundingClientRect();
        pan.x += (stageBox.left + stageBox.width / 2) - (rootBox.left + rootBox.width / 2);
        pan.y += (stageBox.top + 28) - rootBox.top;
        applyTransform();
        st.scrollLeft = 0;
        st.scrollTop = 0;
    }

    function resetView() {
        scale = 1;
        pan.x = 0;
        pan.y = 0;
        applyTransform();
        centerRoot();
    }

    function fitView() {
        var st = stage();
        var el = world();
        if (!st || !el) return;
        scale = 1;
        pan.x = 0;
        pan.y = 0;
        applyTransform();
        var width = el.scrollWidth || el.offsetWidth;
        var avail = Math.max(320, st.clientWidth - 48);
        scale = Math.max(0.62, Math.min(1, avail / Math.max(width, 1)));
        applyTransform();
        centerRoot();
    }

    function setOpen(node, open) {
        if (!node) return;
        node.setAttribute('data-open', open ? '1' : '0');
        var down = node.querySelector(':scope > .oc-down');
        var fold = node.querySelector(':scope > .oc-card-wrap .oc-fold');
        if (down) down.hidden = !open;
        if (fold) {
            fold.setAttribute('aria-expanded', open ? 'true' : 'false');
            fold.querySelector('span').textContent = open ? '−' : '+';
        }
    }

    function setTeam(team, open) {
        if (!team) return;
        team.setAttribute('data-open', open ? '1' : '0');
        var grid = team.querySelector('.oc-team-grid');
        if (grid) grid.hidden = !open;
    }

    function bindZoom() {
        var canvas = document.getElementById('ocCanvas');
        if (!canvas) return;
        canvas.querySelectorAll('[data-oc-zoom]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var act = btn.getAttribute('data-oc-zoom');
                if (act === 'in') scale = Math.min(max, scale + step);
                if (act === 'out') scale = Math.max(min, scale - step);
                if (act === 'reset') { resetView(); return; }
                if (act === 'fit') { fitView(); return; }
                applyTransform();
            });
        });
        var st = stage();
        if (!st) return;
        st.addEventListener('wheel', function (e) {
            if (!e.ctrlKey && Math.abs(e.deltaY) < 40) return;
            e.preventDefault();
            scale = e.deltaY < 0 ? Math.min(max, scale + step) : Math.max(min, scale - step);
            applyTransform();
        }, { passive: false });
        st.addEventListener('pointerdown', function (e) {
            if (e.target.closest('a,button,input')) return;
            pan.dragging = true;
            pan.sx = e.clientX;
            pan.sy = e.clientY;
            pan.ox = pan.x;
            pan.oy = pan.y;
            st.setPointerCapture(e.pointerId);
            st.classList.add('is-panning');
        });
        st.addEventListener('pointermove', function (e) {
            if (!pan.dragging) return;
            pan.x = pan.ox + (e.clientX - pan.sx);
            pan.y = pan.oy + (e.clientY - pan.sy);
            applyTransform();
        });
        st.addEventListener('pointerup', function () {
            pan.dragging = false;
            st.classList.remove('is-panning');
        });
        st.addEventListener('pointercancel', function () {
            pan.dragging = false;
            st.classList.remove('is-panning');
        });
        resetView();
    }

    function reveal(card) {
        var node = card.closest('.oc-node');
        while (node) {
            setOpen(node, true);
            node = node.parentElement ? node.parentElement.closest('.oc-node') : null;
        }
        var team = card.closest('.oc-team');
        if (team) setTeam(team, true);
        card.classList.add('is-hit');
        var st = stage();
        if (!st) return;
        var stageBox = st.getBoundingClientRect();
        var cardBox = card.getBoundingClientRect();
        pan.x += (stageBox.left + stageBox.width / 2) - (cardBox.left + cardBox.width / 2);
        pan.y += (stageBox.top + stageBox.height / 2) - (cardBox.top + cardBox.height / 2);
        applyTransform();
    }

    function searchPeople() {
        var q = (find && find.value ? find.value : '').trim().toLowerCase();
        document.querySelectorAll('.oc-card.is-hit').forEach(function (card) { card.classList.remove('is-hit'); });
        if (q.length < 2) return;
        var hit = null;
        document.querySelectorAll('.oc-card').forEach(function (card) {
            var hay = ((card.getAttribute('data-name') || '') + ' ' + (card.getAttribute('data-code') || '')).toLowerCase();
            if (!hit && hay.indexOf(q) !== -1) hit = card;
        });
        if (hit) reveal(hit);
        else if (window.toast) window.toast(@json(__('No person matches that search.')), 'er');
    }

    function loadChart() {
        if (!shell || !body || !window.jQuery) return;
        var url = shell.getAttribute('data-url');
        var data = window.jQuery(filters).serialize();
        if (req && req.abort) req.abort();
        body.classList.add('is-loading');
        req = window.jQuery.ajax({
            url: url,
            data: data + (data ? '&' : '') + 'partial=1',
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        }).done(function (html) {
            body.innerHTML = html;
            var canvas = document.getElementById('ocCanvas');
            if (count && canvas) count.textContent = canvas.getAttribute('data-total') || '0';
            bindZoom();
            if (window.history && window.history.replaceState) {
                var next = url + (data ? ('?' + data) : '');
                window.history.replaceState({}, '', next);
            }
        }).fail(function (xhr) {
            if (xhr.statusText === 'abort') return;
            if (window.toast) window.toast(@json(__('Could not refresh the chart.')), 'error');
        }).always(function () {
            body.classList.remove('is-loading');
        });
    }

    if (filters) {
        filters.addEventListener('change', function (e) {
            if (e.target && e.target.id === 'ocFind') return;
            e.preventDefault();
            loadChart();
        });
        filters.addEventListener('submit', function (e) {
            e.preventDefault();
            loadChart();
        });
        if (window.jQuery) {
            window.jQuery(filters).on('change', '#ocDepartment', function () {
                loadChart();
            });
        }
    }
    if (find) {
        find.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                searchPeople();
            }
        });
    }
    document.getElementById('ocExpand')?.addEventListener('click', function () {
        document.querySelectorAll('.oc-node').forEach(function (node) { setOpen(node, true); });
        document.querySelectorAll('.oc-team').forEach(function (team) { setTeam(team, true); });
        fitView();
    });
    document.getElementById('ocCollapse')?.addEventListener('click', function () {
        document.querySelectorAll('.oc-node').forEach(function (node) {
            var depth = Number(node.getAttribute('data-depth') || 0);
            setOpen(node, depth < 3);
        });
        document.querySelectorAll('.oc-team').forEach(function (team) { setTeam(team, false); });
        fitView();
    });
    document.addEventListener('click', function (e) {
        var fold = e.target.closest('[data-oc-fold]');
        if (fold) {
            var node = fold.closest('.oc-node');
            setOpen(node, node.getAttribute('data-open') !== '1');
            return;
        }
        var teamBtn = e.target.closest('[data-oc-team]');
        if (teamBtn) {
            var team = teamBtn.closest('.oc-team');
            setTeam(team, team.getAttribute('data-open') !== '1');
        }
    });
    bindZoom();
})();
</script>
@endpush
