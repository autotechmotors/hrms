@php
    $hour = (int) now()->format('G');
    $hello = $hour < 12 ? __('Good morning') : ($hour < 17 ? __('Good afternoon') : __('Good evening'));
    $canToggleScope = (bool) ($scopeMeta['can_toggle'] ?? false);
    $activeScope = (string) ($scopeMeta['active_scope'] ?? 'assigned');
    $assignedCount = (int) ($scopeMeta['assigned_count'] ?? 0);
    $selfEmployee = $scopeMeta['self_employee'] ?? null;
    $isSelfView = $activeScope === 'self' && $selfEmployee !== null;

    $todayMap = collect($pulse['today'] ?? [])->keyBy('key');
    // Anyone who came in today counts as present, including late and half day.
    $presentToday = (int) ($todayMap['present']['total'] ?? 0) + (int) ($todayMap['late']['total'] ?? 0) + (int) ($todayMap['half_day']['total'] ?? 0);
    $absentToday = (int) ($todayMap['absent']['total'] ?? 0);
    $halfToday = (int) ($todayMap['half_day']['total'] ?? 0);
    $leaveToday = (int) ($todayMap['on_leave']['total'] ?? 0);
    $unmarkedToday = (int) ($todayMap['unmarked']['total'] ?? 0);
    $activeNow = (int) ($pulse['active'] ?? 0);
    $presentRate = $activeNow > 0 ? (int) round(($presentToday / $activeNow) * 100) : 0;

    $weekCollection = collect($pulse['week'] ?? []);
    $weekPresent = (int) $weekCollection->sum('present');
    $weekAbsent = (int) $weekCollection->sum('absent');
    $weekHalf = (int) $weekCollection->sum('half_day');
    $weekLeave = (int) $weekCollection->sum('leave');
    $weekGatePasses = (int) ($gateStats['summary']['total'] ?? $weekCollection->sum('gate_pass'));
    $weekOther = (int) $weekCollection->sum('other');
    $rangeMarked = max(1, $weekPresent + $weekAbsent + $weekOther);
    $rangeRate = (int) round(($weekPresent / $rangeMarked) * 100);
    $bestDay = $pulse ? $weekCollection->sortByDesc('present')->first() : null;
    $span = $pulse ? count($pulse['week']) : 0;
    $endsToday = $rangeTo->isToday();
    $focusTitle = $endsToday ? __('Today') : $rangeTo->translatedFormat('j M Y');
    $presentLabel = $endsToday ? __('Present today') : __('Present');
    $chartTitle = ($span === 7 && $endsToday) ? __('Last 7 days') : $rangeFrom->translatedFormat('j M').' – '.$rangeTo->translatedFormat('j M Y');
    $tableTitle = $span === 7 ? __('Seven-day numbers') : __('Daily numbers');
    $rangeLabel = $rangeFrom->translatedFormat('j M').' – '.$rangeTo->translatedFormat('j M Y');
    $presetFrom = [
        'today' => today()->toDateString(),
        '7' => today()->subDays(6)->toDateString(),
        '30' => today()->subDays(29)->toDateString(),
        'month' => today()->startOfMonth()->toDateString(),
    ];

    $gpSummary = $gateStats['summary'] ?? [];
    $lvSummary = $leaveStats['summary'] ?? [];
    $totalWorkedMins = (int) ($selfTimeline['total_minutes'] ?? 0);
    $totalWorkedLabel = $totalWorkedMins > 0 ? sprintf('%dh %02dm', intdiv($totalWorkedMins, 60), $totalWorkedMins % 60) : '0m';

    // Blocked people stay visible to some logins, but they are not in the working count.
    $countedEmployees = max(0, (int) $totalEmployees - (int) ($blockedEmployees ?? 0));

    $urlParams = array_filter([
        'scope' => $canToggleScope ? $activeScope : null,
        'department_id' => $selectedDepartmentId,
    ]);
