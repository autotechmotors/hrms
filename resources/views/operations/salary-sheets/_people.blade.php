@if($people->isEmpty())
    <p class="sg-empty">{{ ($hasSelection ?? true) ? __('No active people in the selected department(s).') : __('Select one, multiple, or All Departments above.') }}</p>
@else
    @php
        $hoursReady = $people->filter(fn ($person) => $person->isHoursSalary() && (float) ($person->currentSalary?->gross_monthly ?? 0) > 0)->count();
        $pieceCount = $people->filter(fn ($person) => $person->isPieceSalary())->count();
    @endphp
    <div class="sg-people-bar">
        <label class="sg-all">
            <input type="checkbox" id="sgAll">
            <span>Select all ready</span>
        </label>
        <div class="sg-bar-meta">
            <b id="sgCount">0 selected</b>
            @if($pieceCount > 0)
                <span class="sg-badge-soft">Piece pay total: <b id="sgPieceTotal">₹0.00</b></span>
            @endif
        </div>
        @if($pieceCount > 0)
            <div class="sg-import">
                <label class="btn sm sg-import-btn" for="sgPieceFile">{{ __('Import Excel') }}</label>
                <input id="sgPieceFile" type="file" accept=".xlsx,.xls,.csv" hidden data-plain-file>
                <a class="sg-import-sample" href="{{ route('salary-sheets.piece-template') }}">{{ __('Sample') }}</a>
            </div>
        @endif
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
                    $oldIds = collect(old('employee_ids', []))->map(fn ($id) => (int) $id);
                    $hasOld = old('employee_ids') !== null;
                    $pieceAmount = is_numeric($oldAmount) ? (float) $oldAmount : 0.0;
                    $checked = $hasOld
                        ? $oldIds->contains((int) $person->id)
                        : ($hoursReadyPerson || ($piece && $pieceAmount > 0));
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
                                @checked($checked)
                            >
                        @else
                            <input type="checkbox" disabled>
                        @endif
                    </td>
                    <td><b>{{ $person->employee_code }}</b></td>
                    <td>
                        <div class="sg-emp-cell">
                            <span>{{ $person->full_name }}</span>
                            @if(($showDepartmentTag ?? false) && $person->department?->name)
                                <span class="sg-dept-pill">{{ $person->department->name }}</span>
                            @endif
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
                            @if($hoursReadyPerson)
                                <small class="sg-pay-note">{{ __('Calculated from punches & shift') }}</small>
                            @elseif($person->isHoursSalary())
                                <a class="sg-pay-note" href="{{ route('hours-pay.show', $person) }}">{{ __('Salary not set') }}</a>
                            @else
                                <small class="sg-pay-note">{{ __('Salary not set') }}</small>
                            @endif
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
                            @if($person->isHoursSalary() && ! $hoursReadyPerson)
                                <a class="sg-pay-note" href="{{ route('hours-pay.show', $person) }}">{{ $payNote }}</a>
                            @else
                                <small class="sg-pay-note">{{ $payNote }}</small>
                            @endif
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <p class="sg-people-hint">
        {{ __('Hours based') }} ({{ $hoursReady }} ready) start ticked. {{ __('Piece based') }} ({{ $pieceCount }}) stay unticked until you add salary ₹. Hours people with no monthly amount stay off the sheet — open Salary not set to fill Hours &amp; pay.
    </p>
@endif
