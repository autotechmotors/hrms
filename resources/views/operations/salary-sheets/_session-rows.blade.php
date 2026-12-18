{{-- Session and rupee rows for the day grid. Sessions show minutes only; times sit in the i card.
     Every rupee is rounded up to a whole rupee. Net = day pay - cutoff + OT. --}}
@php
    $money = $money ?? true;
    $up = fn ($value): int => \App\Support\SalarySheetMoney::up($value);
    $rupees = fn ($value): string => \App\Support\SalarySheetMoney::rupees($value);
    $rows = [
        'sessions' => ['Sessions (in – out)', 'sessions'],
        'day_pay' => ['Day pay ₹', 'pay'],
        'cut_rupees' => ['Cutoff ₹', 'cut'],
        'ot_rupees' => ['OT ₹', 'ot'],
        'net' => ['Net ₹', 'net'],
    ];
    if (! $money) {
        $rows = ['sessions' => $rows['sessions']];
    }
@endphp
@foreach($rows as $key => [$label, $kind])
    <tr @class(['is-sessions' => $key === 'sessions', 'is-money' => $kind !== 'sessions'])>
        <th>{{ $label }}</th>
        @foreach($dates as $date)
            @php
                $cell = $days[$date] ?? [];
                $hasPay = array_key_exists('day_pay', $cell);
                $pay = $up($cell['day_pay'] ?? 0);
                $cut = $up($cell['cut_rupees'] ?? 0);
                $ot = $up($cell['ot_rupees'] ?? 0);
                $items = (array) ($cell['session_items'] ?? []);
                if ($items === [] && (array) ($cell['sessions'] ?? []) !== []) {
                    // Old saved sheets: sessions were full time lines.
                    $items = array_map(fn ($text) => ['label' => $text, 'minutes_label' => $text, 'minutes' => 0], (array) $cell['sessions']);
                }
            @endphp
            <td class="sg-day sg-{{ $key }}">
                @if($kind === 'sessions')
                    @if($items === [])
                        —
                    @else
                        @foreach($items as $item)
                            <span class="sg-line">{{ $item['minutes_label'] ?? $item['label'] }}</span>
                        @endforeach
                        <button type="button" class="sg-i" aria-label="{{ __('Session times') }}">i
                            <span class="sg-tipbox" hidden>
                                <b>{{ __('Sessions') }}</b>
                                @foreach($items as $item)
                                    <span class="sg-tiprow"><span>{{ $item['label'] }}</span><em>{{ $item['minutes_label'] ?? '' }}</em></span>
                                @endforeach
                            </span>
                        </button>
                    @endif
                @elseif(! $hasPay)
                    —
                @elseif($kind === 'pay')
                    {{ $pay > 0 ? $rupees($pay) : '—' }}
                @elseif($kind === 'cut')
                    @if($cut > 0)
                        <span class="sg-neg">−{{ $rupees($cut) }}</span>
                        <button type="button" class="sg-i" aria-label="{{ __('Cutoff details') }}">i
                            <span class="sg-tipbox" hidden>
                                <b>{{ __('Cutoff') }} · −{{ $rupees($cut) }}</b>
                                @forelse((array) ($cell['cut_items'] ?? []) as $item)
                                    <span class="sg-tiprow"><span>{{ $item['reason'] }}</span><em>{{ ! empty($item['full_day']) ? __('Full day') : (int) $item['minutes'].' m' }}</em></span>
                                @empty
                                    <span class="sg-tiprow"><span>{{ $cell['cut_note'] ?? '' }}</span></span>
                                @endforelse
                            </span>
                        </button>
                    @else
                        —
                    @endif
                @elseif($kind === 'ot')
                    @if($ot > 0)
                        <span class="sg-pos">+{{ $rupees($ot) }}</span>
                        <button type="button" class="sg-i" aria-label="{{ __('Overtime details') }}">i
                            <span class="sg-tipbox" hidden>
                                <b>{{ __('Overtime') }} · +{{ $rupees($ot) }}</b>
                                @forelse((array) ($cell['ot_items'] ?? []) as $item)
                                    <span class="sg-tiprow"><span>{{ $item['label'] }}</span><em>{{ (int) $item['minutes'] }} m</em></span>
                                @empty
                                    <span class="sg-tiprow"><span>{{ $cell['ot_note'] ?? '' }}</span></span>
                                @endforelse
                            </span>
                        </button>
                    @else
                        —
                    @endif
                @else
                    @php $net = $pay - $cut + $ot; @endphp
                    {{ $net !== 0 ? $rupees($net) : '—' }}
                @endif
            </td>
        @endforeach
    </tr>
@endforeach
