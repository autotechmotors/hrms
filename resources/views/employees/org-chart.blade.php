@extends('layouts.app')
@section('title', __('Org Chart'))
@section('content')
    <div class="ph">
        <div>
            <h1>{{ __('Organization Chart') }} <span class="oc-count" id="ocCount">{{ $total }}</span></h1>
            <p>{{ __('Reporting tree for people in your scope') }}</p>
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
    var req = null;
    var scale = 1;
    var min = 0.55;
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

    function resetView() {
        scale = 1;
        pan.x = 0;
        pan.y = 0;
        applyTransform();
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
            if (e.target.closest('a,button')) return;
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
            resetView();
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
            e.preventDefault();
            loadChart();
        });
        filters.addEventListener('submit', function (e) {
            e.preventDefault();
            loadChart();
        });
    }
    bindZoom();
})();
</script>
@endpush
