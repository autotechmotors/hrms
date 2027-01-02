<section class="card pf-section" id="pfSchedule">
    <header>
        <h3>{{ __('Shift schedule') }}</h3>
        <nav class="pf-month" aria-label="{{ __('Schedule month') }}">
            <a class="ib" href="{{ route('profile.edit', ['month' => $schedule['month']->copy()->subMonthNoOverflow()->format('Y-m')]) }}#pfSchedule" aria-label="{{ __('Previous month') }}">‹</a>
            <strong>{{ $schedule['month']->format('M Y') }}</strong>
            <a class="ib" href="{{ route('profile.edit', ['month' => $schedule['month']->copy()->addMonthNoOverflow()->format('Y-m')]) }}#pfSchedule" aria-label="{{ __('Next month') }}">›</a>
        </nav>
    </header>
    <div class="cb">
        <h4>{{ __('Monday – Saturday') }}</h4>
        @foreach($schedule['weekdays'] as $row)
            <div class="pf-line">
                <span>
                    {{ $row['label'] }}
                    @if(count($schedule['weekdays']) > 1)
                        <small>{{ $row['start'] }}{{ $row['start'] !== $row['end'] ? ' – '.$row['end'] : '' }}</small>
                    @endif
                </span>
                <strong>{{ $row['time'] }}</strong>
            </div>
        @endforeach
        <h4>{{ __('Sundays') }}</h4>
        @foreach($schedule['sundays'] as $row)
            <div class="pf-line">
                <span>{{ $row['date'] }}</span>
                <strong class="{{ $row['off'] ? 'pf-off' : '' }}">{{ $row['time'] }}</strong>
            </div>
        @endforeach
        <h4>{{ __('Holidays') }}</h4>
        @forelse($schedule['events'] as $date => $events)
            @foreach($events as $event)
                <div class="pf-line">
                    <span>{{ \Carbon\Carbon::parse($date)->format('d M') }}</span>
                    <strong>{{ $event['name'] }}<small>{{ $event['detail'] }}</small></strong>
                </div>
            @endforeach
        @empty
            <p class="pf-empty">{{ __('No holidays listed for this month.') }}</p>
        @endforelse
    </div>
</section>
