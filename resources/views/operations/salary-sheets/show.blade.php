@extends('layouts.app')
@section('title', $sheet->title)
@section('content')
    @php
        $dates = [];
        $cursor = $sheet->starts_on->copy();
        while ($cursor->lte($sheet->ends_on)) {
            $dates[] = $cursor->toDateString();
            $cursor->addDay();
        }
        $earned = (float) $sheet->lines->sum('earned');
        $rent = (float) $sheet->lines->sum('rent');
        $advance = (float) $sheet->lines->sum('advance');
        $deductions = (float) $sheet->lines->sum('deductions');
        $net = (float) $sheet->lines->sum('net');
    @endphp

    @php
        $backHref = $returnTo ?? route('salary-sheets.index');
    @endphp
    <div class="ph sg-show-head">
        <div>
            <x-back :href="$backHref" :label="($selfOnly ?? false) ? __('My salary sheets') : __('Salary sheets')" data-prefer-href="1" />
            <div class="sg-title">
                <h1>{{ $sheet->title }}</h1>
                @unless($selfOnly ?? false)
                    @include('operations.salary-sheets._help', ['id' => 'sgSheetHelp', 'wide' => true])
                @endunless
            </div>
            <p class="sg-show-sub">{{ $sheet->starts_on->format('d M Y') }} – {{ $sheet->ends_on->format('d M Y') }} · {{ $sheet->lines->count() }} {{ $sheet->lines->count() === 1 ? 'person' : 'people' }}</p>
        </div>
        <div class="sg-ops" id="sgShowOps">
            <a class="btn" href="{{ $backHref }}" data-back data-prefer-href="1"><x-i name="back" :size="14" /> {{ __('Back') }}</a>
            <a class="btn" href="{{ $backHref }}">{{ ($selfOnly ?? false) ? __('My salary sheets') : __('Salary sheets') }}</a>
            @if(($selfOnly ?? false) && $sheet->lines->first())
                <a class="btn pr" href="{{ route('salary-sheets.line.pdf', [$sheet, $sheet->lines->first()]) }}"><x-i name="file" :size="14" /> {{ __('Download PDF') }}</a>
            @endif
            @if($canExportSheet ?? true)
                <a class="btn" href="{{ route('salary-sheets.excel', $sheet) }}">Excel</a>
                <a class="btn pr" href="{{ route('salary-sheets.pdf', $sheet) }}">PDF</a>
            @endif
            @if(! ($selfOnly ?? false) && in_array($sheet->status, ['approved', 'pending'], true) && auth()->user()->hasAnyPermission(['salary_slips.view', 'salary_slips.export', 'salary.manage', 'salary.decide']))
                <a class="btn" href="{{ route('salary-slips.index', ['salary_sheet_id' => $sheet->id]) }}">{{ __('Salary slips') }}</a>
            @endif
            @if(($canExportSheet ?? true) && $sheet->status === 'approved')
                <a class="btn ok sg-payout-btn" href="{{ route('salary-sheets.payout-excel', $sheet) }}"><x-i name="dl" :size="14" /> {{ __('Payout Excel') }}</a>
                @if($canPrepareBank ?? false)
                    <a class="btn sg-bank-btn" href="{{ route('bank.index', ['salary_sheet_id' => $sheet->id]) }}">{{ __('Prepare bank file') }}</a>
                @endif
            @endif
            @if($canDelete ?? false)
                <form class="sg-del" method="post" action="{{ route('salary-sheets.destroy', $sheet) }}" data-confirm="{{ __('Delete “:title”? This cannot be undone.', ['title' => $sheet->title]) }}">
                    @csrf
                    @method('delete')
                    <button class="btn er" type="submit" title="{{ __('Delete') }}" aria-label="{{ __('Delete') }}"><x-i name="trash" :size="14" /> {{ __('Delete') }}</button>
                </form>
            @endif
        </div>
    </div>

    @include('operations.salary-sheets._decision')

    @if(!empty($stale))
        <div class="sg-alert-inline" id="sgStale" role="status">
            {{ __('Needs regenerate.') }}
            {{ __('This approved sheet stays frozen.') }}
            {{ trans_choice(':count person would change if counted again.|:count people would change if counted again.', $stale['people'], ['count' => $stale['people']]) }}
            @if(!empty($stale['names']))
                {{ implode(', ', $stale['names']) }}{{ $stale['people'] > count($stale['names']) ? '…' : '' }}.
            @endif
            {{ __('Generate a new sheet after a rule change such as early overtime.') }}
        </div>
    @endif

    @php $rs = fn ($value) => \App\Support\SalarySheetMoney::rupees($value); @endphp
    <div class="sg-stats g {{ $rent > 0 ? 'c5' : 'c4' }}">
        <div class="card kp"><small>{{ __('Earned') }}</small><b data-stat="earned">{{ $rs($earned) }}</b><span>{{ __('Day pay after salary cutoff') }}</span></div>
        @if($rent > 0)
            <div class="card kp"><small>{{ __('Monthly Rent') }}</small><b class="sg-pos" data-stat="rent">+{{ $rs($rent) }}</b><span>{{ __('Added month-wise rent allowance') }}</span></div>
        @endif
        <div class="card kp"><small>{{ __('Advances') }}</small><b data-stat="advance">{{ $rs($advance) }}</b><span>{{ __('Recovery planned on this sheet') }}</span></div>
        <div class="card kp"><small>{{ __('Other deductions') }}</small><b data-stat="deductions">{{ $rs($deductions) }}</b><span>{{ __('Advances are the deduction') }}</span></div>
        <div class="card kp"><small>{{ __('Net') }}</small><b data-stat="net">{{ $rs($net) }}</b><span>{{ __('Earned plus rent minus advances & deductions') }}</span></div>
    </div>

    <div id="sgLinesWrap">
        @foreach($sheet->lines as $line)
            @include('operations.salary-sheets._line', [
                'sheet' => $sheet,
                'line' => $line,
                'dates' => $dates,
                'advanceHistory' => $advanceHistories[(int) $line->employee_id] ?? [],
                'draftEvents' => ($draftEventsByEmployee ?? collect())->get((int) $line->employee_id) ?? collect(),
                'canViewAdvanceRecords' => $canViewAdvanceRecords ?? false,
                'canAdjustNet' => $canAdjustNet ?? false,
                'canEditAdvance' => $canEditAdvance ?? false,
                'canEditPunch' => $canEditPunch ?? false,
                'canExportLine' => ! ($selfOnly ?? false),
                'selfOnly' => $selfOnly ?? false,
            ])
        @endforeach
    </div>
    @unless($selfOnly ?? false)
        @include('operations.salary-sheets._reject')
        @include('operations.salary-sheets._advance-modal')

    <div class="modal fade" id="sgPunchModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-sm">
            <form class="modal-content" id="sgPunchForm">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="sgPunchTitle">{{ __('Check-In') }}</h5>
                        <p class="sg-modal-sub" id="sgPunchSub">{{ __('Edit the time for this date') }}</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body">
                    <div class="sg-punch-time">
                        <label>
                            <span>{{ __('Hour') }}</span>
                            <input class="in form-control" type="number" name="hour" min="1" max="12" inputmode="numeric" required>
                        </label>
                        <span class="sg-punch-colon">:</span>
                        <label>
                            <span>{{ __('Minute') }}</span>
                            <input class="in form-control" type="number" name="minute" min="0" max="59" inputmode="numeric" required>
                        </label>
                        <label>
                            <span>{{ __('AM / PM') }}</span>
                            <select class="in form-control" name="ap" required>
                                <option>AM</option>
                                <option>PM</option>
                            </select>
                        </label>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                    <button type="submit" class="btn pr">{{ __('Save') }}</button>
                </div>
            </form>
        </div>
    </div>

    <div class="modal fade" id="sgNetModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="sgNetForm">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title">Change net pay</h5>
                        <p class="sg-modal-sub" id="sgNetName">One person only. A reason is required.</p>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body">
                    <p class="sg-modal-hint">Counted net: <b id="sgNetCounted">—</b>. Overtime and advances stay as counted. Only this person’s final net changes.</p>
                    <label class="d-block mb-3">
                        <span>New net pay</span>
                        <input class="in form-control" type="number" name="net" min="0" step="0.01" required>
                    </label>
                    <label class="d-block">
                        <span>Reason</span>
                        <textarea class="in form-control" name="reason" rows="3" minlength="3" maxlength="500" required placeholder="{{ __('Why this net pay is different') }}"></textarea>
                    </label>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn pr">Save net pay</button>
                </div>
            </form>
        </div>
    </div>
    @endunless
@endsection

@push('scripts')
    @include('operations.salary-sheets._tip-script')
    @unless($selfOnly ?? false)
        @include('operations.salary-sheets._decide-script')
        @include('operations.salary-sheets._advance-script')
        @include('operations.salary-sheets._punch-script')
    @endunless
@endpush
