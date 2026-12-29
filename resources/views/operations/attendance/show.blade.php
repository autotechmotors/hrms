@extends('layouts.app')
@section('title', $employee->full_name)
@section('content')
    @php
        $prev = $month->copy()->subMonth()->startOfMonth()->toDateString();
        $next = $month->copy()->addMonth()->startOfMonth()->toDateString();
        $days = collect($payload['days']);
        $open = $days->firstWhere('date', $selected) ?? $days->first();
    @endphp

    <div class="ph">
        <div>
            <x-back :href="route('attendance.index', ['date' => $selected])" :label="__('Attendance')" />
            <h1>{{ $employee->full_name }}</h1>
            <p>{{ $employee->employee_code }} · {{ $employee->department?->name ?? 'No department' }} ·
                {{ $month->format('F Y') }}</p>
        </div>
        <div class="ac">
            @if ($canTest ?? false)
                <button type="button" class="btn pr" data-test-punch="in">{{ __('Punch IN') }}</button>
                <button type="button" class="btn" data-test-punch="out">{{ __('Punch OUT') }}</button>
            @endif
            <a class="btn" href="{{ route('attendance.show', ['employee' => $employee, 'date' => $prev]) }}"
                title="Previous month"><x-i name="back" :size="14" /></a>
            <span class="att-date-label">{{ $month->format('F Y') }}</span>
            <a class="btn" href="{{ route('attendance.show', ['employee' => $employee, 'date' => $next]) }}"
                title="Next month">→</a>
            <span class="att-fresh" id="attFresh">Updated {{ $payload['refreshed_at'] }}</span>
        </div>
    </div>

    <div class="ed" id="attRecord" data-feed="{{ route('attendance.employee.feed', $employee) }}"
        data-month="{{ $month->format('Y-m') }}" data-selected="{{ $selected }}"
        data-can-edit="{{ $canEdit ? '1' : '0' }}" data-update="{{ route('attendance.day.update', $employee) }}"
        data-delete="{{ route('attendance.day.destroy', $employee) }}" data-csrf="{{ csrf_token() }}"
        data-since="{{ $payload['since'] }}"
        @if ($canTest ?? false) data-punch="{{ route('attendance.test-punch', $employee) }}" @endif>
        <section class="card ed-hero">
            <div class="ed-hero-main">
                <x-employee-avatar :employee="$employee" :size="64" class="ed-av" />
                <div class="ed-hero-copy">
                    <h2>{{ $employee->full_name }}</h2>
                    <p>{{ $employee->employee_code }} · {{ $employee->department?->name ?? '—' }}</p>
                </div>
            </div>
            <div class="ed-hero-meta">
                <div>
                    <small>Days in {{ $month->format('F') }}</small>
                    <b id="attDayCount">{{ $days->count() }}</b>
                </div>
                <div>
                    <small>Entries</small>
                    <b id="attEntryCount">{{ $days->filter(fn($day) => $day['in'])->count() }}</b>
                </div>
                <div>
                    <small>Exits</small>
                    <b id="attExitCount">{{ $days->filter(fn($day) => $day['out'])->count() }}</b>
                </div>
                <div>
                    <small>Record</small>
                    <b>Month</b>
                </div>
            </div>
        </section>

        <div class="att-split">
            <section class="card ef-sec">
                <header>
                    <div>
                        <h3>{{ __('Attendance record') }}</h3>
                        <p>In and Out are the shift. Gate pass opens the approved passes for that date. Overtime is the time
                            before the shift start, and the time after the shift end until the out face.</p>
                    </div>
                </header>
                <div class="tw">
                    <table>
                        <thead>
                            <tr>
                                <th>{{ __('Date') }}</th>
                                <th>{{ __('In') }}</th>
                                <th>{{ __('Out') }}</th>
                                <th>{{ __('Gate pass') }}</th>
                                <th>{{ __('Overtime') }}</th>
                                <th>{{ __('Worked') }}</th>
                                <th>{{ __('Status') }}</th>
                                @if ($canEdit)
                                    <th>{{ __('Action') }}</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody id="attDays">
                            @forelse($days as $day)
                                <tr class="att-day {{ $day['date'] === $selected ? 'is-on' : '' }}"
                                    data-date="{{ $day['date'] }}" tabindex="0">
                                    <td>{{ $day['label'] }}</td>
                                    <td class="att-time js-in{{ $canEdit ? ' att-clock' : '' }}" @if ($canEdit) data-edit-clock="in" title="{{ __('Double-click to edit') }}" @endif>{{ $day['in'] ?: '—' }}</td>
                                    <td class="att-time js-out{{ $canEdit ? ' att-clock' : '' }}" @if ($canEdit) data-edit-clock="out" title="{{ __('Double-click to edit') }}" @endif>{{ $day['out'] ?: '—' }}</td>
                                    <td class="js-gate">@include('operations.attendance._gate_button', [
                                        'passes' => $day['passes'] ?? [],
                                    ])</td>
                                    <td class="js-ot">{{ $day['overtime'] ?: '—' }}</td>
                                    <td class="js-worked">{{ $day['worked'] }}</td>
                                    <td>
                                        <span class="b {{ $day['status_class'] }} js-status">{{ $day['status'] }}</span>
                                        @if (($day['mark'] ?? '') !== '')
                                            <span class="att-mark {{ $day['mark'] === 'M' ? 'is-m' : 'is-a' }}"
                                                title="{{ $day['mark'] === 'M' ? 'Manual' : 'Machine' }}">{{ $day['mark'] }}</span>
                                        @endif
                                    </td>
                                    @if ($canEdit)
                                        <td class="att-act">
                                            <form method="post" action="{{ route('attendance.day.destroy', $employee) }}"
                                                data-confirm="{{ __('Delete attendance for :day?', ['day' => $day['label']]) }}">
                                                @csrf
                                                @method('DELETE')
                                                <input type="hidden" name="work_date" value="{{ $day['date'] }}">
                                                <button class="ib" type="submit" title="{{ __('Delete') }}"><x-i
                                                        name="trash" :size="14" /></button>
                                            </form>
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr class="att-empty-row">
                                    <td colspan="{{ $canEdit ? 8 : 7 }}" class="att-empty">No attendance in
                                        {{ $month->format('F Y') }}.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>

            <div class="att-detail-col">
                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3 id="attDetailTitle">{{ $open['label'] ?? 'Selected day' }}</h3>
                            <p id="attDetailSub">One entry photo for this date.</p>
                        </div>
                    </header>
                    <div class="cb" id="attDetail">
                        @if ($open)
                            <figure class="att-entry">
                                @if ($open['in_photo'])
                                    <button type="button" class="att-zoom att-entry-frame"
                                        data-photo="{{ $open['in_photo'] }}">
                                        <img src="{{ $open['in_photo'] }}" alt="Entry photo for {{ $open['label'] }}">
                                    </button>
                                @else
                                    <p class="ed-empty">No entry photo for this date.</p>
                                @endif
                                <figcaption>
                                    <b>Entry</b>
                                    <span>{{ $open['in'] ?: '—' }}@if ($open['in_note'])
                                            · {{ $open['in_note'] }}
                                        @endif
                                    </span>
                                </figcaption>
                            </figure>
                            <div class="att-times">
                                <div @if ($canEdit) class="att-clock" data-edit-clock="in" title="{{ __('Double-click to edit') }}" @endif><small>In</small><b>{{ $open['in'] ?: '—' }}</b></div>
                                <div @if ($canEdit) class="att-clock" data-edit-clock="out" title="{{ __('Double-click to edit') }}" @endif><small>Out</small><b>{{ $open['out'] ?: '—' }}</b></div>
                                <div><small>Gate pass</small><b>@include('operations.attendance._gate_button', [
                                    'passes' => $open['passes'] ?? [],
                                ])</b></div>
                                <div><small>Worked</small><b>{{ $open['worked'] }}</b></div>
                                <div><small>Overtime</small><b>{{ $open['overtime'] ?: '—' }}</b></div>
                            </div>
                            @if (!empty($open['timeline']))
                                <div class="att-sessions-wrap">
                                    <h4 class="att-sessions-title">{{ __('Sessions and gate passes') }}</h4>
                                    <table class="att-sessions">
                                        <thead>
                                            <tr>
                                                <th>{{ __('Entry') }}</th>
                                                <th>{{ __('From') }}</th>
                                                <th>{{ __('To') }}</th>
                                                <th>{{ __('Time') }}</th>
                                                <th>{{ __('Note') }}</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($open['timeline'] as $row)
                                                <tr class="is-{{ $row['kind'] }}">
                                                    <td>{{ $row['label'] }}</td>
                                                    <td>{{ $row['from'] }}</td>
                                                    <td>{{ $row['to'] }}</td>
                                                    <td>{{ $row['time'] }}</td>
                                                    <td>{{ $row['note'] ?: '—' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </div>
                            @endif
                            @if ($open['punches'])
                                <ul class="att-log">
                                    @foreach ($open['punches'] as $punch)
                                        <li @if ($canEdit) class="att-clock" data-edit-clock="{{ strtolower($punch['direction']) === 'out' ? 'out' : 'in' }}" title="{{ __('Double-click to edit') }}" @endif><span>{{ $punch['time'] }}</span><span>{{ $punch['direction'] }}</span></li>
                                    @endforeach
                                </ul>
                            @endif
                        @else
                            <p class="ed-empty">Punches appear here as soon as the device sends them.</p>
                        @endif
                    </div>
                </section>
            </div>
        </div>
    </div>

    @if ($canEdit)
        <div class="modal fade" id="attDayModal" tabindex="-1" aria-labelledby="attDayTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" method="post" action="{{ route('attendance.day.update', $employee) }}"
                    id="attDayForm">
                    @csrf
                    <input type="hidden" name="work_date" id="attDayDate">
                    <div class="modal-header">
                        <h5 class="modal-title" id="attDayTitle">{{ __('Edit attendance') }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"
                            aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body att-modal-body">
                        <p class="att-modal-date" id="attDayLabel"></p>
                        <input type="hidden" name="punch_in" id="attDayIn">
                        <input type="hidden" name="punch_out" id="attDayOut">
                        <div class="att-time-grid">
                            <div>
                                <label class="form-label">{{ __('In') }}</label>
                                <div class="att-ampm" data-clock="in">
                                    <label>
                                        <span>{{ __('Hour') }}</span>
                                        <input class="in" type="number" data-part="hour" min="0" max="12" inputmode="numeric" placeholder="—" aria-label="{{ __('In hour') }}">
                                    </label>
                                    <span class="att-ampm-colon">:</span>
                                    <label>
                                        <span>{{ __('Minute') }}</span>
                                        <input class="in" type="number" data-part="minute" min="0" max="59" inputmode="numeric" aria-label="{{ __('In minute') }}">
                                    </label>
                                    <label>
                                        <span>{{ __('AM / PM') }}</span>
                                        <select class="in" data-part="ampm" data-native aria-label="{{ __('In AM or PM') }}">
                                            <option value="AM">AM</option>
                                            <option value="PM">PM</option>
                                        </select>
                                    </label>
                                </div>
                            </div>
                            <div>
                                <label class="form-label">{{ __('Out') }}</label>
                                <div class="att-ampm" data-clock="out">
                                    <label>
                                        <span>{{ __('Hour') }}</span>
                                        <input class="in" type="number" data-part="hour" min="0" max="12" inputmode="numeric" placeholder="—" aria-label="{{ __('Out hour') }}">
                                    </label>
                                    <span class="att-ampm-colon">:</span>
                                    <label>
                                        <span>{{ __('Minute') }}</span>
                                        <input class="in" type="number" data-part="minute" min="0" max="59" inputmode="numeric" aria-label="{{ __('Out minute') }}">
                                    </label>
                                    <label>
                                        <span>{{ __('AM / PM') }}</span>
                                        <select class="in" data-part="ampm" data-native aria-label="{{ __('Out AM or PM') }}">
                                            <option value="AM">AM</option>
                                            <option value="PM">PM</option>
                                        </select>
                                    </label>
                                </div>
                            </div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button type="submit" class="btn pr">{{ __('Save') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    <div id="attView" class="att-view" hidden>
        <button type="button" class="att-view-x" data-close
            aria-label="{{ __('Close') }}">{{ __('Close') }}</button>
        <img id="attViewImg" alt="Attendance photo">
    </div>
    @include('operations.attendance._gate_pop')

    @if ($canTest ?? false)
        <div class="modal fade" id="attTestModal" tabindex="-1" aria-labelledby="attTestTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="attTestTitle">{{ __('Punch IN') }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"
                            aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <p id="attTestCopy" style="margin:0">{{ __('Open the IN door downstairs as well?') }}</p>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button type="button" class="btn" id="attTestEntry">{{ __('Entry only') }}</button>
                        <button type="button" class="btn pr" id="attTestDoor">{{ __('Open door') }}</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endsection

@push('scripts')
    <script>
        (function($) {
            const root = document.getElementById('attRecord');
            if (!root) return;
            const deleteConfirm = @json(__('Delete attendance for :day?'));

            const state = {
                month: root.getAttribute('data-month'),
                selected: root.getAttribute('data-selected'),
                days: @json($payload['days']),
                since: root.getAttribute('data-since') || '',
                signature: ''
            };

            function text(value) {
                return value || '—';
            }

            function actions(day) {
                if (root.getAttribute('data-can-edit') !== '1') return '';
                return '<form method="post" action="' + root.getAttribute('data-delete') + '" data-confirm="' +
                    deleteConfirm.replace(':day', day.label).replace(/"/g, '&quot;') + '">' +
                    '<input type="hidden" name="_token" value="' + root.getAttribute('data-csrf') + '">' +
                    '<input type="hidden" name="_method" value="DELETE">' +
                    '<input type="hidden" name="work_date" value="' + day.date + '">' +
                    '<button class="ib" type="submit" title="{{ __('Delete') }}"><svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 6h18M8 6V4h8v2M19 6l-1 14H6L5 6"/></svg></button></form>';
            }

            function esc(value) {
                return String(value === null || value === undefined ? '' : value)
                    .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            }

            function timeline(day) {
                const rows = day.timeline || [];
                if (!rows.length) return '';
                const body = rows.map(function(row) {
                    return '<tr class="is-' + esc(row.kind) + '"><td>' + esc(row.label) + '</td><td>' + esc(row
                            .from) + '</td><td>' + esc(row.to) + '</td><td>' + esc(row.time) + '</td><td>' +
                        esc(row.note || '—') + '</td></tr>';
                }).join('');
                return '<div class="att-sessions-wrap"><h4 class="att-sessions-title">' + @json(__('Sessions and gate passes')) +
                    '</h4>' +
                    '<table class="att-sessions"><thead><tr><th>' + @json(__('Entry')) + '</th><th>' +
                    @json(__('From')) + '</th><th>' + @json(__('To')) + '</th><th>' +
                    @json(__('Time')) + '</th><th>' + @json(__('Note')) +
                    '</th></tr></thead><tbody>' + body + '</tbody></table></div>';
            }

            function entry(day) {
                const picture = day.in_photo ?
                    '<button type="button" class="att-zoom att-entry-frame" data-photo="' + day.in_photo +
                    '"><img src="' + day.in_photo + '" alt="Entry photo"></button>' :
                    '<p class="ed-empty">No entry photo for this date.</p>';
                const note = day.in_note ? ' · ' + day.in_note : '';
                const canEdit = root.getAttribute('data-can-edit') === '1';
                const clockAttr = function(side) {
                    return canEdit ? ' class="att-clock" data-edit-clock="' + side + '" title="' + @json(__('Double-click to edit')) + '"' : '';
                };
                const rows = (day.punches || []).map(function(punch) {
                    const side = String(punch.direction || '').toLowerCase() === 'out' ? 'out' : 'in';
                    return '<li' + clockAttr(side) + '><span>' + punch.time + '</span><span>' + punch.direction + '</span></li>';
                }).join('');
                return '<figure class="att-entry">' + picture + '<figcaption><b>Entry</b><span>' + text(day.in) + note +
                    '</span></figcaption></figure>' +
                    '<div class="att-times"><div' + clockAttr('in') + '><small>In</small><b>' + text(day.in) +
                    '</b></div><div' + clockAttr('out') + '><small>Out</small><b>' + text(day.out) +
                    '</b></div><div><small>Gate pass</small><b>' + window.gateHtml(day.passes) +
                    '</b></div><div><small>Worked</small><b>' + text(day.worked) +
                    '</b></div><div><small>Overtime</small><b>' + text(day.overtime) + '</b></div></div>' +
                    timeline(day) +
                    (rows ? '<ul class="att-log">' + rows + '</ul>' : '');
            }

            function findDay(date) {
                return state.days.find(function(day) {
                    return day.date === date;
                }) || state.days[0] || null;
            }

            function paintDetail() {
                const day = findDay(state.selected);
                const box = document.getElementById('attDetail');
                const title = document.getElementById('attDetailTitle');
                const sub = document.getElementById('attDetailSub');
                if (!day) {
                    title.textContent = 'Selected day';
                    sub.textContent = 'No attendance in this month yet.';
                    box.innerHTML = '<p class="ed-empty">Punches appear here as soon as the device sends them.</p>';
                    return;
                }
                state.selected = day.date;
                title.textContent = day.label;
                sub.textContent = 'One entry photo for this date.';
                box.innerHTML = entry(day);
                document.querySelectorAll('#attDays tr[data-date]').forEach(function(row) {
                    row.classList.toggle('is-on', row.getAttribute('data-date') === day.date);
                });
            }

            function cell(row, name, html) {
                const node = row.querySelector(name);
                if (node && node.innerHTML !== html) node.innerHTML = html;
            }

            function paintRows() {
                const body = document.getElementById('attDays');
                if (!state.days.length) return;
                const empty = body.querySelector('.att-empty-row');
                if (empty) empty.remove();
                state.days.forEach(function(day) {
                    let row = body.querySelector('tr[data-date="' + day.date + '"]');
                    if (!row) {
                        row = document.createElement('tr');
                        row.className = 'att-day';
                        row.setAttribute('data-date', day.date);
                        row.tabIndex = 0;
                        row.innerHTML =
                            '<td></td><td class="att-time js-in"></td><td class="att-time js-out"></td><td class="js-gate"></td><td class="js-ot"></td><td class="js-worked"></td><td><span class="b js-status"></span></td>' +
                            (root.getAttribute('data-can-edit') === '1' ? '<td class="att-act"></td>' : '');
                        body.prepend(row);
                    }
                    const action = row.querySelector('.att-act');
                    if (action) action.innerHTML = actions(day);
                    row.children[0].textContent = day.label;
                    cell(row, '.js-in', text(day.in));
                    cell(row, '.js-out', text(day.out));
                    if (root.getAttribute('data-can-edit') === '1') {
                        ['.js-in', '.js-out'].forEach(function(sel) {
                            const clock = row.querySelector(sel);
                            if (!clock) return;
                            clock.classList.add('att-clock');
                            clock.setAttribute('data-edit-clock', sel === '.js-out' ? 'out' : 'in');
                            clock.setAttribute('title', @json(__('Double-click to edit')));
                        });
                    }
                    cell(row, '.js-gate', window.gateHtml(day.passes));
                    cell(row, '.js-ot', text(day.overtime));
                    const worked = row.querySelector('.js-worked');
                    if (worked) worked.textContent = day.worked;
                    const status = row.querySelector('.js-status');
                    if (status) {
                        status.textContent = day.status;
                        status.className = 'b js-status ' + (day.status_class || '');
                    }
                    const mark = row.querySelector('.att-mark');
                    if (day.mark) {
                        if (!mark) {
                            status?.insertAdjacentHTML('afterend', '<span class="att-mark"></span>');
                        }
                        const badge = row.querySelector('.att-mark');
                        if (badge) {
                            badge.textContent = day.mark;
                            badge.className = 'att-mark ' + (day.mark === 'M' ? 'is-m' : 'is-a');
                            badge.title = day.mark === 'M' ? 'Manual' : 'Machine';
                        }
                    } else if (mark) {
                        mark.remove();
                    }
                });
                document.getElementById('attDayCount').textContent = String(state.days.length);
                document.getElementById('attEntryCount').textContent = String(state.days.filter(function(day) {
                    return day.in;
                }).length);
                document.getElementById('attExitCount').textContent = String(state.days.filter(function(day) {
                    return day.out;
                }).length);
            }

            function apply(payload) {
                if (payload.since) state.since = payload.since;
                if (payload.unchanged) {
                    document.getElementById('attFresh').textContent = 'Updated ' + payload.refreshed_at;
                    return;
                }
                const next = JSON.stringify(payload.days || []);
                if (next === state.signature) {
                    document.getElementById('attFresh').textContent = 'Updated ' + payload.refreshed_at;
                    return;
                }
                state.signature = next;
                state.days = payload.days || [];
                paintRows();
                paintDetail();
                document.getElementById('attFresh').textContent = 'Updated ' + payload.refreshed_at;
            }

            function refresh() {
                $.getJSON(root.getAttribute('data-feed'), {
                        month: state.month,
                        date: state.selected,
                        since: state.since
                    })
                    .done(apply);
            }

            function clockValue(side) {
                const box = document.querySelector('#attDayModal [data-clock="' + side + '"]');
                if (!box) return '';
                const hourRaw = String(box.querySelector('[data-part="hour"]').value || '').trim();
                const minuteRaw = String(box.querySelector('[data-part="minute"]').value || '').trim();
                const minute = minuteRaw === '' ? 0 : parseInt(minuteRaw, 10);
                if (hourRaw === '') {
                    return (minuteRaw === '' || minute === 0) ? '' : null;
                }
                const hour = parseInt(hourRaw, 10);
                if (Number.isNaN(hour) || Number.isNaN(minute) || !(hour >= 0 && hour <= 12) || !(minute >= 0 && minute <= 59)) return null;
                if (hour === 0 && minute === 0) return '';
                const ampm = box.querySelector('[data-part="ampm"]').value;
                let hour24 = hour % 12;
                if (ampm === 'PM') hour24 += 12;
                return String(hour24).padStart(2, '0') + ':' + String(minute).padStart(2, '0');
            }

            function setClock(side, value) {
                const box = document.querySelector('#attDayModal [data-clock="' + side + '"]');
                if (!box) return;
                const hourInput = box.querySelector('[data-part="hour"]');
                const minuteInput = box.querySelector('[data-part="minute"]');
                const ampmSelect = box.querySelector('[data-part="ampm"]');
                if (!value || !/^\d{2}:\d{2}$/.test(value)) {
                    hourInput.value = '';
                    minuteInput.value = '';
                    ampmSelect.value = 'AM';
                    return;
                }
                const parts = value.split(':');
                let hour = parseInt(parts[0], 10);
                const ampm = hour >= 12 ? 'PM' : 'AM';
                hour = hour % 12;
                if (hour === 0) hour = 12;
                hourInput.value = String(hour);
                minuteInput.value = String(parseInt(parts[1], 10));
                ampmSelect.value = ampm;
            }

            function openDayEditor(date, focus) {
                if (root.getAttribute('data-can-edit') !== '1') return;
                const day = findDay(date);
                if (!day) return;
                document.getElementById('attDayDate').value = day.date;
                document.getElementById('attDayLabel').textContent = day.label || day.date;
                setClock('in', day.in_input || '');
                setClock('out', day.out_input || '');
                const modal = document.getElementById('attDayModal');
                if (modal && window.bootstrap) bootstrap.Modal.getOrCreateInstance(modal).show();
                const focusBox = document.querySelector('#attDayModal [data-clock="' + (focus === 'out' ? 'out' : 'in') + '"] [data-part="hour"]');
                if (focusBox) setTimeout(function() { focusBox.focus(); }, 200);
            }

            $('#attDays').on('dblclick', '[data-edit-clock]', function(event) {
                event.preventDefault();
                event.stopPropagation();
                const row = this.closest('tr[data-date]');
                openDayEditor(row ? row.getAttribute('data-date') : state.selected, this.getAttribute('data-edit-clock'));
            });
            $('#attDetail').on('dblclick', '[data-edit-clock]', function(event) {
                event.preventDefault();
                event.stopPropagation();
                openDayEditor(state.selected, this.getAttribute('data-edit-clock'));
            });

            $('#attDayForm').on('submit', function(event) {
                event.preventDefault();
                const form = this;
                const punchIn = clockValue('in');
                const punchOut = clockValue('out');
                if (punchIn === null || punchOut === null) {
                    if (window.toast) window.toast(@json(__('Enter a time from 0:00 to 12:59, then pick AM or PM.')), 'er');
                    return;
                }
                document.getElementById('attDayIn').value = punchIn;
                document.getElementById('attDayOut').value = punchOut;
                const button = form.querySelector('[type="submit"]');
                if (button) button.disabled = true;
                $.ajax({
                    url: form.action,
                    method: 'POST',
                    data: $(form).serialize(),
                    headers: {
                        'X-Requested-With': 'XMLHttpRequest',
                        'Accept': 'application/json'
                    }
                }).done(function(payload) {
                    const modal = document.getElementById('attDayModal');
                    if (modal && window.bootstrap) bootstrap.Modal.getOrCreateInstance(modal).hide();
                    if (window.toast) window.toast(payload.message || @json(__('Attendance updated.')), 'ok');
                    state.since = '';
                    refresh();
                }).fail(function(xhr) {
                    const errors = xhr.responseJSON && xhr.responseJSON.errors;
                    const first = errors ? Object.values(errors)[0][0] : null;
                    const message = first || (xhr.responseJSON && xhr.responseJSON.message) || @json(__('Attendance could not be saved.'));
                    if (window.toast) window.toast(message, 'er');
                }).always(function() {
                    if (button) button.disabled = false;
                });
            });

            $('#attDays').on('click', 'tr[data-date]', function(event) {
                if (event.target.closest('[data-photo], [data-edit-clock], form, button')) return;
                state.selected = this.getAttribute('data-date');
                const url = new URL(window.location.href);
                url.searchParams.set('date', state.selected);
                history.replaceState(null, '', url);
                paintDetail();
            });
            $('#attDays').on('keydown', 'tr[data-date]', function(event) {
                if (event.key === 'Enter' || event.key === ' ') {
                    event.preventDefault();
                    $(this).trigger('click');
                }
            });

            $(document).on('click', '[data-photo]', function(event) {
                event.preventDefault();
                event.stopPropagation();
                const src = this.getAttribute('data-photo');
                if (!src) return;
                $('#attViewImg').attr('src', src);
                $('#attView').removeAttr('hidden');
            });
            $('#attView').on('click', function(event) {
                if (event.target === this || event.target.closest('[data-close]')) {
                    this.hidden = true;
                    $('#attViewImg').attr('src', '');
                }
            });
            $(document).on('keydown', function(event) {
                if (event.key === 'Escape') {
                    document.getElementById('attView').hidden = true;
                }
            });

            apply({
                days: state.days,
                refreshed_at: @json($payload['refreshed_at']),
                since: state.since
            });
            setInterval(refresh, 1500);

            @if ($canTest ?? false)
                const punchUrl = root.getAttribute('data-punch');
                if (punchUrl) {
                    let punchDirection = 'in';
                    let punching = false;
                    const testModal = document.getElementById('attTestModal');
                    const copy = {
                        in: 'Open the IN door downstairs as well? Open door records the punch and unlocks that door. Entry only records the punch.',
                        out: 'Open the OUT door downstairs as well? Open door records the punch and unlocks that door. Entry only records the punch.'
                    };
                    $(document).on('click', '[data-test-punch]', function() {
                        punchDirection = this.getAttribute('data-test-punch') === 'out' ? 'out' : 'in';
                        document.getElementById('attTestTitle').textContent = punchDirection === 'out' ?
                            'Punch OUT' : 'Punch IN';
                        document.getElementById('attTestCopy').textContent = copy[punchDirection];
                        if (testModal && window.bootstrap) bootstrap.Modal.getOrCreateInstance(testModal)
                    .show();
                    });

                    function sendPunch(openDoor) {
                        if (punching) return;
                        punching = true;
                        $.ajax({
                            url: punchUrl,
                            method: 'POST',
                            headers: {
                                'X-Requested-With': 'XMLHttpRequest'
                            },
                            data: {
                                _token: root.getAttribute('data-csrf'),
                                direction: punchDirection,
                                open_door: openDoor ? 1 : 0
                            }
                        }).done(function(payload) {
                            if (testModal && window.bootstrap) bootstrap.Modal.getOrCreateInstance(testModal)
                                .hide();
                            if (window.toast) window.toast(payload.message || 'Punch saved.');
                            if (payload.date) {
                                state.selected = payload.date;
                                if (payload.date.slice(0, 7) !== state.month) state.month = payload.date.slice(
                                    0, 7);
                                state.since = '';
                                const url = new URL(window.location.href);
                                url.searchParams.set('date', payload.date);
                                history.replaceState(null, '', url);
                            }
                            refresh();
                        }).fail(function(xhr) {
                            const message = (xhr.responseJSON && xhr.responseJSON.message) ||
                                'The punch could not be saved.';
                            if (window.toast) window.toast(message, 'er');
                        }).always(function() {
                            punching = false;
                        });
                    }
                    $('#attTestDoor').on('click', function() {
                        sendPunch(true);
                    });
                    $('#attTestEntry').on('click', function() {
                        sendPunch(false);
                    });
                }
            @endif
        })(jQuery);
    </script>
@endpush
