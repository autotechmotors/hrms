@php
    $slips = $payload['slips'] ?? [];
    $mode = $payload['mode'] ?? 'single';
    $letterhead = (bool) ($payload['letterhead'] ?? true);
    $stats = $payload['stats'] ?? ['total' => 0, 'from_sheets' => 0, 'from_master' => 0, 'net_total' => 0];
    $selfOnly = $selfOnly ?? false;
    $firstSlip = $slips[0] ?? null;
@endphp

@if($slips === [])
    <div class="ss-preview-empty">
        <x-i name="file" :size="28" />
        <h4>{{ __('Select at least one employee') }}</h4>
        <p>{{ __('Choose a department or search for employees above to preview their salary slip on the company letterhead.') }}</p>
    </div>
@else
    <div class="ss-preview-top">
        <div class="ss-preview-meta">
            <span class="ss-mode-tag">{{ $mode === 'multi' ? __('Multi Month Certificate') : __('Single Month Payslip') }}</span>
            <span class="ss-stat-pill">
                <b>{{ $stats['total'] }}</b> {{ $stats['total'] === 1 ? __('slip') : __('slips') }}
                · {{ __('Total') }} <b>₹{{ number_format((float) $stats['net_total'], 0) }}</b>
            </span>
            @if($mode === 'single')
                <span class="ss-stat-pill">{{ \App\Support\SalarySlipRatio::label() }}</span>
            @endif
            @if($letterhead)
                <span class="ss-lh-tag">{{ __('On AutoTech Letterhead (no duplicate header)') }}</span>
            @endif
            @if(! $selfOnly && ($stats['no_data'] ?? 0) > 0)
                <span class="ss-src-badge is-wn">{{ __(':count with missing salary data', ['count' => $stats['no_data']]) }}</span>
            @endif
            @if(! $selfOnly && ($stats['no_bank'] ?? 0) > 0)
                <span class="ss-src-badge is-wn">{{ __(':count without bank details', ['count' => $stats['no_bank']]) }}</span>
            @endif
        </div>

        <div class="ss-pager" @if(count($slips) <= 1) hidden @endif>
            <button class="btn sm" type="button" id="ssPrevSlip">&larr; {{ __('Prev') }}</button>
            <select class="in ss-jump-select" id="ssSlipJump" data-native aria-label="{{ __('Jump to slip') }}">
                @foreach($slips as $i => $slip)
                    <option value="{{ $i }}">{{ $i + 1 }}/{{ count($slips) }} · {{ $slip['employee']['code'] }} · {{ $slip['employee']['raw_name'] ?? $slip['employee']['name'] }}</option>
                @endforeach
            </select>
            <button class="btn sm" type="button" id="ssNextSlip">{{ __('Next') }} &rarr;</button>
        </div>

        @if(! $selfOnly && count($slips) === 1 && $firstSlip)
            <button class="btn sm" type="button" id="ssToggleAdjust" aria-expanded="false">
                <x-i name="pen" :size="14" /> {{ __('Adjust details') }}
            </button>
        @endif
    </div>

    @if(! $selfOnly && count($slips) === 1 && $firstSlip)
        <div class="ss-adjust-panel" id="ssAdjustPanel" hidden>
            <div class="ss-adjust-head">
                <div>
                    <b>{{ __('Fine-tune before export') }}</b>
                    <small>{{ __('Changes update the preview, PDF, Excel, and Word download immediately without altering saved payroll sheets.') }}</small>
                </div>
                <div class="ss-adjust-btns">
                    <button class="btn sm" type="button" id="ssResetAdjust">{{ __('Reset') }}</button>
                    <button class="btn sm pr" type="button" id="ssApplyAdjust">{{ __('Apply to preview') }}</button>
                </div>
            </div>

            @if($mode === 'single')
                <div class="ss-adjust-grid">
                    <label><span>{{ __('Designation') }}</span><input class="in" type="text" data-ov="designation" value="{{ $firstSlip['employee']['designation'] }}"></label>
                    <label><span>{{ __('Pay Date') }}</span><input class="in" type="date" data-ov="pay_date" value="{{ $firstSlip['period']['pay_date_iso'] }}"></label>
                    <label><span>{{ __('Paid Days') }}</span><input class="in" type="number" step="0.5" min="0" max="31" data-ov="paid_days" value="{{ $firstSlip['period']['paid_days'] }}"></label>
                    <label><span>{{ __('LOP Days') }}</span><input class="in" type="number" step="0.5" min="0" max="31" data-ov="lop_days" value="{{ $firstSlip['period']['lop_days'] }}"></label>
                    <label><span>{{ __('PF A/C Number') }}</span><input class="in" type="text" data-ov="pf_number" value="{{ $firstSlip['employee']['pf_number'] }}"></label>
                    <label><span>{{ __('UAN Number') }}</span><input class="in" type="text" data-ov="uan_number" value="{{ $firstSlip['employee']['uan_number'] }}"></label>
                    <label><span>{{ __('Gross Earnings ₹') }}</span><input class="in" type="number" step="1" min="0" id="ssGrossInput" value="{{ $firstSlip['earnings']['gross'] }}"></label>
                    <label><span>{{ __('Basic Salary ₹') }} ({{ \App\Support\SalarySlipRatio::BASIC }}%)</span><input class="in" type="number" step="1" min="0" data-ov="basic" value="{{ $firstSlip['earnings']['basic'] }}"></label>
                    <label><span>{{ __('Allowances ₹') }} ({{ \App\Support\SalarySlipRatio::ALLOWANCES }}%)</span><input class="in" type="number" step="1" min="0" data-ov="allowances" value="{{ $firstSlip['earnings']['allowances'] }}"></label>
                    <label><span>{{ __('Other Benefits ₹') }} ({{ \App\Support\SalarySlipRatio::OTHER_BENEFITS }}%)</span><input class="in" type="number" step="1" min="0" data-ov="other_benefits" value="{{ $firstSlip['earnings']['other_benefits'] }}"></label>
                    <label><span>{{ __('PF Deduction ₹') }}</span><input class="in" type="number" step="1" min="0" data-ov="pf" value="{{ $firstSlip['deductions']['pf'] }}"></label>
                    <label><span>{{ __('TDS Deduction ₹') }}</span><input class="in" type="number" step="1" min="0" data-ov="tds" value="{{ $firstSlip['deductions']['tds'] }}"></label>
                    <label><span>{{ __('Advance ₹') }}</span><input class="in" type="number" step="1" min="0" data-ov="advance" value="{{ $firstSlip['deductions']['advance'] ?? 0 }}"></label>
                    <label><span>{{ __('Other Deduction ₹') }}</span><input class="in" type="number" step="1" min="0" data-ov="other_deduction" value="{{ $firstSlip['deductions']['other'] }}"></label>
                    <label><span>{{ __('Reimbursement 1 ₹') }}</span><input class="in" type="number" step="1" min="0" data-ov="reimb1" value="{{ $firstSlip['reimbursements']['r1'] }}"></label>
                    <label><span>{{ __('Reimbursement 2 ₹') }}</span><input class="in" type="number" step="1" min="0" data-ov="reimb2" value="{{ $firstSlip['reimbursements']['r2'] }}"></label>
                    <label><span>{{ __('Bank ₹') }}</span><input class="in" type="number" step="1" min="0" data-ov="bank_amount" value="{{ $firstSlip['payment']['bank'] }}"></label>
                    <label><span>{{ __('Cash ₹') }}</span><input class="in" type="number" step="1" min="0" data-ov="cash_amount" value="{{ $firstSlip['payment']['cash'] }}"></label>
                </div>
            @else
                <div class="ss-adjust-grid">
                    <label><span>{{ __('Issue Date') }}</span><input class="in" type="date" data-ov="issue_date" value="{{ $firstSlip['issue_date_iso'] }}"></label>
                    <label><span>{{ __('Designation / Post') }}</span><input class="in" type="text" data-ov="designation" value="{{ $firstSlip['employee']['designation'] }}"></label>
                    <label><span>{{ __('Certificate Period') }}</span><input class="in" type="text" data-ov="duration_text" value="{{ $firstSlip['duration_text'] }}"></label>
                    <label><span>{{ __('Table Heading') }}</span><input class="in" type="text" data-ov="section_heading" value="{{ $firstSlip['section_heading'] }}"></label>
                </div>
                <div class="tw ss-ov-tbl-wrap">
                    <table class="ss-ov-tbl">
                        <thead>
                        <tr>
                            <th>#</th>
                            <th>{{ __('Month') }}</th>
                            <th>{{ __('Cheque/Cash') }}</th>
                            <th>{{ __('Pay Date') }}</th>
                            <th>{{ __('Amount ₹') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($firstSlip['rows'] as $row)
                            <tr data-ym="{{ $row['ym'] }}">
                                <td>{{ $row['sr'] }}</td>
                                <td>{{ $row['month'] }}</td>
                                <td>
                                    <select class="in ss-ov-mode" data-native>
                                        <option value="TRANSFER" @selected($row['mode'] === 'TRANSFER')>TRANSFER</option>
                                        <option value="CASH" @selected($row['mode'] === 'CASH')>CASH</option>
                                        <option value="CHEQUE" @selected($row['mode'] === 'CHEQUE')>CHEQUE</option>
                                    </select>
                                </td>
                                <td><input class="in ss-ov-paydate" type="date" value="{{ $row['pay_date_iso'] }}"></td>
                                <td><input class="in ss-ov-amount" type="number" min="0" step="1" value="{{ $row['amount'] }}"></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>
    @endif

    <div class="ss-paper-stage">
        @foreach($slips as $idx => $slip)
            <div class="ss-paper-wrap" data-slip-index="{{ $idx }}" @if($idx > 0) hidden @endif>
                <div class="ss-paper {{ $letterhead ? 'has-letterhead' : 'plain-paper' }}"
                     @if($letterhead) style="background-image: url('{{ $letterheadUrl }}')" @endif>
                    <div class="ss-paper-safe">
                        @if(($slip['kind'] ?? 'single') === 'multi')
                            @include('operations.salary-slips._multi-sheet', [
                                'slip' => $slip,
                                'showPlainCompany' => ! $letterhead,
                                'company' => $company ?? null,
                            ])
                        @else
                            @include('operations.salary-slips._single-sheet', [
                                'slip' => $slip,
                                'showPlainCompany' => ! $letterhead,
                                'company' => $company ?? null,
                            ])
                        @endif
                    </div>
                </div>
            </div>
        @endforeach
    </div>
@endif
