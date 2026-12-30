@php
    $editing = isset($gatePass) && $gatePass;
    $workType = old('work_type', $editing ? $gatePass->work_type : 'personal');
    $leaveType = old('leave_type', $editing && $gatePass->isEarlyLeave() ? 'early_leave' : 'return');
    $employeeId = (string) old('employee_id', $editing ? $gatePass->employee_id : $selfEmployee?->id);
    $dateValue = old('date', $editing ? $gatePass->date->toDateString() : now()->toDateString());
    $outValue = old('out_time', $editing ? substr((string) $gatePass->out_time, 0, 5) : now()->format('H:i'));
    $reasonValue = old('reason', $editing ? $gatePass->reason : '');
    $durationValue = (string) old('duration_time', $defaultDuration);
    [$durationHours, $durationMinutes] = array_pad(explode(':', $durationValue), 2, '0');
    if (old('duration_hours') !== null) {
        $durationHours = old('duration_hours');
    }
    if (old('duration_minutes') !== null && ! $editing) {
        $durationMinutes = old('duration_minutes');
    } elseif ($editing && old('duration_hours') === null && old('duration_minutes') === null && old('duration_time') === null) {
        $durationHours = intdiv((int) $gatePass->duration_minutes, 60);
        $durationMinutes = ((int) $gatePass->duration_minutes) % 60;
    }
@endphp
@extends('layouts.app')
@section('title', $editing ? __('Edit Gate Pass') : __('New Gate Pass'))
@section('content')
    <div class="ph">
        <div>
            <x-back :href="$editing ? route('gate-passes.show', $gatePass) : route('gate-passes.index')" :label="$editing ? $gatePass->number : __('Gate Pass')" />
            <h1>{{ $editing ? __('Edit Gate Pass') : __('New Gate Pass') }}</h1>
            <p>{{ $editing ? $gatePass->number.' · '.$gatePass->employee?->full_name : 'Date is today only. Choose work type, then coming back or early leave.' }}</p>
        </div>
        <div class="ac">
            <button class="btn pr" type="submit" form="gatePassForm">{{ $editing ? __('Save') : 'Submit Gate Pass' }}</button>
        </div>
    </div>

    @include('operations.errors')

    <form id="gatePassForm" class="ef gp-create" method="post" action="{{ $editing ? route('gate-passes.update', $gatePass) : route('gate-passes.store') }}" data-live="1">
        @csrf
        @if($editing)
            @method('PUT')
            <input type="hidden" name="employee_id" value="{{ $gatePass->employee_id }}">
            <input type="hidden" name="date" value="{{ $dateValue }}">
        @endif

        <div class="ef-grid">
            <div class="ef-main">
                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Employee') }}</h3>
                            <p>Who is going out</p>
                        </div>
                    </header>
                    <div class="cb">
                        <x-select-field name="{{ $editing ? 'employee_display' : 'employee_id' }}" :label="__('Employee')" :required="! $editing" data-search data-placeholder="{{ __('Type an employee ID or name') }}" :disabled="$editing">
                            <option value="">{{ __('Select employee') }}</option>
                            @foreach($employees as $employee)
                                <option value="{{ $employee->id }}" data-auto="{{ in_array($employee->id, $autoApproveIds, true) ? 1 : 0 }}" @selected($employeeId === (string) $employee->id)>
                                    {{ $employee->employee_code }} — {{ $employee->full_name }}
                                    @if($selfEmployee && (int) $selfEmployee->id === (int) $employee->id) (Self)@endif
                                </option>
                            @endforeach
                        </x-select-field>
                    </div>
                </section>

                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('When') }}</h3>
                            <p>Out time is required. Date stays today.</p>
                        </div>
                    </header>
                    <div class="cb">
                        <div class="g c2">
                            <x-text-field name="{{ $editing ? 'date_display' : 'date' }}" :label="__('Date')" type="date" :value="$dateValue" required readonly />
                            <x-text-field name="out_time" :label="__('Out time')" type="time" :value="$outValue" required />
                        </div>
                    </div>
                </section>

                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Type') }}</h3>
                            <p>Personal or office work, then return or early leave.</p>
                        </div>
                    </header>
                    <div class="cb">
                        <label class="form-label">Work type <span class="text-danger">*</span></label>
                        <div class="gp-leave-grid" id="workTypeGrid">
                            <label class="gp-leave-card @if($workType === 'personal') on @endif">
                                <input type="radio" name="work_type" value="personal" @checked($workType === 'personal')>
                                <b>Personal Work</b>
                                <small>Bank, hospital, home or private work.</small>
                            </label>
                            <label class="gp-leave-card @if($workType === 'office') on @endif">
                                <input type="radio" name="work_type" value="office" @checked($workType === 'office')>
                                <b>Office Work</b>
                                <small>Client visit, site, official duty.</small>
                            </label>
                        </div>

                        <label class="form-label">Return to office? <span class="text-danger">*</span></label>
                        <div class="gp-leave-grid" id="leaveTypeGrid">
                            <label class="gp-leave-card @if($leaveType === 'return') on @endif">
                                <input type="radio" name="leave_type" value="return" @checked($leaveType === 'return')>
                                <b>Coming back</b>
                                <small>Need duration. Max {{ intdiv($settings->max_duration_minutes, 60) }} hours.</small>
                            </label>
                            <label class="gp-leave-card @if($leaveType === 'early_leave') on @endif">
                                <input type="radio" name="leave_type" value="early_leave" @checked($leaveType === 'early_leave')>
                                <b>Early leave</b>
                                <small>Not returning today. Attendance note.</small>
                            </label>
                        </div>

                        <div id="durationWrap">
                            <label class="form-label">Duration <span class="text-danger">*</span></label>
                            <div class="g c2">
                                <div>
                                    <input class="in w-100" type="number" name="duration_hours" min="0" max="24" step="1" inputmode="numeric" required value="{{ (int) $durationHours }}" aria-label="{{ __('Duration hours') }}">
                                    <small class="gp-hint">Hours</small>
                                </div>
                                <div>
                                    <input class="in w-100" type="number" name="duration_minutes" min="0" max="59" step="1" inputmode="numeric" required value="{{ (int) $durationMinutes }}" aria-label="{{ __('Duration minutes') }}">
                                    <small class="gp-hint">Minutes</small>
                                </div>
                            </div>
                            <small class="gp-hint">How long they may stay out. Minimum 15 minutes. This is not a clock time.</small>
                        </div>
                        <p class="gp-hint" id="earlyLeaveNote" hidden>Not returning today. Pass stays valid until end of day.</p>

                        @unless($editing)
                            <label class="gp-cut-check" id="noCutoffWrap" hidden>
                                <input type="checkbox" name="no_cutoff" value="1" @checked(old('no_cutoff'))>
                                <span>
                                    <b>{{ __('No cutoff') }}</b>
                                    <small>{{ __('This pass is approved right away. Checked: do not cut working hours. Empty: cut the time outside break.') }}</small>
                                </span>
                            </label>
                        @endunless
                    </div>
                </section>

                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Reason') }}</h3>
                            <p>Why this Gate Pass is needed</p>
                        </div>
                    </header>
                    <div class="cb">
                        <x-text-field name="reason" :label="__('Reason')" type="textarea" rows="4" required placeholder="{{ __('Why is this Gate Pass needed?') }}" :value="$reasonValue" />
                    </div>
                </section>
            </div>
        </div>

        <div class="ef-bar">
            <a class="btn" href="{{ $editing ? route('gate-passes.show', $gatePass) : route('gate-passes.index') }}">{{ __('Cancel') }}</a>
            <button class="btn pr" type="submit">{{ $editing ? __('Save') : 'Submit Gate Pass' }}</button>
        </div>
    </form>
