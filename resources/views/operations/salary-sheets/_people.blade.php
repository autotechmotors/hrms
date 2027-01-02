@if($deptNotAvailable ?? false)
    <div class="sg-not-avail" role="status">
        <div class="sg-not-avail-icon"><x-i name="alert" :size="18" /></div>
        <div>
            <b>{{ __('Not available') }}</b>
            <p>{{ __('You do not have access to this department. Select your own department or All Departments.') }}</p>
        </div>
    </div>
@elseif($people->isEmpty())
    <p class="sg-empty">{{ ($hasSelection ?? true) ? __('No active people in the selected department(s).') : __('Select one, multiple, or All Departments above.') }}</p>
@else
    @php
        $hoursReady = $people->filter(fn ($person) => $person->isHoursSalary() && (float) ($person->currentSalary?->gross_monthly ?? 0) > 0)->count();
        $hoursCount = $people->filter(fn ($person) => $person->isHoursSalary())->count();
        $pieceCount = $people->filter(fn ($person) => $person->isPieceSalary())->count();
        $hoursTotalInit = (float) ($previewSummary['hours_total'] ?? 0.0);
        $pieceTotalInit = (float) ($previewSummary['piece_total'] ?? 0.0);
        $allowDraftEdit = (bool) ($canDraftEdit ?? true);
        $draftUrl = route('salary-sheets.draft');
        $initType = in_array((string) ($typeFilter ?? request('type', 'all')), ['all', 'piece', 'hours'], true)
            ? (string) ($typeFilter ?? request('type', 'all'))
            : 'all';
        $initFind = trim((string) ($findQuery ?? request('find', '')));
    @endphp
    <div class="sg-people-bar">
        <div class="sg-bar-left">
            <label class="sg-all">
                <input type="checkbox" id="sgAll">
                <span>{{ __('Select all') }}</span>
            </label>
            @if($allowDraftEdit)
                <button type="button" class="btn pr sm" id="sgBulkDraft" data-url="{{ route('salary-sheets.drafts') }}" disabled>
                    {{ __('Bulk Save Draft') }} <span id="sgDraftCount"></span>
                </button>
            @endif
            <div class="sg-bar-meta">
                <b id="sgCount">0 selected</b>
                <span class="sg-badge-soft is-piece">{{ __('Piece pay total') }}: <b id="sgPieceTotal">₹{{ number_format($pieceTotalInit, 2) }}</b></span>
                <span class="sg-badge-soft is-hours">{{ __('Hours pay total') }}: <b id="sgHoursTotal">₹{{ number_format($hoursTotalInit, 2) }}</b></span>
            </div>
        </div>
        <div class="sg-bar-tools">
            <div class="sg-type-filter" id="sgTypeFilter" role="group" aria-label="{{ __('Salary type filter') }}">
                <button type="button" class="sg-tf-btn {{ $initType === 'all' ? 'is-active' : '' }}" data-type-filter="all">{{ __('All') }} ({{ $people->count() }})</button>
                <button type="button" class="sg-tf-btn {{ $initType === 'piece' ? 'is-active' : '' }}" data-type-filter="piece">{{ __('Piece') }} ({{ $pieceCount }})</button>
                <button type="button" class="sg-tf-btn {{ $initType === 'hours' ? 'is-active' : '' }}" data-type-filter="hours">{{ __('Hours') }} ({{ $hoursCount }})</button>
            </div>
            @if($pieceCount > 0 && $allowDraftEdit)
                <div class="sg-import">
                    <label class="btn sm sg-import-btn" for="sgPieceFile">{{ __('Import Excel') }}</label>
                    <input id="sgPieceFile" type="file" accept=".xlsx,.xls,.csv" hidden data-plain-file>
                    <a class="sg-import-sample" href="{{ route('salary-sheets.piece-template', ['department_ids' => $selectedValues ?? ['all']]) }}">{{ __('Sample') }}</a>
                </div>
            @endif
            <input class="in" id="sgFind" type="search" value="{{ $initFind }}" placeholder="{{ __('Find a person by name or code') }}" autocomplete="off">
        </div>
    </div>
    <div class="tw sg-people-scroll">
        <table class="sg-table sg-pick-table sg-live-table">
            <thead>
            <tr>
                <th class="sg-check"></th>
                <th>{{ __('ID') }}</th>
                <th>{{ __('Employee') }}</th>
                <th>{{ __('Base Salary') }}</th>
                <th>{{ __('Rent (+)') }}</th>
                <th>{{ __('Advance') }}</th>
                <th>{{ __('Deduction') }}</th>
                <th>{{ __('Net Salary') }}</th>
                <th class="sg-view-col">{{ __('View') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach($people as $person)
                @php
                    $pv = $person->getAttribute('preview_pay') ?? [];
                    $approvedOverlap = $pv['approved_overlap'] ?? null;
                    $isLockedApproved = is_array($approvedOverlap);
                    $rentInfo = $pv['rent'] ?? ['current_rate' => 0.0, 'current_month_pending' => 0.0, 'arrears_pending' => 0.0, 'total_pending' => 0.0, 'pending_count' => 0, 'items' => []];
                    $rentPending = round((float) ($rentInfo['total_pending'] ?? 0.0), 2);
                    $rentCurrPending = round((float) ($rentInfo['current_month_pending'] ?? 0.0), 2);
                    $rentArrearsPending = round((float) ($rentInfo['arrears_pending'] ?? 0.0), 2);
                    $rentRate = round((float) ($rentInfo['current_rate'] ?? ($person->currentRent?->monthly_amount ?? 0.0)), 2);
                    $rentItems = (array) ($rentInfo['items'] ?? []);

                    $monthly = (float) ($pv['monthly_salary'] ?? ($person->currentSalary?->gross_monthly ?? 0));
                    $hoursReadyPerson = ! $isLockedApproved && $person->isHoursSalary() && ($monthly > 0 || $rentPending > 0);
                    $piece = $person->isPieceSalary();
                    $att = $pv['attendance'] ?? ($person->getAttribute('attendance_summary') ?? []);
                    $baseSalary = (float) ($pv['base_salary'] ?? 0.0);
                    $cutoff = (float) ($pv['cutoff'] ?? 0.0);
                    $otMinutes = (int) ($pv['overtime_minutes'] ?? 0);
                    $otLabel = (string) ($pv['overtime_label'] ?? \App\Support\PayrollMath::formatDuration($otMinutes));
                    $otPay = (float) ($pv['overtime_pay'] ?? 0.0);
                    $baseWithOt = round($baseSalary + $otPay, 2);

                    $adv = $pv['advance'] ?? ['period_taken' => 0.0, 'period_pending' => 0.0, 'carryover_pending' => 0.0, 'total_pending' => 0.0, 'range_count' => 0, 'carryover_count' => 0, 'items' => []];
                    $periodTaken = (float) ($adv['period_taken'] ?? 0.0);
                    $periodPending = (float) ($adv['period_pending'] ?? 0.0);
                    $carryoverPending = (float) ($adv['carryover_pending'] ?? 0.0);
                    $totalPending = (float) ($adv['total_pending'] ?? 0.0);
                    $advItems = (array) ($adv['items'] ?? []);

                    $savedPiece = $pv['saved_piece_amount'] ?? null;
                    $draftSaved = (bool) ($pv['draft_saved'] ?? false);
                    $draftEditor = $pv['draft_editor'] ?? null;
                    $draftEvents = (array) ($pv['draft_events'] ?? []);

                    $samePeriod = isset($starts, $ends) && old('starts_on') === $starts && old('ends_on') === $ends;
                    $oldAmount = $samePeriod ? old('piece_amounts.'.$person->id) : null;
                    $oldDeduct = $samePeriod ? old('advance_deductions.'.$person->id) : null;
                    $oldIds = collect(old('employee_ids', []))->map(fn ($id) => (int) $id);
                    $hasOld = $samePeriod && old('employee_ids') !== null;

                    $pieceAmount = is_numeric($oldAmount)
                        ? (float) $oldAmount
                        : ($savedPiece !== null ? (float) $savedPiece : null);
                    $pieceInputVal = $pieceAmount !== null && $pieceAmount > 0
                        ? number_format($pieceAmount, 2, '.', '')
                        : (is_numeric($oldAmount) ? (string) $oldAmount : '');
                    $pieceReadyNow = ! $isLockedApproved && $piece && (($pieceAmount !== null && $pieceAmount > 0) || $rentPending > 0);
                    $canPick = ! $isLockedApproved && ($hoursReadyPerson || $piece);

                    $rowBase = $piece ? (float) ($pieceAmount ?? 0.0) : $baseSalary;
                    $defaultDeduction = (float) ($pv['default_deduction'] ?? \App\Support\PayrollMath::defaultPreviewDeduction($totalPending));
                    $initialDeduction = (float) ($pv['active_deduction'] ?? $defaultDeduction);
                    $activeDeduction = is_numeric($oldDeduct)
                        ? round(min(max(0.0, (float) $oldDeduct), $totalPending), 2)
                        : $initialDeduction;
                    $defaultRent = round((float) ($pv['default_rent'] ?? $rentPending), 2);
                    $activeRent = $defaultRent;

                    $rowNet = \App\Support\PayrollMath::computeNetPay($rowBase, $otPay, $activeDeduction, 0.0, $activeRent);
                    $netFormatted = \App\Support\PayrollMath::formatSignedRupees($rowNet);
                    $remainingAfterCut = round(max(0.0, $totalPending - $activeDeduction), 2);

                    $checked = ! $isLockedApproved && ($hasOld
                        ? $oldIds->contains((int) $person->id)
                        : ($hoursReadyPerson || $pieceReadyNow));
                    $checkboxEnabled = ! $isLockedApproved && ($hoursReadyPerson || $pieceReadyNow);
                    $payNote = match (true) {
                        $isLockedApproved => 'Already approved for '.$approvedOverlap['label'],
                        $piece => 'Piece based · add salary to select',
                        ! $person->isHoursSalary() => 'Set salary type on profile',
                        $monthly <= 0 && $rentPending <= 0 => 'Hours based · monthly amount not set',
                        default => '₹'.number_format($monthly, 2).' / month',
                    };
                @endphp
                <tr
                    class="sg-pick-row {{ $canPick ? '' : 'sg-skip' }} {{ $isLockedApproved ? 'is-approved-locked' : '' }} {{ $piece ? 'is-piece' : 'is-hours' }} {{ $errors->has('piece_amounts.'.$person->id) ? 'is-missing-pay' : '' }}"
                    data-employee-id="{{ $person->id }}"
                    data-kind="{{ $piece ? 'piece' : ($person->isHoursSalary() ? 'hours' : 'unset') }}"
                    data-ready="{{ $hoursReadyPerson ? '1' : '0' }}"
                    data-approved-overlap="{{ $isLockedApproved ? '1' : '0' }}"
                    data-base-salary="{{ number_format($baseSalary, 2, '.', '') }}"
                    data-ot-pay="{{ number_format($otPay, 2, '.', '') }}"
                    data-total-pending="{{ number_format($totalPending, 2, '.', '') }}"
                    data-carryover-pending="{{ number_format($carryoverPending, 2, '.', '') }}"
                    data-rent-pending="{{ number_format($defaultRent, 2, '.', '') }}"
                    data-rent-pay="{{ number_format($defaultRent, 2, '.', '') }}"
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
                                @disabled(! $checkboxEnabled)
                            >
                        @else
                            <input type="checkbox" disabled>
                        @endif
                    </td>
                    <td class="sg-code-cell"><b>{{ $person->employee_code }}</b></td>
                    <td class="sg-person-cell">
                        <div class="sg-emp-cell">
                            <span class="sg-emp-name" title="{{ $person->full_name }}">{{ $person->full_name }}</span>
                            @if(($showDepartmentTag ?? false) && $person->department?->name)
                                <span class="sg-dept-pill" title="{{ $person->department->name }}">{{ $person->department->name }}</span>
                            @endif
                            @if($piece)
                                <span class="sg-type-pill is-piece">{{ __('Piece') }}</span>
                            @elseif($person->isHoursSalary())
                                <span class="sg-type-pill is-hours">{{ __('Hours') }}</span>
                            @else
                                <span class="sg-type-pill is-unset">{{ __('Unset') }}</span>
                            @endif
                            @if($draftSaved && ! $isLockedApproved)
                                <span class="sg-draft-tag">{{ __('Draft') }}</span>
                            @endif
                            @if($isLockedApproved)
                                <span class="sg-approved-lock-pill" title="{{ __('Already approved salary exists for :dates', ['dates' => $approvedOverlap['label']]) }}">
                                    {{ __('Approved') }}: {{ $approvedOverlap['label'] }}
                                </span>
                            @endif
                        </div>
                        <div class="sg-att-chips sg-att-sub">
                            <span class="sg-chip is-p">P: <b>{{ (int) ($att['present'] ?? 0) }}</b></span>
                            <span class="sg-chip is-a">A: <b>{{ number_format((float) ($att['absent'] ?? 0), 1) }}</b></span>
                            <span class="sg-chip is-l">L: <b>{{ number_format((float) ($att['leave'] ?? 0), 1) }}</b></span>
                            <span class="sg-chip is-h">{{ number_format(((int) ($att['attended_minutes'] ?? 0)) / 60, 1) }}h</span>
                        </div>
                    </td>
                    <td class="sg-base-cell" data-heading="{{ __('Base Salary') }}">
                        @if($piece)
                            <div class="sg-piece-pay">
                                <div class="sg-mini-field is-salary">
                                    <span>{{ __('Salary ₹') }} <em>*</em></span>
                                    <div class="sg-piece-input-row">
                                        <input
                                            class="in sg-mini-in sg-piece-amount @error('piece_amounts.'.$person->id) is-invalid @enderror"
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            max="99999999.99"
                                            aria-label="{{ __('Base salary for :name', ['name' => $person->full_name]) }}"
                                            name="piece_amounts[{{ $person->id }}]"
                                            value="{{ $pieceInputVal }}"
                                            placeholder="{{ __('Add salary ₹') }}"
                                            autocomplete="off"
                                            @disabled($isLockedApproved || ! $allowDraftEdit)
                                        >
                                        @if($allowDraftEdit && $totalPending <= 0 && ! $isLockedApproved)
                                            <button
                                                type="button"
                                                class="sg-draft-btn sg-save-draft-btn"
                                                data-url="{{ $draftUrl }}"
                                                title="{{ __('Save piece salary draft') }}"
                                                aria-label="{{ __('Save draft for :name', ['name' => $person->full_name]) }}"
                                            ><x-i name="pen" :size="12" /></button>
                                        @endif
                                    </div>
                                </div>
                            </div>
                            @error('piece_amounts.'.$person->id)
                                <small class="sg-field-err">{{ $message }}</small>
                            @enderror
                        @else
                            @if($person->isHoursSalary() && ! $hoursReadyPerson)
                                <a class="sg-pay-note is-link" href="{{ route('hours-pay.show', $person) }}">{{ __('Salary not set') }}</a>
                            @elseif($person->isHoursSalary())
                                <div class="sg-base-val">₹{{ number_format($baseWithOt, 2) }}</div>
                                <small class="sg-pay-note">
                                    {{ __('Monthly') }}: ₹{{ number_format($monthly, 0) }}
                                    @if($otMinutes > 0 || $otPay > 0)
                                        <span class="sg-pos">{{ __('OT') }} +₹{{ number_format($otPay, 2) }} ({{ $otLabel }})</span>
                                    @endif
                                    @if($cutoff > 0)
                                        <span class="sg-neg">{{ __('Cut') }} -₹{{ number_format($cutoff, 0) }}</span>
                                    @endif
                                </small>
                            @else
                                <small class="sg-pay-note">{{ $payNote }}</small>
                            @endif
                        @endif
                    </td>
                    <td class="sg-rent-cell" data-heading="{{ __('Rent (+)') }}">
                        @if($rentPending > 0)
                            <div class="sg-rent-box is-readonly">
                                <div class="sg-rent-wrap">
                                    <span class="sg-rent-ro sg-pos">+ ₹{{ number_format($activeRent, 2) }}</span>
                                    <button type="button" class="sg-i sg-adv-info-btn" aria-label="{{ __('Rent details for :name', ['name' => $person->full_name]) }}">i
                                        <span class="sg-tipbox" hidden>
                                            <b>{{ $person->full_name }} · {{ __('Month-wise rent') }}</b>
                                            <span class="sg-tiprow">
                                                <span>{{ __('Active rate') }}</span>
                                                <em>₹{{ number_format($rentRate, 2) }} / {{ __('mo') }}</em>
                                            </span>
                                            <span class="sg-tiprow">
                                                <span>{{ __('Total unpaid months') }} ({{ count($rentItems) }})</span>
                                                <em class="sg-pos">+ ₹{{ number_format($rentPending, 2) }}</em>
                                            </span>
                                            @foreach($rentItems as $rItem)
                                                <div class="sg-tip-adv-item">
                                                    <div class="sg-tip-adv-top">
                                                        <b>{{ $rItem['label'] }}</b>
                                                        <span class="sg-tip-tag {{ $rItem['scope'] === 'arrears' ? 'is-prev' : 'is-range' }}">
                                                            {{ $rItem['scope'] === 'arrears' ? __('Pending arrears') : __('Current month') }}
                                                        </span>
                                                    </div>
                                                    <div class="sg-tip-adv-nums">
                                                        <span>{{ __('Rate') }}: <b>₹{{ number_format((float) $rItem['rate'], 2) }}</b></span>
                                                        @if((float) $rItem['posted'] > 0)
                                                            <span>{{ __('Paid') }}: <b>₹{{ number_format((float) $rItem['posted'], 2) }}</b></span>
                                                        @endif
                                                        <span class="sg-pos">{{ __('Due') }}: <b>+₹{{ number_format((float) $rItem['remaining'], 2) }}</b></span>
                                                    </div>
                                                </div>
                                            @endforeach
                                        </span>
                                    </button>
                                </div>
                                <small class="sg-pay-note">
                                    {{ count($rentItems) }} {{ \Illuminate\Support\Str::plural('mo', count($rentItems)) }}@if($rentArrearsPending > 0) ({{ __('Arrears') }}: ₹{{ number_format($rentArrearsPending, 0) }})@endif
                                </small>
                            </div>
                        @elseif($rentRate > 0)
                            <span class="sg-muted-zero">₹0.00</span>
                            <small class="sg-pay-note">{{ __('Month already paid') }}</small>
                        @else
                            <span class="sg-muted-zero">₹0.00</span>
                        @endif
                    </td>
                    <td class="sg-adv-cell" data-heading="{{ __('Advance') }}">
                        <div class="sg-adv-wrap">
                            @if($totalPending > 0)
                                <span class="sg-adv-red">− ₹{{ number_format($totalPending, 2) }}</span>
                            @else
                                <span class="sg-muted-zero">₹0.00</span>
                            @endif
                            @if($advItems !== [])
                                <button type="button" class="sg-i sg-adv-info-btn" aria-label="{{ __('Advance details for :name', ['name' => $person->full_name]) }}">i
                                    <span class="sg-tipbox" hidden>
                                        <b>{{ $person->full_name }} · {{ __('Open pending advances') }}</b>
                                        <span class="sg-tiprow">
                                            <span>{{ __('Selected dates taken') }} ({{ (int) ($adv['range_count'] ?? 0) }})</span>
                                            <em>₹{{ number_format($periodTaken, 2) }}</em>
                                        </span>
                                        <span class="sg-tiprow">
                                            <span>{{ __('Other open carryover') }} ({{ (int) ($adv['carryover_count'] ?? 0) }})</span>
                                            <em>₹{{ number_format($carryoverPending, 2) }}</em>
                                        </span>
                                        <span class="sg-tiprow">
                                            <span>{{ __('Total pending to deduct') }}</span>
                                            <em class="sg-neg">− ₹{{ number_format($totalPending, 2) }}</em>
                                        </span>
                                        @foreach($advItems as $advItem)
                                            <div class="sg-tip-adv-item">
                                                <div class="sg-tip-adv-top">
                                                    <b>{{ $advItem['date_label'] }} · {{ $advItem['title'] }}</b>
                                                    <span class="sg-tip-tag {{ $advItem['scope'] === 'range' ? 'is-range' : 'is-prev' }}">
                                                        {{ $advItem['scope'] === 'range' ? __('In range') : ($advItem['scope'] === 'open' ? __('Open pending') : __('Carryover pending')) }}
                                                    </span>
                                                </div>
                                                <div class="sg-tip-adv-nums">
                                                    <span>{{ __('Taken') }}: <b>₹{{ number_format((float) $advItem['amount'], 2) }}</b></span>
                                                    @if((float) $advItem['recovered'] > 0)
                                                        <span>{{ __('Paid') }}: <b>₹{{ number_format((float) $advItem['recovered'], 2) }}</b></span>
                                                    @endif
                                                    <span class="sg-neg">{{ __('Pending') }}: <b>₹{{ number_format((float) $advItem['remaining'], 2) }}</b></span>
                                                </div>
                                                <small class="sg-tip-adv-meta">
                                                    {{ __('Added') }}: {{ $advItem['created_by_name'] }} ({{ $advItem['created_by_code'] }}) · {{ $advItem['created_at_label'] }}
                                                </small>
                                                <small class="sg-tip-adv-meta">
                                                    {{ __('Approved') }}: {{ $advItem['approved_by_name'] }} ({{ $advItem['approved_by_code'] }}) · {{ $advItem['approved_at_label'] }}
                                                </small>
                                                @foreach($advItem['posted_history'] ?? [] as $post)
                                                    <small class="sg-tip-adv-meta is-post">
                                                        {{ $post['sheet_title'] }} ({{ $post['period'] }}): −₹{{ number_format((float) $post['amount'], 2) }} · {{ __('left') }} ₹{{ number_format((float) $post['closing'], 2) }}
                                                    </small>
                                                @endforeach
                                            </div>
                                        @endforeach
                                    </span>
                                </button>
                            @endif
                        </div>
                        @if($periodTaken > 0 && $carryoverPending > 0)
                            <small class="sg-adv-split">{{ __('Dates') }}: ₹{{ number_format($periodTaken, 0) }} · {{ __('Prev') }}: ₹{{ number_format($carryoverPending, 0) }}</small>
                        @elseif($carryoverPending > 0)
                            <small class="sg-adv-split">{{ __('Open pending carryover') }}</small>
                        @elseif($periodTaken > 0 && $totalPending > 0)
                            <small class="sg-adv-split">{{ $adv['range_count'] }} {{ \Illuminate\Support\Str::plural('advance', (int) $adv['range_count']) }} {{ __('in dates') }}</small>
                        @endif
                    </td>
                    <td class="sg-deduct-cell" data-heading="{{ __('Deduction') }}">
                        @if($totalPending > 0)
                            <div class="sg-deduct-box">
                                <div class="sg-deduct-input-row">
                                    <input
                                        class="in sg-mini-in sg-deduct-in"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        max="{{ number_format($totalPending, 2, '.', '') }}"
                                        aria-label="{{ __('Deduction for :name', ['name' => $person->full_name]) }}"
                                        name="advance_deductions[{{ $person->id }}]"
                                        value="{{ number_format($activeDeduction, 2, '.', '') }}"
                                        autocomplete="off"
                                        @disabled($isLockedApproved || ! $allowDraftEdit)
                                    >
                                    @if($allowDraftEdit && ! $isLockedApproved)
                                        <button
                                            type="button"
                                            class="sg-draft-btn sg-save-draft-btn"
                                            data-url="{{ $draftUrl }}"
                                            title="{{ __('Save deduction draft') }}"
                                            aria-label="{{ __('Save deduction draft for :name', ['name' => $person->full_name]) }}"
                                        ><x-i name="pen" :size="12" /></button>
                                    @endif
                                    <button
                                        type="button"
                                        class="sg-i sg-draft-info-btn"
                                        aria-label="{{ __('Draft edit history for :name', ['name' => $person->full_name]) }}"
                                        @if($draftEvents === []) hidden @endif
                                    >i
                                        <span class="sg-tipbox sg-draft-tipbox" hidden>
                                            <b>{{ $person->full_name }} · {{ __('Draft audit log') }}</b>
                                            @if($draftEditor)
                                                <small class="sg-tip-adv-meta">
                                                    {{ __('Latest save') }}: {{ $draftEditor['name'] }} ({{ $draftEditor['code'] }}) · {{ $draftEditor['at'] }}
                                                </small>
                                            @endif
                                            @foreach($draftEvents as $evt)
                                                <div class="sg-tip-adv-item">
                                                    <div class="sg-tip-adv-top">
                                                        <b>{{ $evt['editor_name'] }} ({{ $evt['editor_code'] }})</b>
                                                        <span class="sg-tip-tag is-range">{{ $evt['edited_at_label'] }}</span>
                                                    </div>
                                                    @if($evt['new_deduction'] !== null)
                                                        <div class="sg-tip-adv-nums">
                                                            <span>{{ __('Deduction') }}: ₹{{ number_format((float) ($evt['old_deduction'] ?? 0), 2) }} → <b>₹{{ number_format((float) $evt['new_deduction'], 2) }}</b></span>
                                                        </div>
                                                    @endif
                                                    @if($evt['new_piece_amount'] !== null)
                                                        <div class="sg-tip-adv-nums">
                                                            <span>{{ __('Piece pay') }}: <b>₹{{ number_format((float) $evt['new_piece_amount'], 2) }}</b></span>
                                                        </div>
                                                    @endif
                                                </div>
                                            @endforeach
                                        </span>
                                    </button>
                                </div>
                                <div class="sg-deduct-presets">
                                    <button type="button" class="sg-preset-btn" data-deduct-preset="{{ number_format($totalPending, 2, '.', '') }}" @disabled($isLockedApproved || ! $allowDraftEdit)>{{ __('Full') }}</button>
                                    @if($carryoverPending > 0 && $periodPending > 0)
                                        <button type="button" class="sg-preset-btn" data-deduct-preset="{{ number_format($carryoverPending, 2, '.', '') }}" @disabled($isLockedApproved || ! $allowDraftEdit)>{{ __('Prev') }} ₹{{ number_format($carryoverPending, 0) }}</button>
                                    @endif
                                    <button type="button" class="sg-preset-btn" data-deduct-preset="0.00" @disabled($isLockedApproved || ! $allowDraftEdit)>0</button>
                                </div>
                                <small class="sg-deduct-left">{{ __('Left') }}: <b class="js-row-adv-left">₹{{ number_format($remainingAfterCut, 2) }}</b></small>
                            </div>
                        @else
                            <div class="sg-deduct-empty-row">
                                <span class="sg-muted-zero">₹0.00</span>
                                <button
                                    type="button"
                                    class="sg-i sg-draft-info-btn"
                                    aria-label="{{ __('Draft edit history for :name', ['name' => $person->full_name]) }}"
                                    @if($draftEvents === []) hidden @endif
                                >i
                                    <span class="sg-tipbox sg-draft-tipbox" hidden>
                                        <b>{{ $person->full_name }} · {{ __('Draft audit log') }}</b>
                                        @foreach($draftEvents as $evt)
                                            <div class="sg-tip-adv-item">
                                                <div class="sg-tip-adv-top">
                                                    <b>{{ $evt['editor_name'] }} ({{ $evt['editor_code'] }})</b>
                                                    <span class="sg-tip-tag is-range">{{ $evt['edited_at_label'] }}</span>
                                                </div>
                                                @if($evt['new_piece_amount'] !== null)
                                                    <div class="sg-tip-adv-nums">
                                                        <span>{{ __('Piece pay') }}: <b>₹{{ number_format((float) $evt['new_piece_amount'], 2) }}</b></span>
                                                    </div>
                                                @endif
                                            </div>
                                        @endforeach
                                    </span>
                                </button>
                            </div>
                        @endif
                    </td>
                    <td class="sg-net-cell" data-heading="{{ __('Net Salary') }}">
                        <span class="sg-net-pill js-row-net {{ $netFormatted['is_negative'] ? 'is-neg' : 'is-pos' }}">
                            {{ $netFormatted['formatted'] }}
                        </span>
                    </td>
                    <td class="sg-view-col">
                        <button
                            type="button"
                            class="btn sm sg-view-btn"
                            aria-label="{{ __('View :name', ['name' => $person->full_name]) }}"
                            data-url="{{ route('salary-sheets.open-employee') }}"
                            data-employee-id="{{ $person->id }}"
                            data-employee-name="{{ $person->full_name }}"
                        ><x-i name="eye" :size="14" /><span>{{ __('View') }}</span></button>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <p class="sg-people-hint">
        {{ __('Hours based') }} ({{ $hoursReady }} ready) start ticked. {{ __('Piece based') }} ({{ $pieceCount }}) can only be ticked once salary ₹ is added. The default deduction includes all unpaid active advances. Use the pen for one employee or Bulk Save Draft for selected visible rows with a piece salary or deduction.
    </p>
@endif
