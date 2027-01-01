    @php
        $person = $line->employee;
        $isPiece = ($line->breakdown['salary_type'] ?? null) === 'piece' || (bool) $person?->isPieceSalary();
        $rs = fn ($value) => \App\Support\SalarySheetMoney::rupees($value);
        $money = fn ($value) => '₹'.number_format((float) $value, 2);
        $otPay = (float) ($line->breakdown['overtime_pay'] ?? 0);
        $rentPay = round((float) $line->rent, 2);
        $rentRows = (array) ($line->breakdown['rents'] ?? []);
        $computedNet = (float) ($line->breakdown['computed_net']
            ?? ((float) $line->earned + $rentPay - (float) $line->deductions - (float) $line->advance + $otPay));
        $netAdjust = $line->breakdown['net_adjustment'] ?? null;
        $attCounts = \App\Support\PayrollMath::lineAttendanceCounts($line);
        $otLabel = $attCounts['ot_label'];
        $isSelfOnly = $selfOnly ?? false;
        $advHist = $advanceHistory ?? [];
        $allAdvances = collect($advHist['advances'] ?? []);
        $advById = $allAdvances->keyBy('id');
        $statusLabels = [
            'pending' => ['label' => __('Pending'), 'badge' => 'wn'],
            'active' => ['label' => __('Approved'), 'badge' => 'ok'],
            'rejected' => ['label' => __('Rejected'), 'badge' => 'er'],
            'completed' => ['label' => __('Deducted'), 'badge' => 'ok'],
            'closed' => ['label' => __('Closed'), 'badge' => ''],
        ];
    @endphp
    <article class="card sg-person-card is-premium" data-line="{{ $line->id }}">
        <header class="sg-person-head is-premium">
            <div class="sg-person-identity">
                @if($person)
                    <x-employee-avatar :employee="$person" :size="48" />
                @endif
                <div class="sg-person-title">
                    <div class="sg-person-name">
                        <h3>{{ $person?->full_name }}</h3>
                        <span class="sg-type-pill {{ $isPiece ? 'is-piece' : 'is-hours' }}">{{ $isPiece ? __('Piece based') : __('Hours based') }}</span>
                    </div>
                    <p>{{ $person?->employee_code }} · {{ $person?->department?->name }} · {{ $person?->employeeType?->name ?: 'No category' }} · Joined {{ $person?->joining_date?->format('d M Y') ?: '—' }}</p>
                    <div class="sg-person-ops mt-2">
                        @if($canExportLine ?? true)
                            <a class="btn sm" href="{{ route('salary-sheets.line.excel', [$sheet, $line]) }}"><x-i name="dl" :size="13" /> Excel</a>
                            <a class="btn sm pr" href="{{ route('salary-sheets.line.pdf', [$sheet, $line]) }}"><x-i name="file" :size="13" /> PDF</a>
                        @elseif($sheet->status === 'approved')
                            <a class="btn sm pr" href="{{ route('salary-sheets.line.pdf', [$sheet, $line]) }}"><x-i name="file" :size="13" /> {{ __('Download PDF') }}</a>
                        @endif
                        @if($sheet->isPending() && ($canAdjustNet ?? false))
                            <button
                                class="btn sm sg-net-edit"
                                type="button"
                                data-url="{{ route('salary-sheets.line.net', [$sheet, $line]) }}"
                                data-name="{{ $person?->full_name }}"
                                data-net="{{ number_format((float) $line->net, 2, '.', '') }}"
                                data-computed="{{ number_format($computedNet, 2, '.', '') }}"
                            ><x-i name="pen" :size="13" /> {{ __('Change net') }}</button>
                        @endif
                    </div>
                </div>
            </div>
            <div class="sg-net is-premium {{ (float) $line->net < 0 ? 'is-neg' : 'is-pos' }}">
                <small>{{ __('Final Net Pay') }}</small>
                <b class="js-net">{{ $rs($line->net) }}</b>
                <span>{{ (float) $line->net < 0 ? __('Advance exceeds salary') : __('Payable amount') }}</span>
            </div>
        </header>

        @if(! $isPiece && (float) $line->monthly_salary <= 0)
            <p class="sg-warn">{{ __('No monthly salary is set for this person. Set it under Hours & pay, then generate the sheet again.') }}</p>
        @endif

        <div class="sg-facts is-premium">
            @if($isPiece)
                <span><small>{{ __('Pay type') }}</small><b>{{ __('Piece based') }}</b></span>
                <span><small>{{ __('Piece salary') }}</small><b>{{ $rs($line->earned) }}</b></span>
            @else
                <span><small>{{ __('Monthly Salary') }}</small><b>{{ $rs($line->monthly_salary) }}</b></span>
                <span><small>{{ __('Hours / Per day') }}</small><b>{{ number_format((float) $line->hours_per_day, 2) }}</b></span>
                <span><small>{{ __('Per Day pay') }}</small><b>{{ $rs($line->hourly_rate) }}</b></span>
                <span><small>{{ __('Total Salary cutoff') }}</small><b class="{{ $attCounts['cutoff'] > 0 ? 'sg-neg' : '' }}">{{ $rs($attCounts['cutoff']) }}</b></span>
                <span><small>{{ __('Total Overtime pay') }} ({{ $otLabel }})</small><b class="{{ $otPay > 0 ? 'sg-pos' : '' }}">{{ $otPay > 0 ? '+' : '' }}{{ $rs($otPay) }}</b></span>
            @endif
            <span><small>{{ __('Present days') }}</small><b>{{ (int) $attCounts['present'] }}</b></span>
            <span><small>{{ __('Total Attended') }}</small><b>{{ $attCounts['worked_label'] }} ({{ number_format($line->attended_minutes / 60, 1) }} h)</b></span>
            <span><small>{{ __('Paid leave') }}</small><b>{{ number_format((float) $line->paid_leave_days, 1) }}</b></span>
            <span><small>{{ __('Unpaid leave') }}</small><b>{{ number_format((float) $line->unpaid_leave_days, 1) }}</b></span>
            <span><small>{{ __('Absence') }}</small><b>{{ number_format((float) $line->absence_days, 1) }}</b></span>
            <span><small>{{ __('Earned') }}</small><b>{{ $rs($line->earned) }}</b></span>
            @if($rentPay > 0)
                <span><small>{{ __('Monthly Rent') }}</small><b class="sg-pos">+{{ $money($rentPay) }}</b></span>
            @endif
            <span><small>{{ __('Advance') }}</small><b class="{{ (float) $line->advance > 0 ? 'sg-neg' : '' }}">{{ (float) $line->advance > 0 ? '−' : '' }}{{ $rs($line->advance) }}</b></span>
            <span><small>{{ __('Deductions') }}</small><b>{{ $rs($line->deductions) }}</b></span>
            <span><small>{{ __('Counted net') }}</small><b class="js-computed {{ $computedNet < 0 ? 'sg-neg' : 'sg-pos' }}">{{ $rs($computedNet) }}</b></span>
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

        @if($rentRows !== [] || $rentPay > 0)
            <div class="sg-adv is-premium">
                <div class="sg-adv-head">
                    <b>{{ __('Month-wise rent included') }} (+{{ $money($rentPay) }})</b>
                    <span>{{ __('Each calendar month is settled once on approval; unpaid absent months accumulate automatically.') }}</span>
                </div>
                @foreach($rentRows as $rItem)
                    <article class="sg-adv-card">
                        <div>
                            <b>{{ $rItem['month_label'] ?? $rItem['rent_month'] }}</b>
                            <small>{{ __('Configured rent') }}: {{ $money($rItem['monthly_rate'] ?? $rItem['amount']) }} / {{ __('month') }}@if(($rItem['scope'] ?? '') === 'arrears') · {{ __('Pending arrears') }}@endif</small>
                        </div>
                        <div class="sg-adv-amt">
                            <span>{{ __('Added') }}</span>
                            <b class="sg-pos">+{{ $money($rItem['amount'] ?? 0) }}</b>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif

        @if(($line->breakdown['advances'] ?? []) !== [])
            <div class="sg-adv is-premium">
                <div class="sg-adv-head">
                    <b>{{ __('Advance recovery') }}</b>
                    <span>{{ __('Outstanding stays until it is recovered on an approved sheet.') }}</span>
                </div>
                @foreach($line->breakdown['advances'] as $item)
                    @php
                        $advModel = ! empty($item['advance_id']) ? $advById->get((int) $item['advance_id']) : null;
                        $creator = $advModel ? \App\Support\PayrollMath::actorSummary($advModel->author, $advModel->created_at) : null;
                        $approver = ($advModel && $advModel->decided_at) ? \App\Support\PayrollMath::actorSummary($advModel->decider, $advModel->decided_at) : null;
                    @endphp
                    <article class="sg-adv-card">
                        <div>
                            <b>{{ $item['title'] ?? $item['name'] }}</b>
                            <small>
                                @if(! empty($item['starts_on'])){{ \Carbon\Carbon::parse($item['starts_on'])->format('d M Y') }} · @endif
                                {{ __('Opening') }} {{ $rs($item['opening'] ?? $item['amount']) }} · {{ __('Default') }} {{ $rs($item['default_amount'] ?? $item['amount']) }}
                            </small>
                            @if($creator || $approver)
                                <small class="sg-adv-actors">
                                    @if($creator)<span>{{ __('Added') }}: {{ $creator['name'] }} ({{ $creator['code'] }})</span>@endif
                                    @if($approver)<span> · {{ __('Approved') }}: {{ $approver['name'] }} ({{ $approver['code'] }})</span>@endif
                                </small>
                            @endif
                        </div>
                        <div class="sg-adv-amt">
                            <span>{{ __('This month') }}</span>
                            <b class="sg-neg">{{ $rs($item['amount'] ?? 0) }}</b>
                            <small>{{ __('Left') }} {{ $rs($item['remaining'] ?? 0) }}</small>
                        </div>
                        @if($sheet->isPending() && ($canEditAdvance ?? false) && ! empty($item['advance_id']))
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

        @if(! ($isSelfOnly ?? false) && isset($draftEvents) && $draftEvents->isNotEmpty())
            <div class="sg-adv is-premium">
                <div class="sg-adv-head">
                    <b>{{ __('Saved table draft audit log') }}</b>
                    <span>{{ __('Changes saved via the pen button on Salary sheets before final approval.') }}</span>
                </div>
                @foreach($draftEvents as $draftEvt)
                    @php
                        $draftActor = \App\Support\PayrollMath::actorSummary($draftEvt->editor, $draftEvt->created_at);
                    @endphp
                    <article class="sg-adv-card">
                        <div>
                            <b>{{ $draftActor['name'] }} ({{ $draftActor['code'] }})</b>
                            <small>{{ $draftActor['at'] }} · {{ $draftEvt->note ?: __('Saved draft') }}</small>
                        </div>
                        <div class="sg-adv-amt">
                            @if($draftEvt->new_deduction !== null)
                                <span>{{ __('Deduction') }}: ₹{{ number_format((float) ($draftEvt->old_deduction ?? 0), 2) }} → <b class="sg-neg">₹{{ number_format((float) $draftEvt->new_deduction, 2) }}</b></span>
                            @endif
                            @if($draftEvt->new_piece_amount !== null)
                                <span>{{ __('Piece pay') }}: <b>₹{{ number_format((float) $draftEvt->new_piece_amount, 2) }}</b></span>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @endif

        @if(($advHist['taken'] ?? 0) > 0)
            <section class="sg-adv-ledger">
                <div class="sg-adv-ledger-head">
                    <div>
                        <h4>{{ __('Advance records & recovery ledger') }}</h4>
                        <p>{{ __('Complete employee advance history with creator/approver IDs, recovered amounts, and open balance.') }}</p>
                    </div>
                    <div class="sg-adv-ledger-kpis">
                        <span class="sg-adv-kpi"><small>{{ __('Taken count') }}</small><b>{{ (int) ($advHist['taken'] ?? 0) }}</b></span>
                        <span class="sg-adv-kpi"><small>{{ __('Total taken') }}</small><b>{{ $money($advHist['received'] ?? 0) }}</b></span>
                        <span class="sg-adv-kpi"><small>{{ __('Recovered') }}</small><b class="sg-pos">{{ $money($advHist['recovered'] ?? 0) }}</b></span>
                        <span class="sg-adv-kpi"><small>{{ __('Remaining') }}</small><b class="{{ (float) ($advHist['outstanding'] ?? 0) > 0 ? 'sg-neg' : '' }}">{{ $money($advHist['outstanding'] ?? 0) }}</b></span>
                        @if($person && ($canViewAdvanceRecords ?? false))
                            <a class="btn sm" href="{{ route('advances.records.show', $person) }}">{{ __('Advance records') }}</a>
                        @endif
                    </div>
                </div>
                <div class="tw">
                    <table class="sg-ledger-table">
                        <thead>
                            <tr>
                                <th>{{ __('Date') }}</th>
                                <th>{{ __('Title') }}</th>
                                <th class="ad-money">{{ __('Taken') }}</th>
                                <th class="ad-money">{{ __('Remaining') }}</th>
                                <th>{{ __('Created / Requested by') }}</th>
                                <th>{{ __('Approved / Decided by') }}</th>
                                <th>{{ __('Status') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                        @foreach($allAdvances as $advItem)
                            @php
                                $advMeta = $statusLabels[$advItem->status] ?? ['label' => ucfirst((string) $advItem->status), 'badge' => ''];
                                $advCreator = \App\Support\PayrollMath::actorSummary($advItem->author, $advItem->created_at);
                                $advApprover = $advItem->decided_at ? \App\Support\PayrollMath::actorSummary($advItem->decider, $advItem->decided_at) : null;
                            @endphp
                            <tr>
                                <td>{{ $advItem->starts_on?->format('d M Y') ?: '—' }}</td>
                                <td data-label="{{ __('Title') }}">
                                    <b>{{ $advItem->title }}</b>
                                    @if($advItem->status === 'rejected' && $advItem->decision_note)
                                        <small class="ad-reason-inline">{{ __('Reason') }}: {{ $advItem->decision_note }}</small>
                                    @endif
                                    @foreach($advItem->recoveries->where('status', 'posted') as $rec)
                                        <small class="ar-deduct">
                                            {{ $rec->sheet?->title ?? 'Sheet' }} ({{ $rec->sheet?->ends_on?->format('M Y') ?? $rec->posted_at?->format('M Y') }})
                                            · −{{ $money($rec->amount) }}
                                            · {{ __('left') }} {{ $money($rec->closing_balance) }}
                                        </small>
                                    @endforeach
                                </td>
                                <td class="ad-money" data-label="{{ __('Taken') }}">{{ $money($advItem->amount) }}</td>
                                <td class="ad-money {{ (float) $advItem->balance > 0 ? 'sg-neg' : '' }}" data-label="{{ __('Remaining') }}">{{ $money($advItem->balance) }}</td>
                                <td class="ad-actor-cell" data-label="{{ __('Created by') }}">
                                    @if($advCreator)
                                        <b>{{ $advCreator['name'] }} <span class="ad-id-chip">{{ $advCreator['code'] }}</span></b>
                                        <small>{{ $advCreator['at'] }}</small>
                                    @else
                                        <span class="ad-muted">—</span>
                                    @endif
                                </td>
                                <td class="ad-actor-cell" data-label="{{ __('Approved by') }}">
                                    @if($advApprover)
                                        <b>{{ $advApprover['name'] }} <span class="ad-id-chip">{{ $advApprover['code'] }}</span></b>
                                        <small>{{ $advApprover['at'] }}</small>
                                    @else
                                        <span class="ad-muted">—</span>
                                    @endif
                                </td>
                                <td data-label="{{ __('Status') }}"><span class="b {{ $advMeta['badge'] }}">{{ $advMeta['label'] }}</span></td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </section>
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

        <div class="sg-grid-section">
            <div class="sg-grid-bar">
                <b>{{ __('Daily attendance & pay timing breakdown') }}</b>
                @if($sheet->isPending() && ($canEditPunch ?? false))
                    <span class="sg-grid-hint">{{ __('Double-click Check-In or Check-Out to edit punch times') }}</span>
                @endif
            </div>
            @include('operations.salary-sheets._grid', ['sheet' => $sheet, 'line' => $line, 'dates' => $dates, 'isPiece' => $isPiece, 'canEditPunch' => $canEditPunch ?? false])
        </div>
    </article>