@endphp
<div class="dash dp-dash" id="dashPanel" data-url="{{ route('dashboard') }}" data-scope="{{ $activeScope }}">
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
                @if($isSelfView && ($selfEmployee->role || $selfEmployee->department))
                    <span class="dp-role-crumb">{{ $selfEmployee->role?->name ?? __('Employee') }} · {{ $selfEmployee->department?->name ?? '—' }}</span>
                @endif
            </div>
            <h1>{{ $hello }}, {{ auth()->user()->name }}</h1>
            <p>
                {{ $rangeLabel }}
                @if($pulse)
                    · <strong>{{ $weekPresent }}</strong> {{ __('present') }} · <strong>{{ $rangeRate }}%</strong> {{ __('attendance rate') }} · <strong>{{ $weekGatePasses }}</strong> {{ __('gate passes') }}
                @else
                    · {{ __('People currently in your scope.') }}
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

    {{-- Executive KPI Hero Strip with Cool Accent Borders --}}
    <section class="dash-block">
        <h2>{{ $isSelfView ? __('Personal Overview') : __('Executive Analytics') }} <span>{{ $rangeLabel }}</span></h2>
        <div class="dash-metrics {{ ! $isSelfView && ($canSeeBlocked ?? false) ? 'cols-7' : 'cols-6' }} dp-kpi-grid">
            @if($isSelfView)
                <div class="card kp dash-kpi dp-card dp-accent-teal">
                    <small><span class="ki"><x-i name="check" :size="14" /></span>{{ __('Present') }}</small>
                    <b>{{ $weekPresent }}</b>
                    <span class="up">{{ $rangeRate }}% {{ __('attendance') }}</span>
                </div>
                <div class="card kp dash-kpi dp-card dp-accent-rose">
                    <small><span class="ki"><x-i name="close" :size="14" /></span>{{ __('Absent') }}</small>
                    <b>{{ $weekAbsent }}</b>
                    <span class="{{ $weekAbsent > 0 ? 'dn' : '' }}">{{ $weekHalf }} {{ __('half day') }}</span>
                </div>
                <div class="card kp dash-kpi dp-card dp-accent-indigo">
                    <small><span class="ki"><x-i name="cal" :size="14" /></span>{{ __('Leave') }}</small>
                    <b>{{ (int) ($lvSummary['approved'] ?? 0) }}</b>
                    <span>{{ (float) ($lvSummary['approved_days'] ?? 0) }} {{ __('days') }} · {{ (int) ($lvSummary['pending'] ?? 0) }} {{ __('pending') }}</span>
                </div>
                <div class="card kp dash-kpi dp-card dp-accent-violet">
                    <small><span class="ki"><x-i name="clock" :size="14" /></span>{{ __('Gate Pass') }}</small>
                    <b>{{ $weekGatePasses }}</b>
                    <span>{{ (int) ($gpSummary['active_now'] ?? 0) }} {{ __('active') }} · {{ (int) ($gpSummary['pending'] ?? 0) }} {{ __('pending') }}</span>
                </div>
                <div class="card kp dash-kpi dp-card dp-accent-sky">
                    <small><span class="ki"><x-i name="clock" :size="14" /></span>{{ __('Worked Time') }}</small>
                    <b>{{ $totalWorkedLabel }}</b>
                    <span>{{ $span }} {{ __('days selected') }}</span>
                </div>
                <div class="card kp dash-kpi dp-card dp-accent-slate">
                    <small><span class="ki"><x-i name="sun" :size="14" /></span>{{ __('Shift') }}</small>
                    <b>{{ ($pulse['shifts']['night'] ?? 0) > 0 ? __('Night') : __('Day') }}</b>
                    <span>{{ $selfEmployee->department?->name ?? '—' }}</span>
                </div>
            @else
                <a class="card kp dash-kpi dp-card dp-accent-indigo" href="{{ route('employees.index') }}">
                    <small><span class="ki"><x-i name="users" :size="14" /></span>{{ __('Total employees') }}</small>
                    <b>{{ $activeEmployees }}</b>
                    <span>{{ __('Active') }} · {{ $departments }} {{ __('depts') }}</span>
                </a>
                @if($canSeeBlocked ?? false)
                    <a class="card kp dash-kpi dp-card dp-accent-slate" href="{{ route('employees.index') }}">
                        <small><span class="ki"><x-i name="lock" :size="14" /></span>{{ __('Blocked') }}</small>
                        <b>{{ (int) ($blockedEmployees ?? 0) }}</b>
                        <span>{{ __('Not counted') }}</span>
                    </a>
                @endif
                <a class="card kp dash-kpi dp-card dp-accent-teal" href="{{ route('attendance.index', ['date' => $rangeTo->toDateString()]) }}">
                    <small><span class="ki"><x-i name="check" :size="14" /></span>{{ $presentLabel }}</small>
                    <b>{{ $presentToday }}</b>
                    <span class="up">{{ $presentRate }}% · {{ $weekPresent }} {{ __('in range') }}</span>
                </a>
                <div class="card kp dash-kpi dp-card dp-accent-rose">
                    <small><span class="ki"><x-i name="close" :size="14" /></span>{{ $endsToday ? __('Absent today') : __('Absent') }}</small>
                    <b>{{ $absentToday }}</b>
                    <span class="{{ $absentToday > 0 ? 'dn' : '' }}">{{ $weekAbsent }} {{ __('in range') }}</span>
                </div>
                <div class="card kp dash-kpi dp-card dp-accent-sky">
                    <small><span class="ki"><x-i name="cal" :size="14" /></span>{{ __('On leave') }}</small>
                    <b>{{ $leaveToday }}</b>
                    <span>{{ (int) ($lvSummary['approved'] ?? 0) }} {{ __('approved') }} · {{ (int) ($lvSummary['pending'] ?? 0) }} {{ __('pending') }}</span>
                </div>
                <a class="card kp dash-kpi dp-card dp-accent-violet" href="{{ route('gate-passes.index') }}">
                    <small><span class="ki"><x-i name="clock" :size="14" /></span>{{ __('Gate Passes') }}</small>
                    <b>{{ $weekGatePasses }}</b>
                    <span>{{ (int) ($gpSummary['active_now'] ?? 0) }} {{ __('active') }} · {{ (int) ($gpSummary['pending'] ?? 0) }} {{ __('pending') }}</span>
                </a>
                <div class="card kp dash-kpi dp-card dp-accent-amber">
                    <small><span class="ki"><x-i name="chart" :size="14" /></span>{{ __('Range Rate') }}</small>
                    <b>{{ $rangeRate }}%</b>
                    <span>{{ __('Best:') }} {{ (int) ($bestDay['present'] ?? 0) }} ({{ $bestDay['label'] ?? '—' }})</span>
                </div>
            @endif
        </div>
    </section>

    @if($pulse)
        @php
            $svgW = 720.0;
            $svgH = 190.0;
            $padL = 38.0;
            $padR = 18.0;
            $padT = 18.0;
            $padB = 15.0;
            $plotW = $svgW - $padL - $padR;
            $plotH = $svgH - $padT - $padB;
            $waveMax = max(1, $weekCollection->max(fn ($day) => max($day['present'], $day['absent'], $day['leave'], $day['gate_pass'])));
            $lgScale = max(1, $weekCollection->max(fn ($day) => max($day['leave'], $day['gate_pass'])));

            $ptsPresent = [];
            $ptsAbsent = [];
            $ptsLeave = [];
            $ptsGate = [];
            $xCount = max(1, $span - 1);

            foreach ($pulse['week'] as $i => $day) {
                $x = $span === 1 ? ($padL + ($plotW / 2)) : ($padL + ($i / $xCount) * $plotW);
                $yFn = fn (int $val): float => $padT + $plotH - (($val / $waveMax) * $plotH);
                $ptsPresent[] = ['x' => $x, 'y' => $yFn($day['present']), 'val' => $day['present']];
                $ptsAbsent[] = ['x' => $x, 'y' => $yFn($day['absent']), 'val' => $day['absent']];
                $ptsLeave[] = ['x' => $x, 'y' => $yFn($day['leave']), 'val' => $day['leave']];
                $ptsGate[] = ['x' => $x, 'y' => $yFn($day['gate_pass']), 'val' => $day['gate_pass']];
            }

            $baseY = $padT + $plotH;
            $wavePresent = \App\Support\DashboardCharts::smoothSeries($ptsPresent, $baseY);
            $waveAbsent = \App\Support\DashboardCharts::smoothSeries($ptsAbsent, $baseY);
            $waveLeave = \App\Support\DashboardCharts::smoothSeries($ptsLeave, $baseY);
            $waveGate = \App\Support\DashboardCharts::smoothSeries($ptsGate, $baseY);
        @endphp

        {{-- Chart Type 1: Multi-Series Smooth Spline Area + Lollipop + Heat Intensity Strip --}}
        <section class="card dash-block dp-chart-card" id="dpMainChart" data-mode="wave">
            <header class="dp-card-head">
                <div>
                    <h3>{{ $chartTitle }}</h3>
                    <span class="mu">{{ __('Interactive Spline Wave, Stem Lollipops & Attendance Heat Strip') }}</span>
                </div>
                <div class="dp-chart-tabs" role="tablist" aria-label="{{ __('Chart view') }}">
                    <button type="button" class="dp-tab on" data-chart-mode="wave">{{ __('Wave Area') }}</button>
                    <button type="button" class="dp-tab" data-chart-mode="lollipop">{{ __('Stem Lollipops') }}</button>
                    <button type="button" class="dp-tab" data-chart-mode="heatmap">{{ __('Intensity Grid') }}</button>
                </div>
            </header>

            <div class="cb">
                {{-- Mode 1: Multi-Series Smooth SVG Bezier Wave & Area Chart --}}
                <div class="dp-mode-panel" data-mode-panel="wave">
                    <div class="dp-wave-wrap">
                        <svg class="dp-wave-svg" viewBox="0 0 {{ (int) $svgW }} {{ (int) $svgH }}" preserveAspectRatio="none" role="img" aria-label="{{ $chartTitle }}">
                            <defs>
                                <linearGradient id="gradPresent" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stop-color="#0D9488" stop-opacity="0.34" />
                                    <stop offset="100%" stop-color="#0D9488" stop-opacity="0.02" />
                                </linearGradient>
                                <linearGradient id="gradAbsent" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stop-color="#E11D48" stop-opacity="0.20" />
                                    <stop offset="100%" stop-color="#E11D48" stop-opacity="0.01" />
                                </linearGradient>
                                <linearGradient id="gradLeave" x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="0%" stop-color="#4F46E5" stop-opacity="0.22" />
                                    <stop offset="100%" stop-color="#4F46E5" stop-opacity="0.01" />
                                </linearGradient>
                            </defs>

                            {{-- Horizontal Guide Grid --}}
                            @foreach([0, 0.25, 0.5, 0.75, 1] as $tick)
                                @php $gy = round($padT + $plotH * (1 - $tick), 2); @endphp
                                <line x1="{{ $padL }}" y1="{{ $gy }}" x2="{{ $svgW - $padR }}" y2="{{ $gy }}" class="dp-grid-line" />
                                <text x="{{ $padL - 8 }}" y="{{ $gy + 4 }}" text-anchor="end" class="dp-axis-lbl">{{ (int) round($waveMax * $tick) }}</text>
                            @endforeach

                            {{-- Area & Smooth Splines --}}
                            @if($wavePresent['area'])
                                <path d="{{ $wavePresent['area'] }}" fill="url(#gradPresent)" />
                                <path d="{{ $wavePresent['line'] }}" fill="none" stroke="#0D9488" stroke-width="2.6" stroke-linecap="round" />
                            @endif
                            @if($waveLeave['area'])
                                <path d="{{ $waveLeave['area'] }}" fill="url(#gradLeave)" />
                                <path d="{{ $waveLeave['line'] }}" fill="none" stroke="#4F46E5" stroke-width="2.1" stroke-linecap="round" />
                            @endif
                            @if($waveAbsent['area'])
                                <path d="{{ $waveAbsent['area'] }}" fill="url(#gradAbsent)" />
                                <path d="{{ $waveAbsent['line'] }}" fill="none" stroke="#E11D48" stroke-width="2" stroke-linecap="round" />
                            @endif
                            @if($waveGate['line'])
                                <path d="{{ $waveGate['line'] }}" fill="none" stroke="#0284C7" stroke-width="2" stroke-dasharray="4 3" stroke-linecap="round" />
                            @endif

                            {{-- Glowing Vertex Dots --}}
                            @foreach($ptsPresent as $idx => $pt)
                                <circle cx="{{ round($pt['x'], 2) }}" cy="{{ round($pt['y'], 2) }}" r="{{ $span > 18 ? 2.5 : 3.8 }}" fill="#0D9488" stroke="#fff" stroke-width="1.5" />
                                @if($ptsAbsent[$idx]['val'] > 0)
                                    <circle cx="{{ round($ptsAbsent[$idx]['x'], 2) }}" cy="{{ round($ptsAbsent[$idx]['y'], 2) }}" r="{{ $span > 18 ? 2 : 3.2 }}" fill="#E11D48" stroke="#fff" stroke-width="1.2" />
                                @endif
                                @if($ptsLeave[$idx]['val'] > 0)
                                    <circle cx="{{ round($ptsLeave[$idx]['x'], 2) }}" cy="{{ round($ptsLeave[$idx]['y'], 2) }}" r="{{ $span > 18 ? 2 : 3.2 }}" fill="#4F46E5" stroke="#fff" stroke-width="1.2" />
                                @endif
                                @if($ptsGate[$idx]['val'] > 0)
                                    <circle cx="{{ round($ptsGate[$idx]['x'], 2) }}" cy="{{ round($ptsGate[$idx]['y'], 2) }}" r="{{ $span > 18 ? 2 : 3.2 }}" fill="#0284C7" stroke="#fff" stroke-width="1.2" />
                                @endif
                            @endforeach
                        </svg>

                        {{-- Interactive Crosshair Columns Overlay for Floating Tooltips --}}
                        <div class="dp-wave-hits" style="--days: {{ max(1, $span) }}">
                            @foreach($pulse['week'] as $day)
                                @php
                                    $markedDay = $day['present'] + $day['absent'] + $day['other'];
                                    $rateDay = $markedDay > 0 ? (int) round(($day['present'] / $markedDay) * 100) : 0;
                                    $showLbl = $span <= 14 || $day['show_month'] || $day['is_today'] || $loop->last;
                                @endphp
                                <div class="dp-wave-hit {{ $day['is_today'] ? 'is-today' : '' }}">
                                    <span class="dp-hit-line"></span>
                                    <span class="da-tip dp-tip-cool">
                                        <strong>{{ $day['full'] }} · {{ $rateDay }}%</strong>
                                        <span><i style="background:#0D9488"></i>{{ __('Present') }} <b>{{ $day['present'] }}</b></span>
                                        <span><i style="background:#4F46E5"></i>{{ __('On Leave') }} <b>{{ $day['leave'] }}</b></span>
                                        <span><i style="background:#E11D48"></i>{{ __('Absent') }} <b>{{ $day['absent'] }}</b></span>
                                        <span><i style="background:#0284C7"></i>{{ __('Gate Pass') }} <b>{{ $day['gate_pass'] }}</b></span>
                                        <span><i style="background:#D97706"></i>{{ __('Half Day') }} <b>{{ $day['half_day'] }}</b></span>
                                    </span>
                                    <small>{{ $showLbl ? ($span > 14 ? $day['label'].' '.$day['month'] : $day['label']) : '' }}</small>
                                </div>
                            @endforeach
                        </div>
                    </div>
                    <div class="da-key dp-key-cool">
                        <span><i style="background:#0D9488"></i> {{ __('Present') }}</span>
                        <span><i style="background:#4F46E5"></i> {{ __('On Leave') }}</span>
                        <span><i style="background:#E11D48"></i> {{ __('Absent') }}</span>
                        <span><i style="background:#0284C7"></i> {{ __('Gate Pass (dashed)') }}</span>
                    </div>
                </div>

                {{-- Mode 2: Stem & Lollipop Markers (Unique Visual Alternative to Bars) --}}
                <div class="dp-mode-panel" data-mode-panel="lollipop" hidden>
                    <div class="dp-lolli-grid" style="--days: {{ max(1, $span) }}">
                        @foreach($pulse['week'] as $day)
                            @php
                                $pPct = round(($day['present'] / $waveMax) * 100);
                                $aPct = round(($day['absent'] / $waveMax) * 100);
                                $gPct = round(($day['gate_pass'] / $waveMax) * 100);
                                $showLbl = $span <= 14 || $day['show_month'] || $day['is_today'] || $loop->last;
                            @endphp
                            <div class="dp-lolli-col {{ $day['is_today'] ? 'is-today' : '' }}">
                                <div class="dp-lolli-stage">
                                    <div class="dp-stem is-teal" style="height:{{ $pPct }}%"><span class="dp-orb"></span></div>
                                    <div class="dp-stem is-indigo" style="height:{{ round(($day['leave'] / $waveMax) * 100) }}%"><span class="dp-orb"></span></div>
                                    <div class="dp-stem is-rose" style="height:{{ $aPct }}%"><span class="dp-orb"></span></div>
                                    <div class="dp-stem is-sky" style="height:{{ $gPct }}%"><span class="dp-orb"></span></div>
                                </div>
                                <span class="da-tip dp-tip-cool">
                                    <strong>{{ $day['full'] }}</strong>
                                    <span><i style="background:#0D9488"></i>{{ __('Present') }} <b>{{ $day['present'] }}</b></span>
                                    <span><i style="background:#4F46E5"></i>{{ __('Leave') }} <b>{{ $day['leave'] }}</b></span>
                                    <span><i style="background:#E11D48"></i>{{ __('Absent') }} <b>{{ $day['absent'] }}</b></span>
                                    <span><i style="background:#0284C7"></i>{{ __('Gate Pass') }} <b>{{ $day['gate_pass'] }}</b></span>
                                </span>
                                <small>{{ $showLbl ? $day['label'] : '' }}</small>
                            </div>
                        @endforeach
                    </div>
                    <div class="da-key dp-key-cool">
                        <span><i style="background:#0D9488"></i> {{ __('Present') }}</span>
                        <span><i style="background:#4F46E5"></i> {{ __('Leave') }}</span>
                        <span><i style="background:#E11D48"></i> {{ __('Absent') }}</span>
                        <span><i style="background:#0284C7"></i> {{ __('Gate Pass') }}</span>
                    </div>
                </div>

                {{-- Mode 3: Daily Attendance Intensity Heat Matrix --}}
                <div class="dp-mode-panel" data-mode-panel="heatmap" hidden>
                    <div class="dp-heat-grid">
                        @foreach($pulse['week'] as $day)
                            @php
                                $markedDay = $day['present'] + $day['absent'] + $day['other'];
                                $rateDay = $markedDay > 0 ? (int) round(($day['present'] / $markedDay) * 100) : 0;
                                $tier = $markedDay === 0 ? 'h-0' : ($rateDay >= 85 ? 'h-4' : ($rateDay >= 65 ? 'h-3' : ($rateDay >= 40 ? 'h-2' : 'h-1')));
                            @endphp
                            <div class="dp-heat-tile {{ $tier }} {{ $day['is_today'] ? 'is-today' : '' }}">
                                <div class="dp-heat-top">
                                    <span>{{ $day['full'] }}</span>
                                    <strong>{{ $rateDay }}%</strong>
                                </div>
                                <div class="dp-heat-meta">
                                    <span>P: <b>{{ $day['present'] }}</b></span>
                                    <span>A: <b>{{ $day['absent'] }}</b></span>
                                    <span>L: <b>{{ $day['leave'] }}</b></span>
                                    <span>GP: <b>{{ $day['gate_pass'] }}</b></span>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        </section>

        @php
            $rangeSlices = [
                ['label' => 'Present', 'total' => $weekPresent, 'color' => '#0D9488'],
                ['label' => 'On Leave', 'total' => $weekLeave, 'color' => '#4F46E5'],
                ['label' => 'Half Day', 'total' => $weekHalf, 'color' => '#D97706'],
                ['label' => 'Absent', 'total' => $weekAbsent, 'color' => '#E11D48'],
                ['label' => 'Holiday / Off', 'total' => max(0, $weekOther - $weekHalf - (int) $weekCollection->sum('leave_att')), 'color' => '#64748B'],
            ];
            $sliceTotal = max(1, collect($rangeSlices)->sum('total'));
            foreach ($rangeSlices as &$row) {
                $pct = round(($row['total'] / $sliceTotal) * 100, 1);
                $row['share'] = ($pct > 0 && $pct < 1) ? '<1' : (string) (int) round($pct);
            }
            unset($row);
            $ringSegments = \App\Support\DashboardCharts::radialSegments($rangeSlices, 52.0, 4.0);

            $shiftTotal = max(1, $pulse['shifts']['day'] + $pulse['shifts']['night']);
            $dayShare = (int) round(($pulse['shifts']['day'] / $shiftTotal) * 100);
            $nightShare = (int) round(($pulse['shifts']['night'] / $shiftTotal) * 100);
            $arcLen = round(M_PI * 64, 2); // semicircle r=64
            $dayArc = round(($dayShare / 100) * $arcLen, 2);
            $nightArc = round(($nightShare / 100) * $arcLen, 2);

            $srcMachine = (int) ($pulse['sources']['machine'] ?? 0);
            $srcManual = (int) ($pulse['sources']['manual'] ?? 0);
            $srcTotal = max(1, $srcMachine + $srcManual);
            $srcMachinePct = (int) round(($srcMachine / $srcTotal) * 100);
        @endphp

        {{-- Three Distinct Chart Cards: SVG Radial Ring + Symmetrical Leave/GP Butterfly + SVG Semi-Gauge --}}
        <div class="g c3 dp-trio mb-3">
            {{-- Chart Type 2: Rounded-Cap SVG Multi-Segment Radial Ring --}}
            <section class="card">
                <header><h3>{{ __('Attendance mix') }}</h3><span class="mu">{{ $rangeLabel }}</span></header>
                <div class="cb dp-ring-layout">
                    <div class="dp-ring-box">
                        <svg viewBox="0 0 132 132" class="dp-ring-svg" role="img" aria-label="{{ __('Attendance mix') }}">
                            <circle cx="66" cy="66" r="52" fill="none" stroke="var(--bg)" stroke-width="12" />
                            @forelse($ringSegments as $seg)
                                <circle
                                    cx="66"
                                    cy="66"
                                    r="52"
                                    fill="none"
                                    stroke="{{ $seg['color'] }}"
                                    stroke-width="12"
                                    stroke-linecap="round"
                                    stroke-dasharray="{{ $seg['dash'] }}"
                                    stroke-dashoffset="{{ $seg['offset'] }}"
                                    transform="rotate(-90 66 66)"
                                >
                                    <title>{{ __($seg['label']) }}: {{ $seg['total'] }} ({{ $seg['share'] }}%)</title>
                                </circle>
                            @empty
                                <circle cx="66" cy="66" r="52" fill="none" stroke="var(--bd)" stroke-width="12" />
                            @endforelse
                        </svg>
                        <div class="dp-ring-center">
                            <b>{{ $rangeRate }}%</b>
                            <small>{{ __('Present') }}</small>
                        </div>
                    </div>
                    <div class="dp-ring-legend">
                        @forelse($ringSegments as $seg)
                            <div class="dp-ring-row">
                                <span class="dp-dot" style="background:{{ $seg['color'] }}"></span>
                                <span>{{ __($seg['label']) }}</span>
                                <b>{{ $seg['total'] }}</b>
                                <small>{{ $seg['share'] }}%</small>
                            </div>
                        @empty
                            <div class="text-muted small">{{ __('No saved attendance in this range.') }}</div>
                        @endforelse
                    </div>
                </div>
            </section>

            {{-- Chart Type 3: Diverging Leave & Gate Pass Butterfly Matrix + Mini Gauges --}}
            <section class="card">
                <header><h3>{{ __('Leave & Gate Pass Analysis') }}</h3><span class="mu">{{ $rangeLabel }}</span></header>
                <div class="cb dp-butterfly-card">
                    @php
                        $lvTotal = (int) ($lvSummary['total'] ?? 0);
                        $gpTotal = (int) ($gpSummary['total'] ?? 0);
                        $bfScale = max(1, (int) ($lvSummary['approved'] ?? 0), (int) ($lvSummary['pending'] ?? 0), (int) ($lvSummary['rejected'] ?? 0), (int) ($gpSummary['personal'] ?? 0), (int) ($gpSummary['office'] ?? 0), (int) ($gpSummary['early_leave'] ?? 0));
                        $bfPairs = [
                            ['left_lbl' => __('Approved Leave'), 'left' => (int) ($lvSummary['approved'] ?? 0), 'left_col' => '#4F46E5', 'right_lbl' => __('Personal Pass'), 'right' => (int) ($gpSummary['personal'] ?? 0), 'right_col' => '#0284C7'],
                            ['left_lbl' => __('Pending Leave'), 'left' => (int) ($lvSummary['pending'] ?? 0), 'left_col' => '#D97706', 'right_lbl' => __('Office Pass'), 'right' => (int) ($gpSummary['office'] ?? 0), 'right_col' => '#0D9488'],
                            ['left_lbl' => __('Rejected Leave'), 'left' => (int) ($lvSummary['rejected'] ?? 0), 'left_col' => '#E11D48', 'right_lbl' => __('Early Leave'), 'right' => (int) ($gpSummary['early_leave'] ?? 0), 'right_col' => '#7C3AED'],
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

            {{-- Chart Type 4: SVG Semicircle Gauge (Day / Night) + Machine vs Manual Source Ring --}}
            <section class="card">
                <header><h3>{{ __('Day and night') }} &amp; {{ __('Source') }}</h3><span class="mu">{{ $activeNow }} {{ __('active') }}</span></header>
                <div class="cb dp-gauge-wrap">
                    <div class="dp-semi-box">
                        <svg viewBox="0 0 160 92" class="dp-semi-svg" role="img" aria-label="{{ __('Day') }} {{ $dayShare }}%, {{ __('Night') }} {{ $nightShare }}%">
                            <path d="M 16 80 A 64 64 0 0 1 144 80" fill="none" stroke="var(--bg)" stroke-width="14" stroke-linecap="round" />
                            <path d="M 16 80 A 64 64 0 0 1 144 80" fill="none" stroke="#0EA5E9" stroke-width="14" stroke-linecap="round" stroke-dasharray="{{ $dayArc }} {{ $arcLen }}" />
                            @if($nightArc > 0)
                                <path d="M 16 80 A 64 64 0 0 1 144 80" fill="none" stroke="#6366F1" stroke-width="14" stroke-linecap="round" stroke-dasharray="{{ $nightArc }} {{ $arcLen }}" stroke-dashoffset="-{{ $dayArc }}" />
                            @endif
                        </svg>
                        <div class="dp-semi-center">
                            <b>{{ $dayShare }}%</b>
                            <small>{{ __('Day') }}</small>
                        </div>
                    </div>
                    <div class="dp-mini-stats justify-content-center">
                        <span class="dp-pill-cool is-sky"><i style="background:#0EA5E9"></i> {{ __('Day') }}: <b>{{ $pulse['shifts']['day'] }}</b> ({{ $dayShare }}%)</span>
                        <span class="dp-pill-cool is-indigo"><i style="background:#6366F1"></i> {{ __('Night') }}: <b>{{ $pulse['shifts']['night'] }}</b> ({{ $nightShare }}%)</span>
                    </div>
                    <div class="dp-src-row">
                        <div class="dp-split-title"><small>{{ __('Machine (A) vs Manual (M)') }}</small><span>{{ $srcMachinePct }}% {{ __('Machine') }}</span></div>
                        <div class="da-track">
                            <span class="da-seg" style="width:{{ $srcMachinePct }}%"><i style="background:#0D9488"></i></span>
                            <span class="da-seg" style="width:{{ max(0, 100 - $srcMachinePct) }}%"><i style="background:#64748B"></i></span>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    @endif

    @if($isSelfView && ! empty($selfTimeline['days']))
        <section class="card dash-block">
            <header><h3>{{ __('My Daily Attendance Log') }}</h3><span class="mu">{{ $rangeLabel }} · {{ __('Worked:') }} {{ $totalWorkedLabel }}</span></header>
            <div class="tw da-days">
                <table>
                    <thead>
                        <tr>
                            <th>{{ __('Date') }}</th>
                            <th>{{ __('In') }}</th>
                            <th>{{ __('Out') }}</th>
                            <th>{{ __('Worked') }}</th>
                            <th>{{ __('Gate Pass') }}</th>
                            <th>{{ __('Source') }}</th>
                            <th>{{ __('Status') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach($selfTimeline['days'] as $dayRow)
                            <tr class="{{ $dayRow['is_today'] ? 'is-today' : '' }}">
                                <td>{{ $dayRow['label'] }}</td>
                                <td>{{ $dayRow['punch_in'] }}</td>
                                <td>{{ $dayRow['punch_out'] }}</td>
                                <td><strong>{{ $dayRow['worked'] }}</strong></td>
                                <td>{{ $dayRow['gate_passes'] > 0 ? $dayRow['gate_passes'] : '—' }}</td>
                                <td>@if($dayRow['source'])<span class="b">{{ $dayRow['source'] }}</span>@else — @endif</td>
                                <td><span class="b {{ $dayRow['status'] === 'present' ? 'ok' : ($dayRow['status'] === 'absent' ? 'er' : ($dayRow['status'] === 'on_leave' || $dayRow['status'] === 'half_day' ? 'wn' : '')) }}">{{ str_replace('_', ' ', ucfirst($dayRow['status'])) }}</span></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    {{-- Chart Type 5: Department Circular Score Rings Tile Grid + Daily Numbers Table --}}
    <div class="g c2 dash-block">
        <section class="card">
            <header>
                <div>
                    <h3>{{ __('Employees by department') }}</h3>
                    <span class="mu">{{ $countedEmployees }} {{ __('in scope') }} · {{ __('Click any department tile to filter') }}</span>
                </div>
                @if($selectedDepartmentId)
                    <button type="button" class="btn sm" data-dash-dept="">{{ __('Show all') }}</button>
                @endif
            </header>
            <div class="cb dp-dept-grid">
                @forelse($departmentRows as $row)
                    @php
                        $deptShare = $countedEmployees > 0 ? (int) round(($row->total / $countedEmployees) * 100) : 0;
                        $ringCirc = round(2 * M_PI * 19, 2);
                        $rateDash = round(($row->attendance_rate / 100) * $ringCirc, 2);
                    @endphp
                    <div class="dp-dept-tile {{ (int) $selectedDepartmentId === (int) $row->id ? 'is-picked' : '' }}" data-dash-dept="{{ $row->id }}" role="button" tabindex="0">
                        <div class="dp-dept-ring">
                            <svg viewBox="0 0 46 46">
                                <circle cx="23" cy="23" r="19" fill="none" stroke="var(--bd)" stroke-width="4.5" />
                                <circle cx="23" cy="23" r="19" fill="none" stroke="#0D9488" stroke-width="4.5" stroke-linecap="round" stroke-dasharray="{{ $rateDash }} {{ $ringCirc }}" transform="rotate(-90 23 23)" />
                            </svg>
                            <span>{{ $row->attendance_rate }}%</span>
                        </div>
                        <div class="dp-dept-copy">
                            <div class="dp-dept-title">
                                <strong>{{ $row->name }}</strong>
                                <em>{{ $row->total }} ({{ $deptShare }}%)</em>
                            </div>
                            <div class="dp-dept-nums">
                                <span style="color:#0D9488">P: {{ (int) $row->present_count }}</span>
                                <span style="color:#E11D48">A: {{ (int) $row->absent_count }}</span>
                                <span style="color:#4F46E5">L: {{ (int) $row->leave_count }}</span>
                                <span style="color:#0284C7">GP: {{ (int) $row->gate_pass_count }}</span>
                            </div>
                        </div>
                    </div>
                @empty
                    <span style="color:var(--mu)">{{ __('No departments yet.') }}</span>
                @endforelse
            </div>
        </section>

        @if($pulse)
            <section class="card">
                <header><h3>{{ $tableTitle }}</h3><span class="mu">{{ $rangeLabel }}</span></header>
                <div class="tw da-days">
                    <table>
                        <thead><tr><th>{{ __('Day') }}</th><th>{{ __('Present') }}</th><th>{{ __('Absent') }}</th><th>{{ __('Leave') }}</th><th>{{ __('GP') }}</th><th>{{ __('Other') }}</th></tr></thead>
                        <tbody>
                        @foreach($pulse['week'] as $day)
                            <tr class="{{ $day['is_today'] ? 'is-today' : '' }}">
                                <td>{{ $day['full'] }}{{ $day['is_today'] ? ' · '.__('Today') : '' }}</td>
                                <td><strong>{{ $day['present'] }}</strong></td>
                                <td>{{ $day['absent'] }}</td>
                                <td>{{ $day['leave'] }}</td>
                                <td>{{ $day['gate_pass'] }}</td>
                                <td>{{ $day['other'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                        <tfoot>
                        <tr class="da-total">
                            <td>{{ __('Total') }}</td>
                            <td>{{ $weekPresent }}</td>
                            <td>{{ $weekAbsent }}</td>
                            <td>{{ $weekLeave }}</td>
                            <td>{{ $weekGatePasses }}</td>
                            <td>{{ $weekOther }}</td>
                        </tr>
                        </tfoot>
                    </table>
                </div>
            </section>
        @endif
    </div>

    {{-- Chart Type 6: Role Lollipop Stem Matrix + Workforce in Scope --}}
    @if(! $isSelfView)
        <div class="g c2 dash-block">
            <section class="card">
                <header><h3>{{ __('Workforce by Role') }}</h3><span class="mu">{{ $focusTitle }} {{ __('present / absent stems') }}</span></header>
                <div class="cb dp-role-list">
                    @php $maxRoleTotal = max(1, collect($roleRows)->max('total') ?? 1); @endphp
                    @forelse($roleRows as $roleRow)
                        @php
                            $roleShare = $countedEmployees > 0 ? (int) round(($roleRow['total'] / $countedEmployees) * 100) : 0;
                            $totalPct = round(($roleRow['total'] / $maxRoleTotal) * 100);
                            $presPct = round(($roleRow['present'] / $maxRoleTotal) * 100);
                        @endphp
                        <div class="dp-role-row">
                            <div class="dp-role-top">
                                <strong>{{ $roleRow['name'] }}</strong>
                                <span><b>{{ $roleRow['total'] }}</b> ({{ $roleShare }}%) · <em style="color:#0D9488">P:{{ $roleRow['present'] }}</em> / <em style="color:#E11D48">A:{{ $roleRow['absent'] }}</em></span>
                            </div>
                            <div class="dp-role-track">
                                <span class="dp-role-stem" style="width:{{ $totalPct }}%"></span>
                                <span class="dp-role-pin" style="left:{{ $totalPct }}%" title="{{ __('Headcount') }}: {{ $roleRow['total'] }}"></span>
                                @if($roleRow['present'] > 0)
                                    <span class="dp-role-dot is-present" style="left:{{ $presPct }}%" title="{{ __('Present') }}: {{ $roleRow['present'] }}"></span>
                                @endif
                            </div>
                        </div>
                    @empty
                        <span style="color:var(--mu)">{{ __('No role breakdown available.') }}</span>
                    @endforelse
                </div>
            </section>

            <section class="card">
                <header><h3>{{ __('Employees in Scope') }}</h3><a class="btn sm" href="{{ route('employees.index') }}">{{ __('View all') }}</a></header>
                <div class="tw">
                    <table>
                        <thead><tr><th>{{ __('Employee') }}</th><th>{{ __('Department') }}</th><th>{{ __('Status') }}</th></tr></thead>
                        <tbody>
                        @forelse($recentEmployees as $employee)
                            @php
                                $status = $employee->employmentStatus?->name ?? '—';
                                $badge = $employee->employmentStatus?->is_exit ? 'er' : (str_contains(strtolower($status), 'probation') ? 'wn' : 'ok');
                            @endphp
                            <tr class="cl" onclick="location.href='{{ route('employees.show', $employee) }}'">
                                <td>
                                    <div class="who">
                                        <x-employee-avatar :employee="$employee" :size="28" />
                                        <div><b>{{ $employee->full_name }}</b><small>{{ $employee->employee_code }}@if($employee->role) · {{ $employee->role->name }}@endif</small></div>
                                    </div>
                                </td>
                                <td>{{ $employee->department?->name }}</td>
                                <td><span class="b {{ $badge }}">{{ $status }}</span></td>
                            </tr>
                        @empty
                            <tr><td colspan="3" style="text-align:center;color:var(--mu);padding:32px">{{ __('No employees in your scope yet.') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        @if($recentAudits->isNotEmpty())
            <section class="card">
                <header><h3>{{ __('Recent activity') }}</h3><span class="mu">{{ $rangeFrom->translatedFormat('j M') }} – {{ $rangeTo->translatedFormat('j M') }}</span></header>
                <div class="dash-feed">
                    @foreach($recentAudits as $log)
                        <div class="li">
                            <span class="av" style="--h:{{ abs(crc32($log->user?->name ?? 'System')) % 360 }};width:28px;height:28px">{{ strtoupper(mb_substr($log->user?->name ?? 'S', 0, 1)) }}</span>
                            <div class="f"><b>{{ $log->user?->name ?? 'System' }}</b> {{ str_replace('_', ' ', $log->event) }}<small>{{ $log->created_at?->diffForHumans() }}</small></div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif
    @endif
</div>
