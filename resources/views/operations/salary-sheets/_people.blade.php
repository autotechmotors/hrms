@if($people->isEmpty())
    <p class="sg-empty">No active people in this department.</p>
@else
    @php
        $hoursReady = $people->filter(fn ($person) => $person->isHoursSalary() && (float) ($person->currentSalary?->gross_monthly ?? 0) > 0)->count();
        $pieceCount = $people->filter(fn ($person) => $person->isPieceSalary())->count();
    @endphp
    <div class="sg-people-bar">
        <label class="sg-all">
            <input type="checkbox" id="sgAll" checked>
            <span>Select all listed</span>
        </label>
        <div class="sg-bar-meta">
            <b id="sgCount">0 selected</b>
            @if($pieceCount > 0)
                <span class="sg-badge-soft">Piece pay total: <b id="sgPieceTotal">₹0.00</b></span>
            @endif
        </div>
        <input class="in" id="sgFind" type="search" placeholder="{{ __('Find a person by name or code') }}" autocomplete="off">
    </div>
    <div class="tw sg-people-scroll">
        <table class="sg-table sg-pick-table">
            <thead>
            <tr>
                <th class="sg-check"></th>
                <th>{{ __('Code') }}</th>
                <th>{{ __('Employee') }}</th>
                <th>{{ __('Attendance (Selected Dates)') }}</th>
                <th>{{ __('Pay') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach($people as $person)
                @php
                    $hoursReadyPerson = $person->isHoursSalary() && (float) ($person->currentSalary?->gross_monthly ?? 0) > 0;
                    $piece = $person->isPieceSalary();
                    $canPick = $hoursReadyPerson || $piece;
                    $att = $piece ? ($person->getAttribute('attendance_summary') ?? []) : [];
                    $payNote = match (true) {
                        $piece => 'Piece based',
                        ! $person->isHoursSalary() => 'Set salary type on profile',
                        (float) ($person->currentSalary?->gross_monthly ?? 0) <= 0 => 'Hours based · monthly amount not set',
                        default => '₹'.number_format((float) $person->currentSalary->gross_monthly, 2).' / month',
                    };
                    $oldAmount = old('piece_amounts.'.$person->id);
                @endphp
                <tr
                    class="sg-pick-row {{ $canPick ? '' : 'sg-skip' }} {{ $piece ? 'is-piece' : 'is-hours' }} {{ $errors->has('piece_amounts.'.$person->id) ? 'is-missing-pay' : '' }}"
                    data-employee-id="{{ $person->id }}"
                    data-kind="{{ $piece ? 'piece' : 'hours' }}"
                    data-label="{{ $person->employee_code }} · {{ $person->full_name }}"
                    @unless($canPick) title="{{ $payNote }}" @endunless
                >
                    <td class="sg-check">
                        @if($canPick)
                            <input
                                class="sg-pick"
                                type="checkbox"
                                name="employee_ids[]"
                                value="{{ $person->id }}"
                                data-kind="{{ $piece ? 'piece' : 'hours' }}"
                                checked
                            >
                        @else
                            <input type="checkbox" disabled>
                        @endif
                    </td>
                    <td><b>{{ $person->employee_code }}</b></td>
                    <td>
                        <div class="sg-emp-cell">
                            <span>{{ $person->full_name }}</span>
                            @if($piece)
                                <span class="sg-type-pill is-piece">{{ __('Piece') }}</span>
                            @elseif($person->isHoursSalary())
                                <span class="sg-type-pill is-hours">{{ __('Hours') }}</span>
                            @else
                                <span class="sg-type-pill is-unset">{{ __('Unset') }}</span>
                            @endif
                        </div>
                    </td>
                    <td>
                        @if($piece)
                            <div class="sg-att-chips">
                                <span class="sg-chip is-p">P: <b>{{ (int) ($att['present'] ?? 0) }}</b></span>
                                <span class="sg-chip is-a">A: <b>{{ number_format((float) ($att['absent'] ?? 0), 1) }}</b></span>
                                <span class="sg-chip is-l">L: <b>{{ number_format((float) ($att['leave'] ?? 0), 1) }}</b></span>
                                <span class="sg-chip is-h">{{ number_format(((int) ($att['attended_minutes'] ?? 0)) / 60, 1) }}h</span>
                            </div>
                        @else
                            <small class="sg-pay-note">{{ $hoursReadyPerson ? __('Calculated from punches & shift') : __('Salary not set') }}</small>
                        @endif
                    </td>
                    <td>
                        @if($piece)
                            <div class="sg-piece-pay">
                                <div class="sg-mini-field is-salary">
                                    <span>{{ __('Salary ₹') }} <em>*</em></span>
                                    <input
                                        class="in sg-mini-in sg-piece-amount @error('piece_amounts.'.$person->id) is-invalid @enderror"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        name="piece_amounts[{{ $person->id }}]"
                                        value="{{ $oldAmount }}"
                                        placeholder="{{ __('Add salary ₹') }}"
                                        autocomplete="off"
                                    >
                                </div>
                            </div>
                            @error('piece_amounts.'.$person->id)
                                <small class="sg-field-err">{{ $message }}</small>
                            @enderror
                        @else
                            <small class="sg-pay-note">{{ $payNote }}</small>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <p class="sg-people-hint">
        {{ __('Hours based') }} ({{ $hoursReady }} ready) &amp; {{ __('Piece based') }} ({{ $pieceCount }}) can both generate on the same salary sheet. Add salary ₹ for checked piece employees first, or click Attendance list for attendance-only.
    </p>
@endif
