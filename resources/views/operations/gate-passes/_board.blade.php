@php
    $statusLabels = [
        'pending' => __('Pending'),
        'approved' => __('Approved'),
        'rejected' => __('Rejected'),
        'expired' => __('Expired'),
        'cancelled' => __('Cancelled'),
    ];
    $hasFilters = $filters['q'] !== '' || $filters['status'] !== '' || $filters['date'] !== '' || $filters['work_type'] !== '' || $filters['employee_id'] || $filters['today'];
@endphp
<div id="gpBoard">
    <div class="lv-stats g c4">
        <a class="card kp" href="{{ route('gate-passes.index', ['status' => 'pending']) }}" data-gp-filter>
            <small>{{ __('New requested') }}</small>
            <b>{{ $stats['pending'] }}</b>
            <span>{{ __('Waiting for approval') }}</span>
        </a>
        <a class="card kp" href="{{ route('gate-passes.index', ['status' => 'approved', 'today' => 1]) }}" data-gp-filter>
            <small>{{ __('Approved today') }}</small>
            <b>{{ $stats['approved_today'] }}</b>
            <span>{{ __('Decided today') }}</span>
        </a>
        <a class="card kp" href="{{ route('gate-passes.index', ['status' => 'approved']) }}" data-gp-filter>
            <small>{{ __('Active now') }}</small>
            <b>{{ $stats['active'] }}</b>
            <span>{{ __('Still valid') }}</span>
        </a>
        <a class="card kp" href="{{ route('gate-passes.index') }}" data-gp-filter>
            <small>{{ __('Total passes') }}</small>
            <b>{{ $stats['total'] }}</b>
            <span>{{ __('In your scope') }}</span>
        </a>
    </div>

    @if($pendingToday->isNotEmpty())
        <section class="card gp-today">
            <header>
                <div>
                    <h3>{{ __('Today\'s pending passes') }}</h3>
                    <p>{{ __('Only people under you. Your own pass is not listed here.') }}</p>
                </div>
            </header>
            <div class="cb gp-today-list">
                @foreach($pendingToday as $row)
                    @php $reqBy = \App\Support\PayrollMath::actorSummary($row->creator, $row->created_at); @endphp
                    <article class="gp-req">
                        <a class="gp-req-main" href="{{ route('gate-passes.show', $row) }}">
                            <x-employee-avatar :employee="$row->employee" :size="36" />
                            <div>
                                <b>{{ $row->employee?->full_name }}</b>
                                <small>{{ $row->employee?->employee_code }} · {{ $row->work_type_label }} · {{ $row->formatted_out_time }} · {{ $row->duration_label }}</small>
                                @if($reqBy)
                                    <small class="gp-req-meta">{{ __('Requested by') }} {{ $reqBy['name'] }} ({{ $reqBy['code'] }}) · {{ $reqBy['at'] }}</small>
                                @endif
                            </div>
                            <span class="b wn">{{ __('Pending') }}</span>
                        </a>
                        @include('operations.gate-passes._actions', ['row' => $row, 'canDecide' => $canDecide, 'live' => true, 'wrap' => 'gp-req-ops'])
                    </article>
                @endforeach
            </div>
        </section>
    @elseif(auth()->user()->employee?->isSupervisor())
        <section class="card gp-today gp-today-empty">
            <div class="cb" style="color:var(--mu)">{{ __('No pending Gate Pass from people under you today.') }}</div>
        </section>
    @endif

    <section class="card el lv" id="gatePassList">
        <form class="tbar el-bar lv-bar" method="get" action="{{ route('gate-passes.index') }}" id="gatePassFilters" data-ajax-filter>
            <div class="el-find">
                <div class="sr el-search lv-search">
                    <span><x-i name="search" /></span>
                    <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="{{ __('Search employee or GP number…') }}" autocomplete="off">
                </div>
                <button class="btn el-filter-open {{ $hasFilters ? 'on' : '' }}" id="elFilterOpen" type="button" aria-controls="elFilterSheet" aria-expanded="false" aria-label="{{ __('Filter') }}">
                    <x-i name="set" :size="18" />
                </button>
            </div>
            <div class="el-sheet" id="elFilterSheet">
                <div class="el-sheet-bar">
                    <b>{{ __('Filters') }}</b>
                    <button class="ib" id="elFilterClose" type="button" aria-label="{{ __('Close filters') }}">×</button>
                </div>
                <select class="in" name="work_type" data-filter form="gatePassFilters">
                    <option value="">{{ __('All types') }}</option>
                    <option value="personal" @selected($filters['work_type'] === 'personal')>{{ __('Personal Work') }}</option>
                    <option value="office" @selected($filters['work_type'] === 'office')>{{ __('Office Work') }}</option>
                </select>
                <select class="in" name="status" data-filter form="gatePassFilters">
                    <option value="">{{ __('All statuses') }}</option>
                    @foreach($statusLabels as $value => $label)
                        <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <select class="in" name="employee_id" data-filter form="gatePassFilters">
                    <option value="">All employees</option>
                    @foreach($employees as $employee)
                        <option value="{{ $employee->id }}" @selected((string) $filters['employee_id'] === (string) $employee->id)>{{ $employee->employee_code }} — {{ $employee->full_name }}</option>
                    @endforeach
                </select>
                <input class="in" type="date" name="date" value="{{ $filters['date'] }}" data-filter form="gatePassFilters">
                <label class="lv-check"><input type="checkbox" name="today" value="1" @checked($filters['today']) data-filter form="gatePassFilters"><span>Today</span></label>
                <div class="el-sheet-actions">
                    <a class="btn el-reset lv-reset" href="{{ route('gate-passes.index') }}" title="Reset filters" data-gp-filter>
                        <x-i name="reset" :size="14" />{{ __('Reset') }}
                    </a>
                    <button class="btn pr" id="elFilterApply" type="submit" form="gatePassFilters">{{ __('Apply') }}</button>
                </div>
            </div>
            <div class="el-sheet-bg" id="elFilterBg"></div>
            <div class="sp"></div>
            <span class="lv-meta">{{ $passes->total() }} {{ \Illuminate\Support\Str::plural('pass', $passes->total()) }}</span>
        </form>

        <div data-live-list="gate-passes" data-page="{{ $passes->currentPage() }}" data-last="{{ $passes->lastPage() }}">
        <div class="tw lv-table">
            <table>
                <thead>
                    <tr>
                        <th>{{ __('Pass') }}</th>
                        <th>{{ __('Employee') }}</th>
                        <th>{{ __('Out') }}</th>
                        <th>{{ __('Duration') }}</th>
                        <th>{{ __('Type') }}</th>
                        <th>{{ __('Reason') }}</th>
                        <th>{{ __('Requested by') }}</th>
                        <th>{{ __('Approved / Decided by') }}</th>
                        <th>{{ __('Status') }}</th>
                        <th class="lv-act">{{ __('Action') }}</th>
                    </tr>
                </thead>
                <tbody data-list-rows>
                @forelse($passes as $row)
                    @php
                        $creator = \App\Support\PayrollMath::actorSummary($row->creator, $row->created_at);
                        $hasDecision = $row->decided_at !== null || $row->decider !== null;
                        $approver = $hasDecision ? \App\Support\PayrollMath::actorSummary($row->decider, $row->decided_at) : null;
                        $decisionVerb = match ($row->status) {
                            \App\Models\GatePass::STATUS_REJECTED => __('Rejected'),
                            \App\Models\GatePass::STATUS_CANCELLED => __('Cancelled'),
                            default => __('Approved'),
                        };
                    @endphp
                    <tr class="cl {{ $row->isPending() ? 'lv-row-pending' : '' }}" onclick="if(!event.target.closest('form,button,a')) location.href='{{ route('gate-passes.show', $row) }}'">
                        <td>
                            <b>{{ $row->number }}</b>
                            <small>{{ $row->formatted_date }}</small>
                        </td>
                        <td>
                            @if($row->employee)
                                <div class="who">
                                    <x-employee-avatar :employee="$row->employee" :size="32" />
                                    <div>
                                        <b>{{ $row->employee->full_name }}</b>
                                        <small>{{ $row->employee->employee_code }}@if($row->employee->department) · {{ $row->employee->department->name }}@endif</small>
                                    </div>
                                </div>
                            @endif
                        </td>
                        <td>{{ $row->formatted_out_time }}</td>
                        <td>{{ $row->duration_label }}</td>
                        <td>{{ $row->work_type_label }}</td>
                        <td>
                            <span class="lv-reason" title="{{ $row->reason }}">{{ \Illuminate\Support\Str::limit($row->reason, 40) }}</span>
                            @if(($row->isRejected() || $row->isCancelled()) && $row->decision_note)
                                <small class="ad-reason-inline">{{ __('Reason') }}: {{ \Illuminate\Support\Str::limit($row->decision_note, 45) }}</small>
                            @endif
                        </td>
                        <td class="ad-actor-cell gp-actor-cell">
                            @if($creator)
                                <b>{{ $creator['name'] }} <span class="ad-id-chip">{{ $creator['code'] }}</span></b>
                                <small>{{ $creator['at'] }}</small>
                            @else
                                <span class="ad-muted">—</span>
                            @endif
                        </td>
                        <td class="ad-actor-cell gp-actor-cell">
                            @if($approver)
                                <b>{{ $approver['name'] }} <span class="ad-id-chip">{{ $approver['code'] }}</span></b>
                                <small class="{{ ($row->isRejected() || $row->isCancelled()) ? 'gp-decided-rej' : '' }}">{{ $decisionVerb }} · {{ $approver['at'] }}</small>
                            @elseif($row->isPending())
                                <span class="ad-muted">{{ __('Waiting approval') }}</span>
                            @else
                                <span class="ad-muted">—</span>
                            @endif
                        </td>
                        <td><span class="b {{ $row->status_badge }}">{{ $row->status_label }}</span></td>
                        <td class="lv-act" onclick="event.stopPropagation()">
                            @include('operations.gate-passes._actions', ['row' => $row, 'canDecide' => $canDecide, 'live' => true])
                        </td>
                    </tr>
                @empty
                    <tr data-list-empty>
                        <td colspan="10" class="lv-empty-row">{{ __('No Gate Passes match these filters.') }}</td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>

        <div class="el-blocks gp-blocks" data-list-rows>
            @forelse($passes as $row)
                @php
                    $creator = \App\Support\PayrollMath::actorSummary($row->creator, $row->created_at);
                    $hasDecision = $row->decided_at !== null || $row->decider !== null;
                    $approver = $hasDecision ? \App\Support\PayrollMath::actorSummary($row->decider, $row->decided_at) : null;
                    $decisionTitle = match ($row->status) {
                        \App\Models\GatePass::STATUS_REJECTED => __('Rejected by'),
                        \App\Models\GatePass::STATUS_CANCELLED => __('Cancelled by'),
                        default => __('Approved by'),
                    };
                @endphp
                <article class="el-card {{ $row->isPending() ? 'el-pending' : '' }}">
                    <a class="el-card-main" href="{{ route('gate-passes.show', $row) }}">
                        <x-employee-avatar :employee="$row->employee" :size="44" />
                        <div class="el-card-copy">
                            <div class="el-card-title">
                                <b>{{ $row->employee?->full_name ?? '—' }}</b>
                                <span class="b {{ $row->status_badge }}">{{ $row->status_label }}</span>
                            </div>
                            <small>{{ $row->number }} · {{ $row->work_type_label }}</small>
                            <span>{{ $row->formatted_date }} · {{ $row->formatted_out_time }} · {{ $row->duration_label }}</span>
                        </div>
                    </a>
                    <div class="el-card-body">
                        <div class="gp-card-reason">{{ $row->reason }}</div>
                    </div>
                    <div class="gp-card-audit">
                        <div>
                            <small class="gp-audit-lbl">{{ __('Requested by') }}</small>
                            @if($creator)
                                <b>{{ $creator['name'] }} <span class="ad-id-chip">{{ $creator['code'] }}</span></b>
                                <span class="gp-audit-dt">{{ $creator['at'] }}</span>
                            @else
                                <b>—</b>
                            @endif
                        </div>
                        <div>
                            <small class="gp-audit-lbl">{{ $decisionTitle }}</small>
                            @if($approver)
                                <b>{{ $approver['name'] }} <span class="ad-id-chip">{{ $approver['code'] }}</span></b>
                                <span class="gp-audit-dt">{{ $approver['at'] }}</span>
                            @else
                                <b>{{ $row->isPending() ? __('Waiting approval') : '—' }}</b>
                            @endif
                        </div>
                    </div>
                    <footer class="el-card-foot">
                        <span class="el-pill {{ $row->isOfficeWork() ? 'wn' : 'ok' }}">{{ $row->work_type_label }}</span>
                        <div class="el-ops">
                            <a class="ib" href="{{ route('gate-passes.show', $row) }}" title="View" aria-label="{{ __('View') }}"><x-i name="eye" :size="15" /></a>
                            @include('operations.gate-passes._actions', ['row' => $row, 'canDecide' => $canDecide, 'live' => true])
                        </div>
                    </footer>
                </article>
            @empty
                <div class="el-empty" data-list-empty>{{ __('No Gate Passes match these filters.') }}</div>
            @endforelse
        </div>

        @include('partials.list-footer', ['paginator' => $passes])
        </div>
    </section>
</div>
