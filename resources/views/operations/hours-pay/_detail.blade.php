@php
    $rentDetail = $rentDetail ?? ['current' => null, 'upcoming' => null, 'history' => collect(), 'partition' => ['total_pending' => 0, 'pending_count' => 0, 'arrears_pending' => 0, 'current_month_pending' => 0, 'items' => [], 'all_months' => []], 'total_paid' => 0];
    $currentRent = $rentDetail['current'] ?? null;
    $nextRent = $rentDetail['upcoming'] ?? null;
    // The last edit can predate the rate currently used for payroll.
    $rentHistory = ($rentDetail['history'] ?? collect())->sortByDesc('id')->values();
    $lastSavedRent = $rentHistory->first();
    $rentPartition = $rentDetail['partition'] ?? [];
    $rentPending = round((float) ($rentPartition['total_pending'] ?? 0), 2);
    $rentPendingCount = (int) ($rentPartition['pending_count'] ?? 0);
    $rentMonthsLedger = $rentPartition['all_months'] ?? [];
    $defaultRentMonth = $lastSavedRent?->effective_month ?? now('Asia/Kolkata')->format('Y-m');
    $canViewSalary = $canViewSalary ?? (auth()->user()?->hasAnyPermission(['salary.view', 'salary.manage']) ?? false);
    $canEditSalary = $canEditSalary ?? $canEdit ?? false;
    $canViewRent = $canViewRent ?? (($canEditRent ?? false) || (auth()->user()?->hasAnyPermission(['employee_rent.view', 'employee_rent.edit', 'salary.manage']) ?? false));
    $canEditRent = $canEditRent ?? $canEditSalary ?? false;
@endphp
<div class="hp-summary">
    <div>
        <small>Hours a day</small>
        <b>{{ $hoursLabel }}</b>
        <span>{{ $sourceLabel }}</span>
    </div>
    <div>
        <small>Salary type</small>
        <b>{{ $employee->salaryTypeLabel() }}</b>
        <span>{{ $employee->isPieceSalary() ? 'Attendance only — not on salary sheets' : ($employee->isHoursSalary() ? 'Counted on salary sheets' : 'Set on the employee profile') }}</span>
    </div>
    @if($canViewSalary)
        <div>
            <small>Monthly salary</small>
            @if($employee->isPieceSalary())
                <b>Not used</b>
                <span>Piece based people have no monthly salary amount</span>
            @else
                <b>{{ $current ? '₹'.number_format((float) $current->gross_monthly, 2) : 'Not set' }}</b>
                <span>{{ $current ? '₹'.number_format((float) $current->gross_monthly, 2).' · from '.$current->effective_from->format('d M Y') : 'No amount yet' }}</span>
            @endif
        </div>
    @endif
    @if($canViewRent)
        <div>
            <small>{{ __('Monthly rent') }}</small>
            <b>{{ $currentRent ? '₹'.number_format((float) $currentRent->monthly_amount, 2) : __('Not set') }}</b>
            <span>
                @if($rentPending > 0)
                    <strong class="hp-rent-pending">{{ __('Pending') }}: ₹{{ number_format($rentPending, 2) }} ({{ $rentPendingCount }} {{ \Illuminate\Support\Str::plural('mo', $rentPendingCount) }})</strong>
                    @if($nextRent)
                        · {{ __('Next') }}: ₹{{ number_format((float) $nextRent->monthly_amount, 0) }} ({{ $nextRent->monthLabel() }})
                    @endif
                @elseif($currentRent && $nextRent)
                    {{ __('From :month · Next: ₹:next (:nmonth)', ['month' => $currentRent->monthLabel(), 'next' => number_format((float) $nextRent->monthly_amount, 2), 'nmonth' => $nextRent->monthLabel()]) }}
                @elseif($currentRent)
                    {{ __('Per month · from :month', ['month' => $currentRent->monthLabel()]) }}
                @elseif($nextRent)
                    {{ __('Upcoming: ₹:amt from :month', ['amt' => number_format((float) $nextRent->monthly_amount, 2), 'month' => $nextRent->monthLabel()]) }}
                @else
                    {{ __('Works for Hours & Piece') }}
                @endif
            </span>
        </div>
    @endif
