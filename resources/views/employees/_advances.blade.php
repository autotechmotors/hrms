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
        @forelse($advanceHistory['advances'] as $advance)
            <article class="ed-adv-card">
                <header>
                    <div>
                        <b>{{ $advance->title }}</b>
                        <small>{{ $advance->starts_on?->format('M Y') }} · {{ $money($advance->amount) }}</small>
                    </div>
                    <span class="b {{ $advance->status === 'completed' ? 'ok' : ($advance->status === 'rejected' ? 'er' : 'wn') }}">{{ $statusLabel[$advance->status] ?? $advance->status }}</span>
                </header>
                <p class="ed-adv-meta">
                    {{ __('Created by') }} {{ $advance->author?->name ?: '—' }}
                    · {{ __('Approved by') }} {{ $advance->decider?->name ?: '—' }}
                    · {{ __('Balance') }} {{ $money($advance->balance) }}
                </p>
                <div class="tw">
                    <table class="ed-adv-table">
                        <thead>
                        <tr>
                            <th>{{ __('Date') }}</th>
                            <th>{{ __('Advance Amount') }}</th>
                            <th>{{ __('Recovered') }}</th>
                            <th>{{ __('Remaining') }}</th>
                            <th>{{ __('Status') }}</th>
                        </tr>
                        </thead>
                        <tbody>
                        <tr>
                            <td>{{ $advance->starts_on?->format('M Y') }}</td>
                            <td>{{ $money($advance->amount) }}</td>
                            <td>{{ $money(0) }}</td>
                            <td>{{ $money($advance->amount) }}</td>
                            <td>{{ $advance->status === 'pending' ? __('Pending') : __('Open') }}</td>
                        </tr>
                        @foreach($advance->recoveries->where('status', 'posted') as $recovery)
                            <tr>
                                <td>{{ $recovery->sheet?->starts_on?->format('M Y') ?: $recovery->posted_at?->format('M Y') }}</td>
                                <td>—</td>
                                <td>{{ $money($recovery->amount) }}</td>
                                <td>{{ $money($recovery->closing_balance) }}</td>
                                <td>{{ (float) $recovery->closing_balance <= 0 ? __('Completed') : __('Partial') }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
                @if($advance->events->isNotEmpty())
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
                @endif
            </article>
        @empty
            <p class="ed-empty">{{ __('No advances on this profile.') }}</p>
        @endforelse
    </div>
</section>
