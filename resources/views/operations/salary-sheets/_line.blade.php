    @php
        $person = $line->employee;
        $isPiece = ($line->breakdown['salary_type'] ?? null) === 'piece' || (bool) $person?->isPieceSalary();
        $computedNet = (float) ($line->breakdown['computed_net']
            ?? ((float) $line->earned - (float) $line->deductions - (float) $line->advance + (float) ($line->breakdown['overtime_pay'] ?? 0)));
        $netAdjust = $line->breakdown['net_adjustment'] ?? null;
    @endphp
    <article class="card sg-person-card" data-line="{{ $line->id }}">
        <header class="sg-person-head">
            <div class="sg-person-title">
                <div class="sg-person-name">
                    <h3>{{ $person?->full_name }}</h3>
                    <span class="sg-type-pill {{ $isPiece ? 'is-piece' : 'is-hours' }}">{{ $isPiece ? __('Piece based') : __('Hours based') }}</span>
                    <div class="sg-person-ops">
                        @if($canExportLine ?? true)
                        <a class="btn sm" href="{{ route('salary-sheets.line.excel', [$sheet, $line]) }}">Excel</a>
                        <a class="btn sm pr" href="{{ route('salary-sheets.line.pdf', [$sheet, $line]) }}">PDF</a>
                        @endif
                        @if($sheet->isPending() && ($canAdjustNet ?? false))
                            <button
                                class="btn sm sg-net-edit"
                                type="button"
                                data-url="{{ route('salary-sheets.line.net', [$sheet, $line]) }}"
                                data-name="{{ $person?->full_name }}"
                                data-net="{{ number_format((float) $line->net, 2, '.', '') }}"
                                data-computed="{{ number_format($computedNet, 2, '.', '') }}"
                            >Change net</button>
                        @endif
                    </div>
                </div>
                <p>{{ $person?->employee_code }} · {{ $person?->department?->name }} · {{ $person?->employeeType?->name ?: 'No category' }} · Joined {{ $person?->joining_date?->format('d M Y') ?: '—' }}</p>
            </div>
            <div class="sg-net">
                <small>Net pay</small>
                    <b class="js-net">{{ \App\Support\SalarySheetMoney::rupees($line->net) }}</b>
            </div>
        </header>

        @if(! $isPiece && (float) $line->monthly_salary <= 0)
            <p class="sg-warn">No monthly salary is set for this person. Set it under Hours &amp; pay, then generate the sheet again.</p>
        @endif

        @php $rs = fn ($value) => \App\Support\SalarySheetMoney::rupees($value); @endphp
        <div class="sg-facts">
            @if($isPiece)
                <span><small>{{ __('Pay type') }}</small><b>{{ __('Piece based') }}</b></span>
                <span><small>{{ __('Piece salary') }}</small><b>{{ $rs($line->earned) }}</b></span>
            @else
                <span><small>{{ __('Monthly Salary') }}</small><b>{{ $rs($line->monthly_salary) }}</b></span>
                <span><small>{{ __('Hours / Per day') }}</small><b>{{ number_format((float) $line->hours_per_day, 2) }}</b></span>
                <span><small>{{ __('Per Day pay') }}</small><b>{{ $rs($line->hourly_rate) }}</b></span>
                <span><small>{{ __('Total Salary cutoff') }}</small><b>{{ $rs($line->breakdown['cutoff'] ?? 0) }}</b></span>
                <span><small>{{ __('Total Overtime pay') }}</small><b>{{ $rs($line->breakdown['overtime_pay'] ?? 0) }}</b></span>
            @endif
            <span><small>{{ __('Total Attended') }}</small><b>{{ number_format($line->attended_minutes / 60, 2) }} h</b></span>
            <span><small>{{ __('Paid leave') }}</small><b>{{ number_format((float) $line->paid_leave_days, 1) }}</b></span>
            <span><small>{{ __('Unpaid leave') }}</small><b>{{ number_format((float) $line->unpaid_leave_days, 1) }}</b></span>
            <span><small>{{ __('Absence') }}</small><b>{{ number_format((float) $line->absence_days, 1) }}</b></span>
            <span><small>{{ __('Earned') }}</small><b>{{ $rs($line->earned) }}</b></span>
            <span><small>{{ __('Advance') }}</small><b>{{ $rs($line->advance) }}</b></span>
            <span><small>{{ __('Deductions') }}</small><b>{{ $rs($line->deductions) }}</b></span>
            <span><small>{{ __('Counted net') }}</small><b class="js-computed">{{ $rs($computedNet) }}</b></span>
        </div>

        <div class="sg-net-note js-net-note" @if(! $netAdjust) hidden @endif>
            @if($netAdjust)
                Net changed from ₹{{ number_format((float) $netAdjust['from'], 2) }} to ₹{{ number_format((float) $netAdjust['to'], 2) }}
                ({{ ((float) $netAdjust['delta'] >= 0 ? '+' : '') . number_format((float) $netAdjust['delta'], 2) }}).
                Reason: {{ $netAdjust['reason'] }}
            @endif
        </div>

        @if(($line->breakdown['deductions'] ?? []) !== [])
            <ul class="sg-breaks">
                @foreach($line->breakdown['deductions'] ?? [] as $item)
                    <li>{{ $item['name'] }} <b>₹{{ number_format((float) $item['amount'], 2) }}</b></li>
                @endforeach
            </ul>
        @endif

        @if(($line->breakdown['advances'] ?? []) !== [])
            <div class="sg-adv">
                <div class="sg-adv-head">
                    <b>{{ __('Advance recovery') }}</b>
                    <span>{{ __('Outstanding stays until it is recovered on an approved sheet.') }}</span>
                </div>
                @foreach($line->breakdown['advances'] as $item)
                    <article class="sg-adv-card">
                        <div>
                            <b>{{ $item['title'] ?? $item['name'] }}</b>
                            <small>{{ __('Opening') }} {{ $rs($item['opening'] ?? $item['amount']) }} · {{ __('Default') }} {{ $rs($item['default_amount'] ?? $item['amount']) }}</small>
                        </div>
                        <div class="sg-adv-amt">
                            <span>{{ __('This month') }}</span>
                            <b>{{ $rs($item['amount'] ?? 0) }}</b>
                            <small>{{ __('Left') }} {{ $rs($item['remaining'] ?? 0) }}</small>
                        </div>
                        @if($sheet->isPending() && ($canEditAdvance ?? false) && !empty($item['advance_id']))
                            <button
                                class="btn sm sg-adv-edit"
                                type="button"
                                data-url="{{ route('salary-sheets.line.advance', [$sheet, $line]) }}"
                                data-advance="{{ $item['advance_id'] }}"
                                data-name="{{ $person?->full_name }}"
                                data-title="{{ $item['title'] ?? $item['name'] }}"
                                data-opening="{{ number_format((float) ($item['opening'] ?? 0), 2, '.', '') }}"
                                data-default="{{ number_format((float) ($item['default_amount'] ?? $item['amount']), 2, '.', '') }}"
                                data-amount="{{ number_format((float) ($item['amount'] ?? 0), 2, '.', '') }}"
                                data-month="{{ $sheet->starts_on->format('F Y') }}"
                            >{{ __('Edit deduction') }}</button>
                        @endif
                        @if(!empty($item['reason']))
                            <p class="sg-adv-reason">{{ __('Reason') }}: {{ $item['reason'] }}</p>
                        @endif
                    </article>
                @endforeach
            </div>
        @endif

        @if((float) $line->net < 0 || !empty($line->breakdown['advance_review']))
            <p class="sg-warn sg-adv-warn">
                {{ __('Gross / earned') }} {{ $rs($line->earned) }}
                · {{ __('Advance deduction') }} {{ $rs($line->advance) }}
                · {{ __('Other deductions') }} {{ $rs($line->deductions) }}
                · {{ __('Net payable') }} {{ $rs($line->net) }}.
                {{ __('Advance deduction exceeds the payable salary by :amount. Review the recovery amount before approving payroll.', ['amount' => $rs(abs(min(0, (float) $line->net)))]) }}
            </p>
        @endif

        {{-- Cutoff and overtime tables are now rows in the day grid below (sessions, cutoff, OT, rupees).
           Kept here on purpose, not removed.
        @if(($line->breakdown['cuts'] ?? []) !== [])
            <div class="tw">
                <table class="sg-cuts">
                    <thead>
                    <tr>
                        <th>{{ __('Date') }}</th>
                        <th>{{ __('Window') }}</th>
                        <th>{{ __('In') }}</th>
                        <th>{{ __('Out') }}</th>
                        <th>{{ __('Minutes') }}</th>
                        <th>{{ __('Rupees') }}</th>
                        <th>{{ __('Reason') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($line->breakdown['cuts'] as $cut)
                        <tr>
                            <td>{{ \Carbon\Carbon::parse($cut['date'])->format('d M Y') }}</td>
                            <td>{{ $cut['window'] }}</td>
                            <td>{{ $cut['in'] ?: '—' }}</td>
                            <td>{{ $cut['out'] ?: '—' }}</td>
                            <td>{{ (int) $cut['minutes'] === 0 && ($cut['reason'] ?? '') === 'absent' ? 'Full day' : (int) $cut['minutes'] }}</td>
                            <td>₹{{ number_format((float) $cut['rupees'], 2) }}</td>
                            <td>{{ $cut['reason'] }}@if(!empty($cut['detail'])) · {{ $cut['detail'] }}@endif</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif

        @php $overtime = $line->breakdown['overtime'] ?? []; @endphp
        @if($overtime !== [])
            <div class="tw">
                <table class="sg-cuts">
                    <thead>
                    <tr>
                        <th colspan="5">Overtime</th>
                    </tr>
                    <tr>
                        <th>Date</th>
                        <th>Shift end</th>
                        <th>Out</th>
                        <th>Extra hours</th>
                        <th>Rupees</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($overtime as $row)
                        <tr>
                            <td>{{ \Carbon\Carbon::parse($row['date'])->format('d M Y') }}</td>
                            <td>{{ $row['end'] }}</td>
                            <td>{{ $row['out'] }}</td>
                            <td>{{ $row['hours'] }}</td>
                            <td>₹{{ number_format((float) $row['rupees'], 2) }}</td>
                        </tr>
                    @endforeach
                    <tr>
                        <td colspan="4"><b>Total</b></td>
                        <td><b>₹{{ number_format((float) ($line->breakdown['overtime_pay'] ?? 0), 2) }}</b></td>
                    </tr>
                    </tbody>
                </table>
            </div>
        @endif
        --}}

        @include('operations.salary-sheets._grid', ['sheet' => $sheet, 'line' => $line, 'dates' => $dates, 'isPiece' => $isPiece, 'canEditPunch' => $canEditPunch ?? false])
    </article>
