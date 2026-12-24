@php
    $money = fn ($value) => '₹'.number_format((float) $value, 2);
    $statusLabel = [
        'pending' => 'Pending',
        'active' => 'Partial',
        'rejected' => 'Rejected',
        'closed' => 'Closed',
        'completed' => 'Completed',
    ];
@endphp
<section class="card ef-sec" id="advances">
    <header>
        <div>
            <h3>{{ __('Advance history') }}</h3>
            <p>{{ __('Each advance keeps its own recoveries. A finished recovery stays on this record.') }}</p>
        </div>
    </header>
    <div class="cb">
        <div class="ed-adv-kpis">
            <span><small>{{ __('Total advance received') }}</small><b>{{ $money($advanceHistory['received']) }}</b></span>
            <span><small>{{ __('Total recovered') }}</small><b>{{ $money($advanceHistory['recovered']) }}</b></span>
            <span><small>{{ __('Outstanding') }}</small><b>{{ $money($advanceHistory['outstanding']) }}</b></span>
            <span><small>{{ __('Advances taken') }}</small><b>{{ $advanceHistory['taken'] }}</b></span>
            <span><small>{{ __('Completed recoveries') }}</small><b>{{ $advanceHistory['completed'] }}</b></span>
        </div>
        @if(count($advanceHistory['advances']) > 0)
            <div class="tw ed-adv-scroll">
                <table class="ed-adv-table ed-adv-all">
                    <thead>
                    <tr>
                        <th>{{ __('Advance') }}</th>
                        <th>{{ __('Month') }}</th>
                        <th>{{ __('Advance Amount') }}</th>
                        <th>{{ __('Recovered') }}</th>
                        <th>{{ __('Remaining') }}</th>
                        <th>{{ __('Status') }}</th>
                        <th>{{ __('Created by') }}</th>
                        <th>{{ __('Approved by') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach($advanceHistory['advances'] as $advance)
                        @php
                            $posted = $advance->recoveries->where('status', 'posted');
                        @endphp
                        <tr>
                            <td><b>{{ $advance->title }}</b></td>
                            <td>{{ $advance->starts_on?->format('M Y') }}</td>
                            <td>{{ $money($advance->amount) }}</td>
                            <td>{{ $money($posted->sum(fn ($recovery) => (float) $recovery->amount)) }}</td>
                            <td>{{ $money($advance->balance) }}</td>
                            <td><span class="b {{ $advance->status === 'completed' ? 'ok' : ($advance->status === 'rejected' ? 'er' : 'wn') }}">{{ __($statusLabel[$advance->status] ?? $advance->status) }}</span></td>
                            <td>{{ $advance->author?->name ?: '—' }}</td>
                            <td>{{ $advance->decider?->name ?: '—' }}</td>
                        </tr>
                        @foreach($posted as $recovery)
                            <tr class="ed-adv-rec">
                                <td>{{ __('Recovered') }}</td>
                                <td>{{ $recovery->sheet?->starts_on?->format('M Y') ?: $recovery->posted_at?->format('M Y') }}</td>
                                <td>—</td>
                                <td>{{ $money($recovery->amount) }}</td>
                                <td>{{ $money($recovery->closing_balance) }}</td>
                                <td>{{ (float) $recovery->closing_balance <= 0 ? __('Completed') : __('Partial') }}</td>
                                <td colspan="2">{{ $recovery->sheet?->title }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
        @foreach($advanceHistory['advances'] as $advance)
            @continue($advance->events->isEmpty())
            <article class="ed-adv-card">
                <header>
                    <div>
                        <b>{{ $advance->title }}</b>
                        <small>{{ $advance->starts_on?->format('M Y') }} · {{ $money($advance->amount) }}</small>
                    </div>
                    <span class="b {{ $advance->status === 'completed' ? 'ok' : ($advance->status === 'rejected' ? 'er' : 'wn') }}">{{ $statusLabel[$advance->status] ?? $advance->status }}</span>
                </header>
                <ul class="ed-adv-events">
                    @foreach($advance->events as $event)
                        <li>
                            <b>{{ str_replace('_', ' ', $event->event) }}</b>
                            · {{ $event->created_at?->timezone('Asia/Kolkata')->format('d M Y h:i A') }}
                            · {{ $event->changer?->name ?: '—' }}
                            @if($event->approved_by)
                                · {{ __('Approved by') }} {{ $event->approver?->name ?: '—' }}
                            @endif
                            @if($event->old_amount !== null || $event->new_amount !== null)
                                · {{ $money($event->old_amount ?? 0) }} → {{ $money($event->new_amount ?? 0) }}
                            @endif
                            @if($event->reason)
                                · {{ $event->reason }}
                            @endif
                        </li>
                    @endforeach
                </ul>
            </article>
        @endforeach
        @if(count($advanceHistory['advances']) === 0)
            <p class="ed-empty">{{ __('No advances on this profile.') }}</p>
        @endif
    </div>
</section>
