@php
    $money = fn ($value) => '₹'.number_format((float) $value, 2);
    $adv = $advance_partition ?? ['period_taken' => 0, 'period_pending' => 0, 'carryover_pending' => 0, 'total_pending' => 0, 'items' => []];
    $periodText = $sheet->starts_on->format('d M Y').' – '.$sheet->ends_on->format('d M Y');
@endphp
<div class="sg-preview-emp" data-preview-employee="{{ $line->employee_id }}">
    <div class="sg-preview-banner">
        <div>
            <small>{{ __('Attendance & Pay Timing Preview') }}</small>
            <strong>{{ $periodText }}</strong>
        </div>
        <div class="sg-preview-pills">
            <span>{{ __('Period advances') }}: <b>{{ $money($adv['period_taken'] ?? 0) }}</b></span>
            <span>{{ __('Prev carryover pending') }}: <b>{{ $money($adv['carryover_pending'] ?? 0) }}</b></span>
            <span>{{ __('Total pending') }}: <b>{{ $money($adv['total_pending'] ?? 0) }}</b></span>
        </div>
    </div>

    @include('operations.salary-sheets._line', [
        'sheet' => $sheet,
        'line' => $line,
        'dates' => $dates,
        'canAdjustNet' => false,
        'canEditAdvance' => false,
        'canEditPunch' => false,
        'canExportLine' => false,
    ])

    @if(! empty($adv['items']))
        <section class="card sg-prev-adv-card">
            <header>
                <div>
                    <h4>{{ __('Advance history & creator / approver details') }}</h4>
                    <p>{{ __('Every approved advance in the selected date range and carried-over pending balance.') }}</p>
                </div>
            </header>
            <div class="tw">
                <table>
                    <thead>
                    <tr>
                        <th>{{ __('Date') }}</th>
                        <th>{{ __('Scope') }}</th>
                        <th>{{ __('Title') }}</th>
                        <th class="ad-money">{{ __('Taken') }}</th>
                        <th class="ad-money">{{ __('Recovered') }}</th>
                        <th class="ad-money">{{ __('Remaining') }}</th>
                        <th>{{ __('Requested by') }}</th>
                        <th>{{ __('Approved by') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($adv['items'] as $item)
                        <tr>
                            <td>{{ $item['date_label'] }}</td>
                            <td>
                                <span class="sg-type-pill {{ $item['scope'] === 'carryover' ? 'is-piece' : 'is-hours' }}">
                                    {{ $item['scope'] === 'carryover' ? __('Prev pending') : __('Selected dates') }}
                                </span>
                            </td>
                            <td>
                                <b>{{ $item['title'] }}</b>
                                @if(! empty($item['posted_history']))
                                    @foreach($item['posted_history'] as $post)
                                        <small class="ar-deduct">{{ $post['sheet_title'] }} ({{ $post['period'] }}) · −{{ $money($post['amount']) }} · left {{ $money($post['closing']) }}</small>
                                    @endforeach
                                @endif
                            </td>
                            <td class="ad-money">{{ $money($item['amount']) }}</td>
                            <td class="ad-money">{{ $money($item['recovered']) }}</td>
                            <td class="ad-money sg-neg">{{ $money($item['remaining']) }}</td>
                            <td>
                                <b>{{ $item['created_by_name'] }}</b>
                                <small class="sg-sub-meta">{{ $item['created_by_code'] }} · {{ $item['created_at_label'] }}</small>
                            </td>
                            <td>
                                <b>{{ $item['approved_by_name'] }}</b>
                                <small class="sg-sub-meta">{{ $item['approved_by_code'] }} · {{ $item['approved_at_label'] }}</small>
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
