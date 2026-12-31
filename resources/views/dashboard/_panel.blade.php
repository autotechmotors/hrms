@php
    $hour = (int) now()->format('G');
    $hello = $hour < 12 ? __('Good morning') : ($hour < 17 ? __('Good afternoon') : __('Good evening'));
    $canToggleScope = (bool) ($scopeMeta['can_toggle'] ?? false);
    $activeScope = (string) ($scopeMeta['active_scope'] ?? 'assigned');
    $assignedCount = (int) ($scopeMeta['assigned_count'] ?? 0);
    $selfEmployee = $scopeMeta['self_employee'] ?? null;
    $isSelfView = $activeScope === 'self' && $selfEmployee !== null;

    $todayMap = collect($pulse['today'] ?? [])->keyBy('key');
    $presentToday = (int) ($todayMap['present']['total'] ?? 0)
        + (int) ($todayMap['late']['total'] ?? 0)
        + (int) ($todayMap['half_day']['total'] ?? 0);
    $absentToday = (int) ($todayMap['absent']['total'] ?? 0);
    $focusDateStr = $rangeTo->toDateString();
    $leaveToday = max(
        (int) ($todayMap['on_leave']['total'] ?? 0),
        (int) ($leaveStats['by_date'][$focusDateStr] ?? 0)
    );
    $unmarkedToday = (int) ($todayMap['unmarked']['total'] ?? 0);
    $activeNow = (int) ($pulse['active'] ?? 0);

    $weekCollection = collect($pulse['week'] ?? []);
    $weekPresent = (int) $weekCollection->sum('present');
    $weekAbsent = (int) $weekCollection->sum('absent');
    $weekHalf = (int) $weekCollection->sum('half_day');
    $weekLeave = (int) $weekCollection->sum('leave');
    $weekGatePasses = (int) ($gateStats['summary']['total'] ?? $weekCollection->sum('gate_pass'));
    $weekOther = (int) $weekCollection->sum('other');
    $span = max(1, (int) ($pulse ? count($pulse['week']) : (abs((int) $rangeFrom->diffInDays($rangeTo)) + 1)));
    $endsToday = $rangeTo->isToday();
    $focusTitle = $endsToday ? __('Today') : $rangeTo->translatedFormat('j M Y');
    $rangeLabel = $rangeFrom->translatedFormat('j M').' – '.$rangeTo->translatedFormat('j M Y');
    $presetFrom = [
        'today' => today()->toDateString(),
        '7' => today()->subDays(6)->toDateString(),
        '30' => today()->subDays(29)->toDateString(),
        'month' => today()->startOfMonth()->toDateString(),
    ];

    $gpSummary = $gateStats['summary'] ?? [];
    $lvSummary = $leaveStats['summary'] ?? [];
    $countedEmployees = max(0, (int) ($activeEmployees ?? 0));

    $urlParams = array_filter([
        'scope' => $canToggleScope ? $activeScope : null,
        'department_id' => $selectedDepartmentId,
    ]);
    $timer = $selfTimer ?? [
        'has_employee' => false,
        'state' => 'clock',
        'running' => false,
        'worked_seconds' => 0,
        'formatted' => $refreshedAt ?? now()->timezone('Asia/Kolkata')->format('h:i:s A'),
        'status_label' => __('Live'),
        'in_label' => null,
        'out_label' => null,
        'gate_pass_out_label' => null,
        'date' => today('Asia/Kolkata')->toDateString(),
    ];
    $timerMeta = '';
    if (! empty($timer['in_label'])) {
        $timerMeta = __('IN').' '.$timer['in_label'];
        if (! empty($timer['gate_pass_out_label'])) {
            $timerMeta .= ' · '.__('GP').' '.$timer['gate_pass_out_label'];
        } elseif (! empty($timer['out_label'])) {
            $timerMeta .= ' · '.__('OUT').' '.$timer['out_label'];
        }
    }
