@extends('layouts.app')
@section('title', __('Audit logs'))
@section('content')
<div class="au-page">
    <div class="ph">
        <div><h1>{{ __('Audit logs') }}</h1><p>{{ __('Page visits, account activity and record changes') }}</p></div>
        <span class="au-zone"><x-i name="clock" :size="14"/> {{ config('app.timezone') }}</span>
    </div>
    <form class="card au-filters" id="auFilters" action="{{ route('audit-logs.index') }}" method="get">
        <label class="au-search"><span>Search</span><input class="in" type="search" name="q" maxlength="100" value="{{ request('q') }}" placeholder="Name, ID, page, record or IP"></label>
        <label><span>From</span><input class="in" type="date" data-native name="from" value="{{ $from }}" required></label>
        <label><span>To</span><input class="in" type="date" data-native name="to" value="{{ $to }}" required></label>
        <div class="au-person"><label for="auEmployee">Employee</label>
            <select id="auEmployee" name="employee" data-native class="in">
                <option value=""></option>
                @if($selected)<option selected value="{{ $selected->id }}">{{ $selected->employee_code }} · {{ $selected->full_name }}</option>@endif
            </select>
        </div>
        <label><span>Employee activity</span>
            <select name="role" class="in" data-native>
                @foreach(['any' => 'By or about', 'actor' => 'Performed by', 'subject' => 'Affected employee'] as $key => $title)
                    <option value="{{ $key }}" @selected(request('role') === $key)>{{ $title }}</option>
                @endforeach
            </select>
        </label>
        <label><span>Page</span><select name="area" class="in" data-native>
            <option value="">All pages</option>
            @foreach($areas as $area)<option value="{{ $area }}" @selected(request('area') === $area)>{{ Str::headline($area) }}</option>@endforeach
        </select></label>
        <label><span>Activity</span><select name="event" class="in" data-native>
            <option value="">All activities</option>
            @foreach($events as $key => $name)<option value="{{ $key }}" @selected(request('event') === $key)>{{ $name }}</option>@endforeach
        </select></label>
        <div class="au-buttons">
            <button type="submit" class="btn pr"><x-i name="search" :size="15"/>Apply filters</button>
            <a class="btn" id="auReset" href="{{ route('audit-logs.index') }}" title="Reset to today" aria-label="Reset to today"><x-i name="reset" /></a>
        </div>
    </form>
    <p id="auError" role="alert" hidden></p>
    <section class="card au-results" id="auResults" aria-live="polite">@include('admin.audit._list')</section>
</div>
@endsection
@push('styles')
@include('admin.audit._styles')
@endpush
@push('scripts')
<script>
(function ($) {
    const form = document.getElementById('auFilters');
    const results = document.getElementById('auResults');
    const error = document.getElementById('auError');
    const employee = $('#auEmployee');
    employee.select2({
        width: '100%', placeholder: 'All employees', allowClear: true, maximumInputLength: 80,
        ajax: {
            url: form.action, dataType: 'json', delay: 250,
            data: p => ({lookup: 1, term: p.term || '', page: p.page || 1})
        }
    });
    let pending, timer;
    function load(url) {
        clearTimeout(timer);
        if (pending) pending.abort();
        const source = new URL(url, location.href);
        source.searchParams.set('partial', '1');
        results.setAttribute('aria-busy', 'true');
        error.hidden = true;
        pending = $.ajax({url: source.href, headers: {Accept:'application/json'}})
            .done(html => {
                if (typeof html !== 'string' || !html.includes('data-audit-list')) {
                    error.textContent = 'Could not load activity. Refresh the page to continue.';
                    error.hidden = false;
                    return;
                }
                results.innerHTML = html;
                history.replaceState(null, '', url);
                const dates = results.querySelector('[data-audit-list]').dataset;
                for (const key of ['from','to']) {
                    const field = form.elements[key];
                    if (field._flatpickr) field._flatpickr.setDate(dates[key], false);
                    else field.value = dates[key];
                }
            }).fail((xhr,status) => {
                if (status === 'abort') return;
                error.textContent = xhr.responseJSON?.message || 'Could not load activity. Try again.';
                error.hidden = false;
            }).always(() => {
                pending = null;
                results.removeAttribute('aria-busy');
                form.querySelector('button').disabled = false;
            });
    }
    function apply() {
        if (!form.reportValidity()) return;
        const url = new URL(form.action);
        for (const [key,value] of new FormData(form)) {
            if (value && !(key === 'role' && value === 'any')) url.searchParams.set(key, value);
        }
        url.searchParams.set('per_page', results.querySelector('[data-audit-size]').value);
        load(url.href);
    }
    form.addEventListener('submit', e => { e.preventDefault(); e.stopImmediatePropagation(); apply(); }, true);
    form.elements.q.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(apply, 400); });
    document.getElementById('auReset').addEventListener('click', e => {
        e.preventDefault();
        form.elements.q.value = '';
        employee.val(null).trigger('change');
        for (const key of ['area','event','role']) form.elements[key].selectedIndex = 0;
        load(form.action);
    });
    results.addEventListener('change', e => { if (e.target.matches('[data-audit-size]')) apply(); });
    results.addEventListener('click', e => {
        const link = e.target.closest('.el-pager a');
        if (!link || e.ctrlKey || e.metaKey) return;
        e.preventDefault();
        load(link.href);
        results.scrollIntoView({block:'start'});
    });
})(jQuery);
</script>
@endpush
