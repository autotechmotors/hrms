@php
    $rentPending = (float) $rentInfo['total_pending'];
    $rentRate = (float) $rentInfo['current_rate'];
    $rentArrearsPending = (float) $rentInfo['arrears_pending'];
    $rentItems = $rentInfo['items'];
@endphp
@if($rentPending > 0)
    <div class="sg-rent-box is-readonly">
        <div class="sg-rent-wrap">
            <span class="sg-rent-ro sg-pos">+ ₹{{ number_format($rentPending, 2) }}</span>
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