@endsection

@push('scripts')
<script>
(function () {
    const grid = document.getElementById('leaveTypeGrid');
    const workGrid = document.getElementById('workTypeGrid');
    const durationWrap = document.getElementById('durationWrap');
    const durationInputs = durationWrap.querySelectorAll('input');
    const note = document.getElementById('earlyLeaveNote');

    function mark(el) {
        el.querySelectorAll('.gp-leave-card').forEach(function (card) {
            card.classList.toggle('on', card.querySelector('input').checked);
        });
    }

    function sync() {
        const type = document.querySelector('input[name="leave_type"]:checked')?.value;
        const early = type === 'early_leave';
        durationWrap.hidden = early;
        durationInputs.forEach(function (input) { input.required = !early; });
        note.hidden = !early;
        mark(grid);
        mark(workGrid);
        cutoff();
    }

    const employee = document.querySelector('select[name="employee_id"]');
    const cutWrap = document.getElementById('noCutoffWrap');

    function cutoff() {
        if (!cutWrap) return;
        const personal = document.querySelector('input[name="work_type"]:checked')?.value === 'personal';
        const auto = employee?.selectedOptions[0]?.getAttribute('data-auto') === '1';
        const show = personal && auto;
        cutWrap.hidden = !show;
        cutWrap.querySelector('input').disabled = !show;
    }

    grid.addEventListener('change', sync);
    workGrid.addEventListener('change', sync);
    if (employee) {
        employee.addEventListener('change', cutoff);
        if (window.jQuery) window.jQuery(employee).on('change', cutoff);
    }
    sync();

    const form = document.getElementById('gatePassForm');
    if (form && window.jQuery) {
        window.jQuery(form).on('submit', function (event) {
            event.preventDefault();
            const buttons = document.querySelectorAll('[type="submit"][form="gatePassForm"], #gatePassForm [type="submit"]');
            buttons.forEach(function (button) { button.disabled = true; });
            window.jQuery.ajax({
                url: form.action,
                method: 'POST',
                data: new FormData(form),
                processData: false,
                contentType: false,
                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
            }).done(function (body) {
                if (window.toast) window.toast((body && body.message) || 'Saved');
                window.location.href = (body && body.redirect) || form.action;
            }).fail(function (xhr) {
                buttons.forEach(function (button) { button.disabled = false; });
                const errors = xhr.responseJSON && xhr.responseJSON.errors;
                const first = errors ? Object.values(errors)[0] : null;
                if (window.toast) window.toast((first && first[0]) || (xhr.responseJSON && xhr.responseJSON.message) || 'Could not save', 'er');
            });
        });
    }
})();
</script>
@endpush