@endphp
<div class="dash dp-dash dp-frost" id="dashPanel" data-url="{{ route('dashboard') }}" data-scope="{{ $activeScope }}" data-since="{{ $dashStamp ?? '' }}">
    <div class="ph dp-head">
        <div>
            <div class="dp-eyebrow">
                <span class="dp-scope-pill {{ $isSelfView ? 'is-self' : 'is-team' }}">
                    @if($isSelfView)
                        {{ __('Self View') }} · {{ $selfEmployee->employee_code }}
                    @elseif(!($scopeMeta['is_admin'] ?? false))
                        {{ __('Assign Employees') }} ({{ $countedEmployees }})
                    @else
                        {{ __('Organization Overview') }} ({{ $countedEmployees }})
                    @endif
                </span>
                <span
                    class="dp-live-pill is-{{ $timer['state'] }}"
                    id="dashLivePill"
                    data-has-employee="{{ $timer['has_employee'] ? '1' : '0' }}"
                    data-running="{{ $timer['running'] ? '1' : '0' }}"
                    data-worked="{{ (int) ($timer['worked_seconds'] ?? 0) }}"
                    data-date="{{ $timer['date'] }}"
                    data-state="{{ $timer['state'] }}"
                    title="{{ $timer['has_employee'] ? __('Your live today check-in / check-out & gate pass timer') : __('Auto-refreshes live from attendance & requests') }}"
                >
                    <i class="dp-live-dot" aria-hidden="true"></i>
                    <span class="dp-live-state" id="dashLiveState">{{ $timer['status_label'] }}</span>
                    <small class="dp-live-clock" id="dashFresh">{{ $timer['formatted'] }}</small>
                    @if($timerMeta !== '')
                        <span class="dp-live-meta" id="dashLiveMeta">{{ $timerMeta }}</span>
                    @else
                        <span class="dp-live-meta" id="dashLiveMeta" hidden></span>
                    @endif
                </span>
                @if($isSelfView && ($selfEmployee->role || $selfEmployee->department))
                    <span class="dp-role-crumb">{{ $selfEmployee->role?->name ?? __('Employee') }} · {{ $selfEmployee->department?->name ?? '—' }}</span>
                @endif
            </div>
            <h1>{{ $hello }}, {{ auth()->user()->name }}</h1>
            <p>
                {{ $rangeLabel }}
                @if($pulse)
                    @if($isSelfView)
                        · <strong>{{ $weekPresent }} / {{ $span }}</strong> {{ __('present') }}
                        · <strong>{{ $weekAbsent }}</strong> {{ __('absent') }}
                        · <strong>{{ $weekGatePasses }}</strong> {{ __('gate passes') }}
                    @else
                        · <strong>{{ $presentToday }} / {{ $activeNow }}</strong> {{ __('present') }}
                        · <strong>{{ $absentToday }}</strong> {{ __('absent') }}
                        · <strong>{{ $weekGatePasses }}</strong> {{ __('gate passes') }}
                    @endif
                @else
                    · {{ __('Active people currently in your scope.') }}
                @endif
            </p>
        </div>

        <form class="dash-range dp-toolbar" id="dashRange" method="get" action="{{ route('dashboard') }}">
            @if($filterDepartments->count() > 1 && ! $isSelfView)
                <select class="in dp-dept-select" name="department_id" id="dashDeptFilter" aria-label="{{ __('Department') }}">
                    <option value="">{{ __('All departments') }} ({{ $filterDepartments->count() }})</option>
                    @foreach($filterDepartments as $dept)
                        <option value="{{ $dept->id }}" @selected((int) $selectedDepartmentId === (int) $dept->id)>{{ $dept->name }}</option>
                    @endforeach
                </select>
            @endif

            <div class="dash-presets" role="group" aria-label="{{ __('Date range') }}">
                <a class="{{ $rangePreset === 'today' ? 'on' : '' }}" data-dash-preset data-from="{{ $presetFrom['today'] }}" data-to="{{ $presetFrom['today'] }}" href="{{ route('dashboard', $urlParams + ['from' => $presetFrom['today'], 'to' => $presetFrom['today']]) }}">{{ __('Today') }}</a>
                <a class="{{ $rangePreset === '7' ? 'on' : '' }}" data-dash-preset data-from="{{ $presetFrom['7'] }}" data-to="{{ $presetFrom['today'] }}" href="{{ route('dashboard', $urlParams + ['from' => $presetFrom['7'], 'to' => $presetFrom['today']]) }}">{{ __('7 days') }}</a>
                <a class="{{ $rangePreset === '30' ? 'on' : '' }}" data-dash-preset data-from="{{ $presetFrom['30'] }}" data-to="{{ $presetFrom['today'] }}" href="{{ route('dashboard', $urlParams + ['from' => $presetFrom['30'], 'to' => $presetFrom['today']]) }}">{{ __('30 days') }}</a>
                <a class="{{ $rangePreset === 'month' ? 'on' : '' }}" data-dash-preset data-from="{{ $presetFrom['month'] }}" data-to="{{ $presetFrom['today'] }}" href="{{ route('dashboard', $urlParams + ['from' => $presetFrom['month'], 'to' => $presetFrom['today']]) }}">{{ __('Month') }}</a>
            </div>
            <input type="hidden" name="from" id="dashFrom" value="{{ $rangeFrom->toDateString() }}">
            <input type="hidden" name="to" id="dashTo" value="{{ $rangeTo->toDateString() }}">
            <input type="hidden" name="scope" id="dashScopeInput" value="{{ $activeScope }}">
            <input id="dashDates" type="text" readonly aria-label="{{ __('Date range') }}" value="{{ $rangeFrom->toDateString() }} to {{ $rangeTo->toDateString() }}">

            @if($canToggleScope)
                <div class="dp-scope-switch" id="dashScopeSwitch" role="group" aria-label="{{ __('Dashboard view scope') }}">
                    <button
                        type="button"
                        class="dp-sw-btn {{ $activeScope === 'self' ? 'on' : '' }}"
                        data-dash-scope="self"
                        aria-pressed="{{ $activeScope === 'self' ? 'true' : 'false' }}"
                    >{{ __('Self') }}</button>
                    <button
                        type="button"
                        class="dp-sw-btn {{ $activeScope === 'assigned' ? 'on' : '' }}"
                        data-dash-scope="assigned"
                        aria-pressed="{{ $activeScope === 'assigned' ? 'true' : 'false' }}"
                    >{{ __('Assign Employees') }} <em>{{ $assignedCount }}</em></button>
                </div>
            @endif
        </form>
    </div>

    @if($pulse && $endsToday && ($unmarkedToday > 0 || $absentToday > 0) && ! $isSelfView)
        <div class="dash-read">
            @if($absentToday > 0)
                <span class="b er">{{ $absentToday }} {{ __('absent') }}</span>
            @endif
            @if($unmarkedToday > 0)
                <span class="b wn">{{ $unmarkedToday }} {{ __('not marked') }}</span>
            @endif
            <span>{{ __('Open attendance to settle today before the day closes.') }}</span>
            <a href="{{ route('attendance.index') }}">{{ __('Open attendance') }}</a>
        </div>
    @endif

    <section class="dash-block">
        <h2>{{ $isSelfView ? __('Personal Overview') : __('Overview') }} <span>{{ $rangeLabel }}</span></h2>
        <div class="dash-metrics cols-4 dp-kpi-grid">
            @if($isSelfView)
                <div class="card kp dash-kpi dp-card dp-frost-card dp-accent-ok">
                    <small><span class="ki"><x-i name="check" :size="14" /></span>{{ __('Present') }}</small>
                    <b>{{ $weekPresent }} <em class="dp-kpi-den">/ {{ $span }}</em></b>
                    <span>{{ $span }} {{ __('days selected') }} · {{ $weekHalf }} {{ __('half day') }}</span>
                </div>
                <div class="card kp dash-kpi dp-card dp-frost-card dp-accent-primary">
                    <small><span class="ki"><x-i name="close" :size="14" /></span>{{ __('Absent') }}</small>
                    <b>{{ $weekAbsent }} <em class="dp-kpi-den">/ {{ $span }}</em></b>
                    <span>{{ $weekHalf }} {{ __('half day') }}</span>
                </div>
                <div class="card kp dash-kpi dp-card dp-frost-card dp-accent-slate">
                    <small><span class="ki"><x-i name="cal" :size="14" /></span>{{ __('Leave') }}</small>
                    <b>{{ (int) ($lvSummary['approved'] ?? 0) }}</b>
                    <span>{{ (float) ($lvSummary['approved_days'] ?? 0) }} {{ __('days') }} · {{ (int) ($lvSummary['pending'] ?? 0) }} {{ __('pending') }}</span>
                </div>
                <div class="card kp dash-kpi dp-card dp-frost-card dp-accent-ink">
                    <small><span class="ki"><x-i name="clock" :size="14" /></span>{{ __('Gate Pass') }}</small>
                    <b>{{ $weekGatePasses }}</b>
                    <span>{{ (int) ($gpSummary['active_now'] ?? 0) }} {{ __('active') }} · {{ (int) ($gpSummary['pending'] ?? 0) }} {{ __('pending') }}</span>
                </div>
            @else
                <a class="card kp dash-kpi dp-card dp-frost-card dp-accent-ok" href="{{ route('attendance.index', ['date' => $rangeTo->toDateString()]) }}">
                    <small><span class="ki"><x-i name="check" :size="14" /></span>{{ __('Present') }}</small>
                    <b>{{ $presentToday }} <em class="dp-kpi-den">/ {{ $activeNow }}</em></b>
                    <span>{{ $focusTitle }} · {{ $weekPresent }} {{ __('in range') }}</span>
                </a>
                <div class="card kp dash-kpi dp-card dp-frost-card dp-accent-primary">
                    <small><span class="ki"><x-i name="close" :size="14" /></span>{{ __('Absent') }}</small>
                    <b>{{ $absentToday }} <em class="dp-kpi-den">/ {{ $activeNow }}</em></b>
                    <span>{{ $focusTitle }} · {{ $weekAbsent }} {{ __('in range') }}</span>
                </div>
                <div class="card kp dash-kpi dp-card dp-frost-card dp-accent-slate">
                    <small><span class="ki"><x-i name="cal" :size="14" /></span>{{ __('Leave') }}</small>
                    <b>{{ $leaveToday }} <em class="dp-kpi-den">/ {{ $activeNow }}</em></b>
                    <span>{{ (int) ($lvSummary['approved'] ?? 0) }} {{ __('approved') }} · {{ (int) ($lvSummary['pending'] ?? 0) }} {{ __('pending') }}</span>
                </div>
                <a class="card kp dash-kpi dp-card dp-frost-card dp-accent-ink" href="{{ route('gate-passes.index') }}">
                    <small><span class="ki"><x-i name="clock" :size="14" /></span>{{ __('Gate Pass') }}</small>
                    <b>{{ $weekGatePasses }}</b>
                    <span>{{ (int) ($gpSummary['active_now'] ?? 0) }} {{ __('active') }} · {{ (int) ($gpSummary['pending'] ?? 0) }} {{ __('pending') }}</span>
                </a>
            @endif
        </div>
    </section>

    @if($pulse)
        @php
            $rangeSlices = [
                ['key' => 'present', 'label' => 'Present', 'total' => $weekPresent, 'color' => '#12805c'],
                ['key' => 'absent', 'label' => 'Absent', 'total' => $weekAbsent, 'color' => '#E10613'],
                ['key' => 'leave', 'label' => 'On Leave', 'total' => $weekLeave, 'color' => '#d97706'],
                ['key' => 'other', 'label' => 'Holiday / Off', 'total' => $weekOther, 'color' => '#64748b'],
            ];
            $rawTotal = (int) collect($rangeSlices)->sum('total');
            $sliceTotal = max(1, $rawTotal);
            $ringSegments = \App\Support\DashboardCharts::radialSegments($rangeSlices, 56.0, 3.0);
        @endphp

        <div class="g c2 dp-pair-grid mb-3">
            <section class="card dp-frost-card dp-ring-card">
                <header>
                    <h3>{{ __('Attendance mix') }}</h3>
                    <span class="mu">{{ $rangeLabel }}</span>
                </header>
                <div class="cb dp-ring-layout">
                    <div class="dp-ring-box">
                        <svg viewBox="0 0 152 152" class="dp-ring-svg" role="img" aria-label="{{ __('Attendance mix') }}">
                            <circle cx="76" cy="76" r="56" fill="none" stroke="rgba(18, 128, 92, .12)" stroke-width="14" />
                            @forelse($ringSegments as $seg)
                                <circle
                                    cx="76"
                                    cy="76"
                                    r="56"
                                    fill="none"
                                    stroke="{{ $seg['color'] }}"
                                    stroke-width="14"
                                    stroke-linecap="butt"
                                    stroke-dasharray="{{ $seg['dash'] }}"
                                    stroke-dashoffset="{{ $seg['offset'] }}"
                                    transform="rotate(-90 76 76)"
                                >
                                    <title>{{ __($seg['label']) }}: {{ $seg['total'] }} / {{ $rawTotal }}</title>
                                </circle>
                            @empty
                                <circle cx="76" cy="76" r="56" fill="none" stroke="var(--bd)" stroke-width="14" />
                            @endforelse
                        </svg>
                        <div class="dp-ring-center">
                            <b>{{ $weekPresent }}/{{ $rawTotal }}</b>
                            <small>{{ __('Present') }}</small>
                        </div>
                    </div>
                    <div class="dp-ring-legend">
                        @if($rawTotal > 0)
                            @foreach($rangeSlices as $slice)
                                <div class="dp-ring-row {{ $slice['key'] === 'present' ? 'is-present' : '' }}">
                                    <span class="dp-dot" style="background:{{ $slice['color'] }}"></span>
                                    <span>{{ __($slice['label']) }}</span>
                                    <b>{{ $slice['total'] }}</b>
                                    <small>/ {{ $rawTotal }}</small>
                                </div>
                            @endforeach
                        @else
                            <div class="text-muted small">{{ __('No saved attendance in this range.') }}</div>
                        @endif
                    </div>
                </div>
            </section>

            <section class="card dp-frost-card">
                <header>
                    <h3>{{ __('Leave & Gate Pass Analysis') }}</h3>
                    <span class="mu">{{ $rangeLabel }}</span>
                </header>
                <div class="cb dp-butterfly-card">
                    @php
                        $lvTotal = (int) ($lvSummary['total'] ?? 0);
                        $gpTotal = (int) ($gpSummary['total'] ?? 0);
                        $bfScale = max(1, (int) ($lvSummary['approved'] ?? 0), (int) ($lvSummary['pending'] ?? 0), (int) ($lvSummary['rejected'] ?? 0), (int) ($gpSummary['personal'] ?? 0), (int) ($gpSummary['office'] ?? 0), (int) ($gpSummary['early_leave'] ?? 0));
                        $bfPairs = [
                            ['left_lbl' => __('Approved Leave'), 'left' => (int) ($lvSummary['approved'] ?? 0), 'left_col' => '#12805c', 'right_lbl' => __('Personal Pass'), 'right' => (int) ($gpSummary['personal'] ?? 0), 'right_col' => '#E10613'],
                            ['left_lbl' => __('Pending Leave'), 'left' => (int) ($lvSummary['pending'] ?? 0), 'left_col' => '#64748b', 'right_lbl' => __('Office Pass'), 'right' => (int) ($gpSummary['office'] ?? 0), 'right_col' => '#0f172a'],
                            ['left_lbl' => __('Rejected Leave'), 'left' => (int) ($lvSummary['rejected'] ?? 0), 'left_col' => '#E10613', 'right_lbl' => __('Early Leave'), 'right' => (int) ($gpSummary['early_leave'] ?? 0), 'right_col' => '#f43f5e'],
                        ];
                    @endphp
                    <div class="dp-bf-head">
                        <span>{{ __('Leave') }}: <strong>{{ $lvTotal }}</strong> ({{ (float) ($lvSummary['approved_days'] ?? 0) }}d)</span>
                        <span>{{ __('Gate Pass') }}: <strong>{{ $gpTotal }}</strong></span>
                    </div>
                    <div class="dp-bf-rows">
                        @foreach($bfPairs as $pair)
                            <div class="dp-bf-row">
                                <div class="dp-bf-side is-left">
                                    <small>{{ $pair['left_lbl'] }} <b>{{ $pair['left'] }}</b></small>
                                    <div class="dp-bf-track"><i style="width:{{ round(($pair['left'] / $bfScale) * 100) }}%;background:{{ $pair['left_col'] }}"></i></div>
                                </div>
                                <div class="dp-bf-side is-right">
                                    <small><b>{{ $pair['right'] }}</b> {{ $pair['right_lbl'] }}</small>
                                    <div class="dp-bf-track"><i style="width:{{ round(($pair['right'] / $bfScale) * 100) }}%;background:{{ $pair['right_col'] }}"></i></div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <div class="dp-bf-foot">
                        <a class="dp-chip-link" href="{{ route('leave.index') }}">{{ __('Open Leave') }} →</a>
                        <a class="dp-chip-link" href="{{ route('gate-passes.index') }}">{{ __('Open Gate Pass') }} →</a>
                    </div>
                </div>
            </section>
        </div>
    @endif

    @if(! $isSelfView)
        <div class="g c2 dp-pair-grid dash-block">
            <section class="card dp-frost-card">
                <header>
                    <div>
                        <h3>{{ __('Employees by department') }}</h3>
                        <span class="mu">{{ $focusTitle }} · {{ __('Present / Total · Click to filter') }}</span>
                    </div>
                    @if($selectedDepartmentId)
                        <button type="button" class="btn sm" data-dash-dept="">{{ __('Show all') }}</button>
                    @endif
                </header>
                <div class="cb dp-dept-bars">
                    @forelse($departmentRows as $row)
                        @php
                            $deptTotal = max(0, (int) $row->total);
                            $deptPresent = min($deptTotal, max(0, (int) $row->present_count));
                            $deptFill = $deptTotal > 0 ? round(($deptPresent / $deptTotal) * 100, 1) : 0;
                        @endphp
                        <div class="dp-dept-bar-row {{ (int) $selectedDepartmentId === (int) $row->id ? 'is-picked' : '' }}" data-dash-dept="{{ $row->id }}" role="button" tabindex="0">
                            <div class="dp-dept-bar-top">
                                <strong>{{ $row->name }}</strong>
                                <span class="dp-ratio">{{ $deptPresent }}/{{ $deptTotal }}</span>
                            </div>
                            <div class="dp-dept-bar-track" aria-hidden="true">
                                <span class="dp-dept-bar-fill" style="width:{{ $deptFill }}%"></span>
                            </div>
                            <div class="dp-dept-bar-meta">
                                <span>{{ __('Present') }}: <b>{{ (int) $row->present_count }}</b></span>
                                <span>{{ __('Absent') }}: <b>{{ (int) $row->absent_count }}</b></span>
                                <span>{{ __('Leave') }}: <b>{{ (int) $row->leave_count }}</b></span>
                                <span>{{ __('GP') }}: <b>{{ (int) $row->gate_pass_count }}</b></span>
                            </div>
                        </div>
                    @empty
                        <span style="color:var(--mu)">{{ __('No active departments yet.') }}</span>
                    @endforelse
                </div>
            </section>

            <section class="card dp-frost-card">
                <header>
                    <div>
                        <h3>{{ __('Workforce by Role') }}</h3>
                        <span class="mu">{{ $focusTitle }} · {{ __('Present / Total') }}</span>
                    </div>
                </header>
                <div class="cb dp-role-list">
                    @forelse($roleRows as $roleRow)
                        @php
                            $roleTotal = max(0, (int) $roleRow['total']);
                            $rolePresent = min($roleTotal, max(0, (int) $roleRow['present']));
                            $roleFill = $roleTotal > 0 ? round(($rolePresent / $roleTotal) * 100, 1) : 0;
                        @endphp
                        <div class="dp-role-row dp-role-glass">
                            <div class="dp-role-top">
                                <strong>{{ $roleRow['name'] }}</strong>
                                <span class="dp-ratio">{{ $rolePresent }}/{{ $roleTotal }}</span>
                            </div>
                            <div class="dp-dept-bar-track" aria-hidden="true">
                                <span class="dp-dept-bar-fill is-role" style="width:{{ $roleFill }}%"></span>
                            </div>
                            <div class="dp-dept-bar-meta">
                                <span>{{ __('Present') }}: <b>{{ $roleRow['present'] }}</b></span>
                                <span>{{ __('Absent') }}: <b>{{ $roleRow['absent'] }}</b></span>
                            </div>
                        </div>
                    @empty
                        <span style="color:var(--mu)">{{ __('No active role breakdown available.') }}</span>
                    @endforelse
                </div>
            </section>
        </div>
    @endif
</div>
