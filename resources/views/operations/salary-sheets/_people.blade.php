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
        <b id="sgCount">0 selected</b>
        <input class="in" id="sgFind" type="search" placeholder="{{ __('Find a person') }}" autocomplete="off">
    </div>
    <div class="tw sg-people-scroll">
        <table class="sg-table sg-pick-table">
            <thead>
            <tr>
                <th class="sg-check"></th>
                <th>{{ __('Code') }}</th>
                <th>{{ __('Name') }}</th>
                <th>{{ __('Pay') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach($people as $person)
                @php
                    $hoursReadyPerson = $person->isHoursSalary() && (float) ($person->currentSalary?->gross_monthly ?? 0) > 0;
                    $piece = $person->isPieceSalary();
                    $canPick = $hoursReadyPerson || $piece;
                    $payNote = match (true) {
                        $piece => 'Piece based · attendance list only',
                        ! $person->isHoursSalary() => 'Set salary type on profile',
                        (float) ($person->currentSalary?->gross_monthly ?? 0) <= 0 => 'Hours based · amount not set',
                        default => 'Hours based · ₹'.number_format((float) $person->currentSalary->gross_monthly, 2),
                    };
                @endphp
                <tr class="{{ $canPick ? '' : 'sg-skip' }} {{ $piece ? 'is-piece' : '' }}" @unless($canPick) title="{{ $payNote }}" @endunless>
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
                    <td>{{ $person->full_name }}</td>
                    <td><small class="sg-pay-note">{{ $payNote }}</small></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <p class="sg-people-hint">
        Hours based ({{ $hoursReady }} ready) go on Generate salary.
        Piece based ({{ $pieceCount }}) open Attendance list only — no salary count.
    </p>
@endif
