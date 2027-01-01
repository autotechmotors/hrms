@php
    $periodStart = $period[0];
    $periodEnd = $period[1];
    $periodDatesLabel = $periodStart->format('d M').' – '.$periodEnd->format('d M Y');
    $periodMonthLabel = $periodStart->format('F Y');
@endphp
<div class="sg-mmod-summary">
    <div class="sg-mmod-kpi">
        <span>{{ __('Approved Period') }}</span>
        <b>{{ $periodDatesLabel }} ({{ (int) $periodStart->daysInMonth }}d)</b>
    </div>
    <div class="sg-mmod-kpi">
        <span>{{ __('Records / People') }}</span>
        <b>{{ (int) $summary['cycles'] }} / {{ (int) $summary['count'] }}</b>
    </div>
    <div class="sg-mmod-kpi">
        <span>{{ __('Earned + OT + Rent') }}</span>
        <b>₹{{ number_format((float) $summary['earned'] + (float) $summary['ot_pay'] + (float) ($summary['rent'] ?? 0), 2) }}</b>
    </div>
    <div class="sg-mmod-kpi">
        <span>{{ __('Advance Cut / Net') }}</span>
        <b>
            <span class="sg-neg">−₹{{ number_format((float) $summary['advance'], 2) }}</span>
            ·
            <span class="sg-pos">₹{{ number_format((float) $summary['net'], 2) }}</span>
        </b>
    </div>
</div>

@if($lines->isEmpty())
    <p class="sg-empty">{{ __('No approved salary records match this selection for :month.', ['month' => $periodMonthLabel]) }}</p>
@else
    <div class="tw sg-mmod-tw">
        <table class="sg-table sg-mmod-table">
            <thead>
            <tr>
                <th>{{ __('ID') }}</th>
                <th>{{ __('Employee') }}</th>
                <th>{{ __('Salary Dates') }}</th>
                <th>{{ __('Payable') }}</th>
                <th>{{ __('Advance') }}</th>
                <th>{{ __('Net Pay') }}</th>
                <th>{{ __('Actions') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach($lines as $line)
                @php
                    $emp = $line->employee;
                    $sheet = $line->sheet;
                    $otPay = round((float) ($line->breakdown['overtime_pay'] ?? 0), 2);
                    $rentPay = round((float) $line->rent, 2);
                    $payable = round((float) $line->earned + $otPay + $rentPay, 2);
                    $fmtNet = \App\Support\PayrollMath::formatSignedRupees((float) $line->net);
                    $periodText = ($sheet?->starts_on?->format('d M') ?? '—').' – '.($sheet?->ends_on?->format('d M') ?? '—');
                @endphp
                <tr>
                    <td class="sg-code-cell"><b>{{ $emp?->employee_code ?? '—' }}</b></td>
                    <td>
                        <div class="sg-emp-cell">
                            <span>{{ $emp?->full_name ?? '—' }}</span>
                            @if($emp?->department?->name)
                                <span class="sg-dept-pill">{{ $emp->department->name }}</span>
                            @endif
                            @if($emp?->isPieceSalary())
                                <span class="sg-type-pill is-piece">{{ __('Piece') }}</span>
                            @elseif($emp?->isHoursSalary())
                                <span class="sg-type-pill is-hours">{{ __('Hours') }}</span>
                            @endif
                        </div>
                    </td>
                    <td><small class="sg-m-dates">{{ $periodText }}</small></td>
                    <td>₹{{ number_format($payable, 2) }}</td>
                    <td>
                        @if((float) $line->advance > 0)
                            <span class="sg-adv-red">− ₹{{ number_format((float) $line->advance, 2) }}</span>
                        @else
                            <span class="sg-muted-zero">₹0.00</span>
                        @endif
                    </td>
                    <td>
                        <span class="sg-net-pill {{ $fmtNet['is_negative'] ? 'is-neg' : 'is-pos' }}">
                            {{ $fmtNet['formatted'] }}
                        </span>
                    </td>
                    <td>
                        <div class="sg-act">
                            <a class="btn sm" href="{{ route('salary-sheets.show', $line->salary_sheet_id) }}">
                                <x-i name="eye" :size="14" /> {{ __('Sheet') }}
                            </a>
                            @if($isSuperAdmin ?? false)
                                <button
                                    type="button"
                                    class="btn sm er sg-month-line-del"
                                    data-url="{{ route('salary-sheets.month.line.destroy', [$month, $line->id]) }}"
                                    data-name="{{ ($emp?->full_name ?? 'Employee').' ('.$periodText.')' }}"
                                ><x-i name="trash" :size="14" /> {{ __('Delete') }}</button>
                            @endif
                        </div>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
