@if($months->isEmpty())
    <p class="sg-empty">{{ __('No approved monthly salaries yet. Select employees above and click Confirm & Approve to build the monthly register.') }}</p>
@else
    <div class="tw">
        <table class="sg-table sg-monthly-table">
            <thead>
            <tr>
                <th>{{ __('Month & Dates') }}</th>
                <th>{{ __('People') }}</th>
                <th>{{ __('Total Advance') }}</th>
                <th>{{ __('Net Total Pay') }}</th>
                <th>{{ __('Actions') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach($months as $row)
                <tr>
                    <td>
                        <div class="sg-m-month">
                            <b>{{ $row['label'] }}</b>
                            @if($row['is_current_month'])
                                <span class="sg-m-live">{{ __('Live till today') }}</span>
                            @endif
                        </div>
                        <small class="sg-m-dates">
                            {{ $row['dates_label'] }} · {{ $row['days_in_month'] }} {{ __('days') }}
                        </small>
                    </td>
                    <td class="sg-m-people">
                        <span class="sg-m-count">{{ (int) $row['active_count'] }} / {{ (int) $row['approved_people_count'] }}</span>
                    </td>
                    <td class="sg-m-adv">
                        @if((float) $row['total_advance'] > 0)
                            <span class="sg-adv-red">− ₹{{ number_format((float) $row['total_advance'], 2) }}</span>
                        @else
                            <span class="sg-muted-zero">₹0.00</span>
                        @endif
                    </td>
                    <td class="sg-m-net">
                        @php $fmtNet = \App\Support\PayrollMath::formatSignedRupees((float) $row['total_net']); @endphp
                        <span class="sg-net-pill {{ $fmtNet['is_negative'] ? 'is-neg' : 'is-pos' }}">
                            {{ $fmtNet['formatted'] }}
                        </span>
                    </td>
                    <td class="sg-m-actions">
                        <div class="sg-act">
                            <button
                                type="button"
                                class="btn sm sg-month-view-btn"
                                data-month="{{ $row['month'] }}"
                                data-label="{{ $row['label'] }}"
                                data-dates="{{ $row['dates_label'] }} · {{ $row['days_in_month'] }} {{ __('days') }}"
                            ><x-i name="eye" :size="14" /> {{ __('View') }}</button>
                            <a
                                class="btn sm sg-bank-k2k"
                                href="{{ route('salary-sheets.month.kotak', $row['month']) }}"
                            >{{ __('Kotak to Kotak') }}</a>
                            <a
                                class="btn sm sg-bank-k2o"
                                href="{{ route('salary-sheets.month.other', $row['month']) }}"
                            >{{ __('Kotak to Other') }}</a>
                            <a
                                class="btn sm"
                                href="{{ route('salary-sheets.month.payout', $row['month']) }}"
                            >{{ __('Payout Excel') }}</a>
                        </div>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