</div>
<p class="hp-sentence">Clocks belong to this person. The month below picks which dates are day and which are night. Attendance still records the real in and out.</p>

<div class="hp-grid">
    <section class="card ef-sec" data-hp-card="hours">
        <header>
            <div>
                <h3>{{ __('Working hours') }}</h3>
                <p>Use the department clocks, or clocks only for {{ $employee->first_name }}. Day and night are both saved. Sunday on or off is set for each.</p>
            </div>
        </header>
        <div class="cb">
            @if($canEditHours ?? $canEdit ?? false)
                <form method="post" action="{{ route('hours-pay.employees.hours', $employee) }}">
                    @csrf
                    <div class="hp-choices is-split">
                        <label class="hp-choice">
                            <input type="radio" name="mode" value="department" @checked($mode === 'department')>
                            <span>
                                <b>Use department times</b>
                                <small>{{ $employee->department?->name ?? 'No department' }} clocks. This person follows them until Own times is saved.</small>
                            </span>
                        </label>
                        <label class="hp-choice">
                            <input type="radio" name="mode" value="own" @checked($mode === 'own')>
                            <span>
                                <b>Own times</b>
                                <small>Only {{ $employee->first_name }} uses these clocks. Other people stay as they are.</small>
                            </span>
                        </label>
                    </div>
                    <div class="hp-preview" data-dept-preview data-clocks="{{ json_encode($departmentWindows) }}" @if($mode === 'own') hidden @endif>
                        <article class="hp-board">
                            <header><h4>Day</h4><small>Department</small></header>
                            <p>Mon–Sat {{ $departmentWindows['weekday_start'] }}–{{ $departmentWindows['weekday_end'] }}</p>
                            <p>Sunday {{ $departmentWindows['works_sunday'] ? $departmentWindows['sunday_start'].'–'.$departmentWindows['sunday_end'] : 'Off · paid, no punch' }}</p>
                        </article>
                        <article class="hp-board">
                            <header><h4>Night</h4><small>Department</small></header>
                            <p>Mon–Sat {{ $departmentWindows['night_weekday_start'] }}–{{ $departmentWindows['night_weekday_end'] }}</p>
                            <p>Sunday {{ $departmentWindows['night_works_sunday'] ? $departmentWindows['night_sunday_start'].'–'.$departmentWindows['night_sunday_end'] : 'Off · paid, no punch' }}</p>
                        </article>
                        <div class="hp-boards">
                            <section class="hp-board">
                                <div class="hp-clock" data-person-day>
                                    <div class="hp-sunday-top">
                                        <span>Day · Sunday</span>
                                        <input type="hidden" name="day_works_sunday" value="0" data-dept-sunday-field>
                                        <label class="et-switch">
                                            <input type="checkbox" name="day_works_sunday" value="1" data-day-sunday data-dept-sunday-field @checked($daySundayOn)>
                                            <span class="rl-ui" aria-hidden="true"></span>
                                            <span class="et-switch-txt" data-day-sunday-label>{{ $daySundayOn ? 'On' : 'Off' }}</span>
                                        </label>
                                    </div>
                                    <p class="hp-night-note" data-day-sunday-off @if($daySundayOn) hidden @endif>Off. Paid Sunday, no punch and no cutoff.</p>
                                </div>
                            </section>
                            <section class="hp-board">
                                <div class="hp-clock" data-person-night>
                                    <div class="hp-sunday-top">
                                        <span>Night · Sunday</span>
                                        <input type="hidden" name="works_sunday" value="0" data-dept-sunday-field>
                                        <label class="et-switch">
                                            <input type="checkbox" name="works_sunday" value="1" data-night-sunday data-dept-sunday-field @checked($nightSundayOn)>
                                            <span class="rl-ui" aria-hidden="true"></span>
                                            <span class="et-switch-txt" data-night-sunday-label>{{ $nightSundayOn ? 'On' : 'Off' }}</span>
                                        </label>
                                    </div>
                                    <p class="hp-night-note" data-night-sunday-off @if($nightSundayOn) hidden @endif>Off. Paid Sunday, no punch and no cutoff.</p>
                                </div>
                            </section>
                        </div>
                    </div>
                    <div class="hp-own" data-own-hours @if($mode !== 'own') hidden @endif>
                        <div class="hp-boards">
                        <section class="hp-board">
                            <header><h4>Day</h4></header>
                            <div class="hp-clock">
                                <span>Monday–Saturday</span>
                                <div class="hp-line">
                                    <b>{{ __('Work') }}</b>
                                    <input class="form-control" type="time" name="weekday_start" value="{{ $windows['weekday_start'] }}" @if($mode === 'own') required @endif aria-label="{{ __('Day start') }}">
                                    <em>to</em>
                                    <input class="form-control" type="time" name="weekday_end" value="{{ $windows['weekday_end'] }}" @if($mode === 'own') required @endif aria-label="{{ __('Day end') }}">
                                </div>
                                <div class="hp-line">
                                    <b>{{ __('Break') }}</b>
                                    <input class="form-control" type="time" name="weekday_break_start" value="{{ $windows['weekday_break_start'] }}" aria-label="{{ __('Day break start') }}">
                                    <em>to</em>
                                    <input class="form-control" type="time" name="weekday_break_end" value="{{ $windows['weekday_break_end'] }}" aria-label="{{ __('Day break end') }}">
                                </div>
                            </div>
                            <div class="hp-clock" data-person-day>
                                <div class="hp-sunday-top">
                                    <span>Sunday</span>
                                    <input type="hidden" name="day_works_sunday" value="0" data-own-sunday-field>
                                    <label class="et-switch">
                                        <input type="checkbox" name="day_works_sunday" value="1" data-day-sunday data-own-sunday-field @checked($daySundayOn)>
                                        <span class="rl-ui" aria-hidden="true"></span>
                                        <span class="et-switch-txt" data-day-sunday-label>{{ $daySundayOn ? 'On' : 'Off' }}</span>
                                    </label>
                                </div>
                                <p class="hp-night-note" data-day-sunday-off @if($daySundayOn) hidden @endif>Off. Paid Sunday, no punch and no cutoff.</p>
                                <div class="hp-line" data-day-sunday-times @unless($daySundayOn) hidden @endunless>
                                    <b>{{ __('Work') }}</b>
                                    <input class="form-control" type="time" name="sunday_start" value="{{ $windows['sunday_start'] }}" aria-label="{{ __('Sunday start') }}">
                                    <em>to</em>
                                    <input class="form-control" type="time" name="sunday_end" value="{{ $windows['sunday_end'] }}" aria-label="{{ __('Sunday end') }}">
                                </div>
                                <div class="hp-line" data-day-sunday-times @unless($daySundayOn) hidden @endunless>
                                    <b>{{ __('Break') }}</b>
                                    <input class="form-control" type="time" name="sunday_break_start" value="{{ $windows['sunday_break_start'] }}" aria-label="{{ __('Sunday break start') }}">
                                    <em>to</em>
                                    <input class="form-control" type="time" name="sunday_break_end" value="{{ $windows['sunday_break_end'] }}" aria-label="{{ __('Sunday break end') }}">
                                </div>
                            </div>
                        </section>
                        <section class="hp-board">
                            <header><h4>Night</h4></header>
                            <div class="hp-clock">
                                <span>Monday–Saturday</span>
                                <div class="hp-line">
                                    <b>{{ __('Work') }}</b>
                                    <input class="form-control" type="time" name="night_weekday_start" value="{{ $windows['night_weekday_start'] }}" @if($mode === 'own') required @endif aria-label="{{ __('Night start') }}">
                                    <em>to</em>
                                    <input class="form-control" type="time" name="night_weekday_end" value="{{ $windows['night_weekday_end'] }}" @if($mode === 'own') required @endif aria-label="{{ __('Night end') }}">
                                </div>
                                <div class="hp-line">
                                    <b>{{ __('Break') }}</b>
                                    <input class="form-control" type="time" name="night_weekday_break_start" value="{{ $windows['night_weekday_break_start'] }}" aria-label="{{ __('Night break start') }}">
                                    <em>to</em>
                                    <input class="form-control" type="time" name="night_weekday_break_end" value="{{ $windows['night_weekday_break_end'] }}" aria-label="{{ __('Night break end') }}">
                                </div>
                            </div>
                            <div class="hp-clock" data-person-night>
                                <div class="hp-sunday-top">
                                    <span>Sunday</span>
                                    <input type="hidden" name="works_sunday" value="0" data-own-sunday-field>
                                    <label class="et-switch">
                                        <input type="checkbox" name="works_sunday" value="1" data-night-sunday data-own-sunday-field @checked($nightSundayOn)>
                                        <span class="rl-ui" aria-hidden="true"></span>
                                        <span class="et-switch-txt" data-night-sunday-label>{{ $nightSundayOn ? 'On' : 'Off' }}</span>
                                    </label>
                                </div>
                                <p class="hp-night-note" data-night-sunday-off @if($nightSundayOn) hidden @endif>Off. Paid Sunday, no punch and no cutoff.</p>
                                <div class="hp-line" data-night-sunday-times @unless($nightSundayOn) hidden @endunless>
                                    <b>{{ __('Work') }}</b>
                                    <input class="form-control" type="time" name="night_sunday_start" value="{{ $windows['night_sunday_start'] }}" aria-label="{{ __('Sunday night start') }}">
                                    <em>to</em>
                                    <input class="form-control" type="time" name="night_sunday_end" value="{{ $windows['night_sunday_end'] }}" aria-label="{{ __('Sunday night end') }}">
                                </div>
                                <div class="hp-line" data-night-sunday-times @unless($nightSundayOn) hidden @endunless>
                                    <b>{{ __('Break') }}</b>
                                    <input class="form-control" type="time" name="night_sunday_break_start" value="{{ $windows['night_sunday_break_start'] }}" aria-label="{{ __('Sunday night break start') }}">
                                    <em>to</em>
                                    <input class="form-control" type="time" name="night_sunday_break_end" value="{{ $windows['night_sunday_break_end'] }}" aria-label="{{ __('Sunday night break end') }}">
                                </div>
                            </div>
                        </section>
                        </div>
                    </div>
                    <input type="hidden" name="shift_kind" value="{{ $shiftKind }}">
                    <button class="btn pr" type="submit">Save hours</button>
                </form>
            @else
                <p class="ed-empty mb-3">{{ $sentence }}</p>
                @php
                    $roWindows = $mode === 'own' ? $windows : $departmentWindows;
                    $roDaySun = $mode === 'own' ? $daySundayOn : ($departmentWindows['works_sunday'] ?? true);
                    $roNightSun = $mode === 'own' ? $nightSundayOn : ($departmentWindows['night_works_sunday'] ?? false);
                @endphp
                <div class="hp-boards">
                    <article class="hp-board">
                        <header><h4>{{ __('Day') }}</h4><small>{{ $mode === 'own' ? __('Own clocks') : ($employee->department?->name ?? __('Department')) }}</small></header>
                        <p>{{ __('Mon–Sat') }} {{ $roWindows['weekday_start'] }}–{{ $roWindows['weekday_end'] }}@if(!empty($roWindows['weekday_break_start'])) · {{ __('Break') }} {{ $roWindows['weekday_break_start'] }}–{{ $roWindows['weekday_break_end'] }}@endif</p>
                        <p>{{ __('Sunday') }} {{ $roDaySun ? $roWindows['sunday_start'].'–'.$roWindows['sunday_end'] : __('Off · paid, no punch') }}</p>
                    </article>
                    <article class="hp-board">
                        <header><h4>{{ __('Night') }}</h4><small>{{ $mode === 'own' ? __('Own clocks') : ($employee->department?->name ?? __('Department')) }}</small></header>
                        <p>{{ __('Mon–Sat') }} {{ $roWindows['night_weekday_start'] }}–{{ $roWindows['night_weekday_end'] }}@if(!empty($roWindows['night_weekday_break_start'])) · {{ __('Break') }} {{ $roWindows['night_weekday_break_start'] }}–{{ $roWindows['night_weekday_break_end'] }}@endif</p>
                        <p>{{ __('Sunday') }} {{ $roNightSun ? $roWindows['night_sunday_start'].'–'.$roWindows['night_sunday_end'] : __('Off · paid, no punch') }}</p>
                    </article>
                </div>
            @endif
        </div>
    </section>

    @include('employees._shift_month', ['employee' => $employee])

    @if($canViewSalary)
        @if($employee->isPieceSalary())
            <section class="card ef-sec" data-hp-card="salary">
                <header>
                    <div>
                        <h3>{{ __('Salary & history') }}</h3>
                        <p>{{ __('Piece based — attendance only') }}</p>
                    </div>
                </header>
                <div class="cb">
                    <p class="ed-empty">{{ __('This person is piece based. Monthly salary is not set or counted here. Use Attendance for the month record.') }}</p>
                </div>
            </section>
        @else
            <section class="card ef-sec" data-hp-card="salary">
                <header>
                    <div>
                        <h3>{{ __('Salary & history') }}</h3>
                        <p>{{ ($canEditSalary ?? $canEdit ?? false) ? __('The monthly amount and revision history for this hours-based person.') : __('View only — current monthly salary and full revision history.') }}</p>
                    </div>
                </header>
                <div class="cb">
                    @if(! $employee->isHoursSalary())
                        <p class="ed-empty">{{ __('Set salary type to Hours based on the employee profile before saving a monthly amount.') }}</p>
                    @elseif($canEditSalary ?? $canEdit ?? false)
                        <form method="post" action="{{ route('hours-pay.employees.salary', $employee) }}">
                            @csrf
                            <div class="hp-pay">
                                <div>
                                    <label class="form-label" for="gross_monthly">{{ __('Monthly salary') }}</label>
                                    <input class="form-control" id="gross_monthly" type="number" name="gross_monthly" min="0.01" step="0.01" inputmode="decimal" value="{{ $current ? $current->gross_monthly : '' }}" required>
                                </div>
                                <div>
                                    <label class="form-label" for="effective_from">{{ __('Starts on') }}</label>
                                    <input class="form-control" id="effective_from" type="date" name="effective_from" value="{{ $current?->effective_from?->toDateString() ?: ($employee->joining_date?->toDateString() ?: now()->toDateString()) }}" required>
                                </div>
                                <button class="btn pr" type="submit">{{ __('Save salary') }}</button>
                            </div>
                        </form>
                    @else
                        <div class="hp-ro-notice">
                            <div>
                                <b>{{ $current ? '₹'.number_format((float) $current->gross_monthly, 2) : __('Not set') }}</b>
                                <small>{{ $current ? __('Current monthly salary · from :date', ['date' => $current->effective_from->format('d M Y')]) : __('No monthly salary set yet.') }}</small>
                            </div>
                            <span class="b">{{ __('View only') }}</span>
                        </div>
                    @endif

                    <div class="hp-history">
                        <h4 class="ef-group mb-2">{{ __('Salary history') }} ({{ $history->count() }})</h4>
                        @if($history->isNotEmpty())
                            <div class="tw hp-history-scroll">
                                <table class="ed-adv-table hp-hist-table">
                                    <thead>
                                        <tr>
                                            <th>#</th>
                                            <th>{{ __('Effective from') }}</th>
                                            <th>{{ __('Monthly salary') }}</th>
                                            <th>{{ __('Pay structure') }}</th>
                                            <th>{{ __('Status') }}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($history as $row)
                                            @php
                                                $isCurrentRow = $current && $current->is($row);
                                                $isUpcomingRow = $row->effective_from->isFuture();
                                            @endphp
                                            <tr>
                                                <td>{{ $loop->iteration }}</td>
                                                <td>{{ $row->effective_from->format('d M Y') }}</td>
                                                <td><b>₹{{ number_format((float) $row->gross_monthly, 2) }}</b></td>
                                                <td>{{ $row->structure?->name ?: __('Standard monthly') }}</td>
                                                <td>
                                                    @if($isCurrentRow)
                                                        <span class="b ok">{{ __('Current') }}</span>
                                                    @elseif($isUpcomingRow)
                                                        <span class="b wn">{{ __('Upcoming') }}</span>
                                                    @else
                                                        <span class="b">{{ __('Previous') }}</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @else
                            <p class="ed-empty mb-0">{{ __('No salary history recorded yet.') }}</p>
                        @endif
                    </div>
                </div>
            </section>
        @endif
    @endif

    @if($canViewRent)
    <section class="card ef-sec" data-hp-card="rent">
        <header>
            <div>
                <h3>{{ __('Monthly rent & history') }}</h3>
                <p>{{ __('Month-wise rent applies to both Hours & Piece employees regardless of daily IN/OUT attendance. Any unpaid months carry forward as pending arrears.') }}</p>
            </div>
        </header>
        <div class="cb">
            @if($canEditRent)
                <form method="post" action="{{ route('hours-pay.employees.rent', $employee) }}">
                    @csrf
                    @if($lastSavedRent)
                        <p class="ed-muted mb-2">{{ __('Last saved') }} · {{ $lastSavedRent->monthLabel() }} · ₹{{ number_format((float) $lastSavedRent->monthly_amount, 2) }}</p>
                    @endif
                    <div class="hp-pay hp-rent-form">
                        <div>
                            <label class="form-label" for="rent_monthly_amount">{{ __('Monthly rent (₹)') }}</label>
                            <input class="form-control" id="rent_monthly_amount" type="number" name="monthly_amount" min="0" step="0.01" inputmode="decimal" value="{{ $lastSavedRent?->monthly_amount ?? '' }}" placeholder="500.00" required>
                        </div>
                        <div>
                            <label class="form-label" for="rent_effective_month">{{ __('Effective month') }}</label>
                            <input class="form-control" id="rent_effective_month" type="month" name="effective_month" value="{{ $defaultRentMonth }}" required>
                        </div>
                        <div>
                            <label class="form-label" for="rent_note">{{ __('Note (optional)') }}</label>
                            <input class="form-control" id="rent_note" type="text" name="note" maxlength="255" placeholder="{{ __('Room / accommodation rent') }}">
                        </div>
                        <button class="btn pr" type="submit">{{ __('Save rent') }}</button>
                    </div>
                </form>
            @else
                <div class="hp-ro-notice">
                    <div>
                        <b>{{ $currentRent ? '₹'.number_format((float) $currentRent->monthly_amount, 2).' / '.__('month') : ($nextRent ? __('Upcoming: ₹:amt / month', ['amt' => number_format((float) $nextRent->monthly_amount, 2)]) : __('Not set')) }}</b>
                        <small>
                            {{ $currentRent ? __('Effective from :month', ['month' => $currentRent->monthLabel()]) : ($nextRent ? __('Starts from :month', ['month' => $nextRent->monthLabel()]) : __('No monthly rent set yet.')) }}
                            @if($rentPending > 0) · {{ __('Pending: ₹:amt (:count mos)', ['amt' => number_format($rentPending, 2), 'count' => $rentPendingCount]) }} @endif
                            @if($currentRent && $nextRent) · {{ __('Next: ₹:amt from :month', ['amt' => number_format((float) $nextRent->monthly_amount, 2), 'month' => $nextRent->monthLabel()]) }} @endif
                        </small>
                    </div>
                    <span class="b">{{ __('View only') }}</span>
                </div>
            @endif

            <div class="hp-rent-records">
                <div class="hp-history">
                    <h4 class="ef-group mb-2">{{ __('Rent rate history') }} ({{ $rentHistory->count() }})</h4>
                    @if($rentHistory->isNotEmpty())
                        <div class="tw hp-history-scroll">
                            <table class="ed-adv-table hp-hist-table">
                                <thead>
                                    <tr>
                                        <th>#</th>
                                        <th>{{ __('Effective month') }}</th>
                                        <th>{{ __('Monthly rent') }}</th>
                                        <th>{{ __('Note') }}</th>
                                        <th>{{ __('Status') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @php $todayYm = now('Asia/Kolkata')->format('Y-m'); @endphp
                                    @foreach($rentHistory as $row)
                                        @php
                                            $isCurrentRent = $currentRent && $currentRent->is($row);
                                            $isUpcomingRent = (string) $row->effective_month > $todayYm;
                                        @endphp
                                        <tr>
                                            <td>{{ $loop->iteration }}</td>
                                            <td><b>{{ $row->monthLabel() }}</b> <small class="ed-muted">({{ $row->effective_month }})</small></td>
                                            <td><b>₹{{ number_format((float) $row->monthly_amount, 2) }}</b></td>
                                            <td>{{ $row->note ?: '—' }}</td>
                                            <td>
                                                @if($isCurrentRent)
                                                    <span class="b ok">{{ __('Current') }}</span>
                                                @elseif($isUpcomingRent)
                                                    <span class="b wn">{{ __('Upcoming') }}</span>
                                                @else
                                                    <span class="b">{{ __('Previous') }}</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <p class="ed-empty mb-0">{{ __('No rent rate history recorded yet.') }}</p>
                    @endif
                </div>

                <div class="hp-history mt-3">
                    <div class="hp-rent-ledger-head">
                        <h4 class="ef-group mb-1">{{ __('Month-wise rent ledger') }} ({{ count($rentMonthsLedger) }})</h4>
                        <div class="hp-rent-kpis">
                            <span class="sg-adv-kpi"><small>{{ __('Paid total') }}</small><b class="sg-pos">₹{{ number_format((float) ($rentDetail['total_paid'] ?? 0), 2) }}</b></span>
                            <span class="sg-adv-kpi"><small>{{ __('Pending arrears') }}</small><b class="{{ $rentPending > 0 ? 'sg-neg' : '' }}">₹{{ number_format($rentPending, 2) }}</b></span>
                        </div>
                    </div>
                    @if($rentMonthsLedger !== [])
                        <div class="tw hp-history-scroll">
                            <table class="ed-adv-table hp-hist-table">
                                <thead>
                                    <tr>
                                        <th>{{ __('Month') }}</th>
                                        <th>{{ __('Rate') }}</th>
                                        <th>{{ __('Paid') }}</th>
                                        <th>{{ __('Pending') }}</th>
                                        <th>{{ __('Status') }}</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($rentMonthsLedger as $mRow)
                                        @php
                                            $mBadge = match ($mRow['status']) {
                                                'paid' => 'ok',
                                                'partial', 'reserved' => 'wn',
                                                default => 'er',
                                            };
                                            $mLabel = match ($mRow['status']) {
                                                'paid' => __('Paid'),
                                                'reserved' => __('Planned'),
                                                'partial' => __('Partial'),
                                                default => __('Pending'),
                                            };
                                        @endphp
                                        <tr>
                                            <td><b>{{ $mRow['label'] }}</b> <small class="ed-muted">({{ $mRow['month'] }})</small></td>
                                            <td>₹{{ number_format((float) $mRow['rate'], 2) }}</td>
                                            <td class="sg-pos">
                                                ₹{{ number_format((float) $mRow['posted'], 2) }}
                                                @foreach($mRow['history'] ?? [] as $h)
                                                    <small class="d-block ed-muted">{{ $h['sheet_title'] }} ({{ $h['period'] }})</small>
                                                @endforeach
                                            </td>
                                            <td class="{{ (float) $mRow['remaining'] > 0 ? 'sg-neg' : '' }}"><b>₹{{ number_format((float) $mRow['remaining'], 2) }}</b></td>
                                            <td><span class="b {{ $mBadge }}">{{ $mLabel }}</span></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @else
                        <p class="ed-empty mb-0">{{ __('No month-wise rent entries yet.') }}</p>
                    @endif
                </div>
            </div>
        </div>
    </section>
    @endif
</div>
