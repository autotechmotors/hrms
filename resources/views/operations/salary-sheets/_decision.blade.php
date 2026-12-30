@php
    $badge = match ($sheet->status) {
        'approved' => 'ok',
        'rejected' => 'er',
        default => 'wn',
    };
    $label = match ($sheet->status) {
        'approved' => __('Approved'),
        'rejected' => __('Rejected'),
        default => __('Pending approval'),
    };
@endphp
<section class="card sg-decision is-{{ $sheet->status }}" id="sgDecision">
    <div class="sg-decision-copy">
        <div class="sg-decision-top">
            <span class="b {{ $badge }}">{{ $label }}</span>
            <span class="sg-decision-period">{{ $sheet->starts_on->format('d M Y') }} – {{ $sheet->ends_on->format('d M Y') }}</span>
        </div>
        @if($sheet->status === 'pending')
            <p>{{ $canDecide ? __('Review earned pay, overtime, attendance punches, and advance deductions below before approving or rejecting this salary.') : __('This salary request is waiting for approver / accounts review before payout.') }}</p>
        @elseif($sheet->status === 'approved')
            <p>{{ __('Approved') }}{{ $sheet->decider ? ' '.__('by').' '.$sheet->decider->name : '' }}{{ $sheet->decided_at ? ' '.__('on').' '.$sheet->decided_at->format('d M Y, h:i A') : '' }}.</p>
        @else
            <p>{{ __('Rejected') }}{{ $sheet->decider ? ' '.__('by').' '.$sheet->decider->name : '' }}{{ $sheet->decided_at ? ' '.__('on').' '.$sheet->decided_at->format('d M Y, h:i A') : '' }}.</p>
            @if($sheet->decision_note)
                <div class="sg-reason"><b>{{ __('Reason') }}.</b> {{ $sheet->decision_note }}</div>
            @endif
        @endif
    </div>
    @if($canDecide && $sheet->status === 'pending')
        <div class="sg-decide">
            <button class="btn pr sg-approve sg-approve-hero" type="button" data-url="{{ route('salary-sheets.approve', $sheet) }}">
                <x-i name="check" :size="15" /> {{ __('Approve') }}
            </button>
            <button class="btn sg-reject sg-reject-hero" type="button" data-url="{{ route('salary-sheets.reject', $sheet) }}">
                <x-i name="x" :size="15" /> {{ __('Reject') }}
            </button>
        </div>
    @endif
</section>
