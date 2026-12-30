@php
    $canDecide = $canDecide ?? false;
    $canDelete = $canDelete ?? false;
    $selfOnly = $selfOnly ?? false;
    $rs = fn ($value) => \App\Support\SalarySheetMoney::rupees($value);
@endphp
<div class="sg-history" data-live-list="salary-sheets" data-page="{{ $sheets->currentPage() }}" data-last="{{ $sheets->lastPage() }}">
    @if($selfOnly)
        @if($sheets->isEmpty())
            <p class="sg-empty">{{ __('No approved salary record is available for your account yet.') }}</p>
        @else
            <div class="sg-self-grid" data-list-rows>
                @foreach($sheets as $row)
                    @php
                        $ownLine = $row->lines->first();
                        $counts = $ownLine ? \App\Support\PayrollMath::lineAttendanceCounts($ownLine) : [
                            'present' => 0, 'absent' => 0.0, 'total_leave' => 0.0,
                            'worked_label' => '0m', 'ot_label' => '0m', 'ot_pay' => 0.0, 'cutoff' => 0.0,
                        ];
                        $earnedVal = (float) ($ownLine?->earned ?? 0);
                        $advanceVal = (float) ($ownLine?->advance ?? 0);
                        $netVal = (float) ($ownLine?->net ?? $row->lines_sum_net ?? 0);
                        $fmtNet = \App\Support\PayrollMath::formatSignedRupees($netVal);
                        $daysCount = (int) ($row->starts_on->diffInDays($row->ends_on) + 1);
                    @endphp
                    <article class="card sg-self-card" data-sheet-row="{{ $row->id }}">
                        <header class="sg-self-head">
                            <div>
                                <div class="sg-self-badges">
                                    <span class="b ok">{{ __('Approved') }}</span>
                                    <span class="sg-self-days">{{ $daysCount }} {{ __('days') }}</span>
                                </div>
                                <h4>{{ $row->starts_on->format('d M Y') }} – {{ $row->ends_on->format('d M Y') }}</h4>
                                <small>{{ $row->title }}{{ $row->decided_at ? ' · '.__('Approved').' '.$row->decided_at->format('d M Y') : '' }}</small>
                            </div>
                            <div class="sg-net-pill {{ $fmtNet['is_negative'] ? 'is-neg' : 'is-pos' }}">
                                {{ $fmtNet['formatted'] }}
                            </div>
                        </header>

                        <div class="sg-self-kpis">
                            <div class="sg-self-kpi">
                                <small>{{ __('Earned') }}</small>
                                <b>{{ $rs($earnedVal) }}</b>
                            </div>
                            <div class="sg-self-kpi">
                                <small>{{ __('Salary Cutoff') }}</small>
                                <b class="{{ $counts['cutoff'] > 0 ? 'sg-neg' : '' }}">{{ $counts['cutoff'] > 0 ? '−'.$rs($counts['cutoff']) : $rs(0) }}</b>
                            </div>
                            <div class="sg-self-kpi">
                                <small>{{ __('Overtime') }} ({{ $counts['ot_label'] }})</small>
                                <b class="{{ $counts['ot_pay'] > 0 ? 'sg-pos' : '' }}">{{ $counts['ot_pay'] > 0 ? '+'.$rs($counts['ot_pay']) : $rs(0) }}</b>
                            </div>
                            <div class="sg-self-kpi">
                                <small>{{ __('Advance Cut') }}</small>
                                <b class="{{ $advanceVal > 0 ? 'sg-neg' : '' }}">{{ $advanceVal > 0 ? '−'.$rs($advanceVal) : $rs(0) }}</b>
                            </div>
                        </div>

                        <div class="sg-att-chips sg-self-att">
                            <span class="sg-chip is-p">{{ __('Present') }}: <b>{{ (int) $counts['present'] }}</b></span>
                            <span class="sg-chip is-a">{{ __('Absent') }}: <b>{{ number_format((float) $counts['absent'], 1) }}</b></span>
                            <span class="sg-chip is-l">{{ __('Leave') }}: <b>{{ number_format((float) $counts['total_leave'], 1) }}</b></span>
                            <span class="sg-chip is-h">{{ __('Worked') }}: <b>{{ $counts['worked_label'] }}</b></span>
                        </div>

                        <footer class="sg-self-foot">
                            <a class="btn sm" href="{{ route('salary-sheets.show', $row) }}">
                                <x-i name="eye" :size="14" /> {{ __('View full record') }}
                            </a>
                            @if($ownLine)
                                <a class="btn sm pr" href="{{ route('salary-sheets.line.pdf', [$row, $ownLine]) }}">
                                    <x-i name="file" :size="14" /> {{ __('Download PDF') }}
                                </a>
                            @endif
                        </footer>
                    </article>
                @endforeach
            </div>
        @endif
    @else
        <div class="tw">
            <table class="sg-table">
                <thead>
                <tr>
                    <th>{{ __('Sheet') }}</th>
                    <th>{{ __('Dates') }}</th>
                    <th>{{ __('People') }}</th>
                    <th>{{ __('Net') }}</th>
                    <th>{{ __('Status') }}</th>
                    <th class="sg-act">{{ __('Actions') }}</th>
                </tr>
                </thead>
                <tbody data-list-rows>
                @forelse($sheets as $row)
                    <tr data-sheet-row="{{ $row->id }}">
                        @php
                            $badge = match ($row->status) {
                                'approved' => 'ok',
                                'rejected' => 'er',
                                default => 'wn',
                            };
                            $label = match ($row->status) {
                                'approved' => 'Approved',
                                'rejected' => 'Rejected',
                                default => 'Pending',
                            };
                        @endphp
                        <td>
                            <b>{{ $row->title }}</b>
                            <small>{{ $row->created_at?->format('d M Y, H:i') }}</small>
                            @if($row->status === 'rejected' && $row->decision_note)
                                <small>Reason: {{ $row->decision_note }}</small>
                            @endif
                        </td>
                        <td>{{ $row->starts_on->format('d M Y') }} – {{ $row->ends_on->format('d M Y') }}</td>
                        <td>{{ $row->lines_count }}</td>
                        <td class="sg-money">₹{{ number_format((float) $row->lines_sum_net, 2) }}</td>
                        <td><span class="b {{ $badge }}">{{ $label }}</span></td>
                        <td class="sg-act">
                            <div class="sg-ops">
                                @if($canDecide && $row->status === 'pending')
                                    <button class="btn sm pr sg-approve" type="button" data-url="{{ route('salary-sheets.approve', $row) }}">Approve</button>
                                    <button class="btn sm sg-reject" type="button" data-url="{{ route('salary-sheets.reject', $row) }}">Reject</button>
                                @endif
                                <a class="ib" href="{{ route('salary-sheets.show', $row) }}" title="{{ __('View') }}" aria-label="{{ __('View') }}"><x-i name="eye" :size="15" /></a>
                                <a class="ib" href="{{ route('salary-sheets.excel', $row) }}" title="Excel" aria-label="{{ __('Excel') }}"><x-i name="dl" :size="15" /></a>
                                <a class="ib" href="{{ route('salary-sheets.pdf', $row) }}" title="PDF" aria-label="{{ __('PDF') }}"><x-i name="dl" :size="15" /></a>
                                @if($row->status === 'approved')
                                    <a class="btn sm sg-payout-btn" href="{{ route('salary-sheets.payout-excel', $row) }}" title="{{ __('Bank Payout Excel (Account & Approved Net)') }}" aria-label="{{ __('Payout Excel') }}">
                                        <x-i name="dl" :size="14" /> {{ __('Payout Excel') }}
                                    </a>
                                    @if(auth()->user()->hasPermission('bank.view') || auth()->user()->hasPermission('payments.release') || auth()->user()->hasPermission('bank_accounts.manage'))
                                        <a class="btn sm sg-bank-btn" href="{{ route('bank.index', ['salary_sheet_id' => $row->id]) }}">{{ __('Prepare bank file') }}</a>
                                    @endif
                                @endif
                                @if($canDelete)
                                    <form class="sg-del" method="post" action="{{ route('salary-sheets.destroy', $row) }}" data-confirm="{{ __('Delete “:title”? This cannot be undone.', ['title' => $row->title]) }}">
                                        @csrf
                                        @method('delete')
                                        <button class="ib er" type="submit" title="{{ __('Delete') }}" aria-label="{{ __('Delete') }}"><x-i name="trash" :size="15" /></button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr data-list-empty>
                        <td colspan="6" class="sg-empty">No salary request matches this list.</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    @endif
    @include('partials.list-footer', ['paginator' => $sheets])
</div>
