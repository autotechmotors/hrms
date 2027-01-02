@php
    $actor = auth()->user();
    $statusLabels = [
        'pending' => __('Pending'),
        'approved' => __('Approved'),
        'rejected' => __('Rejected'),
        'expired' => __('Expired'),
        'cancelled' => __('Cancelled'),
    ];
    $todayIso = $todayIso ?? now()->toDateString();
    $isDefaultRange = ($filters['starts_on'] === $todayIso && $filters['ends_on'] === $todayIso && ! ($filters['all_dates'] ?? false));
    $hasFilters = $filters['q'] !== ''
        || $filters['status'] !== ''
        || $filters['work_type'] !== ''
        || ($filters['leave_kind'] ?? '') !== ''
        || ($filters['duration_filter'] ?? '') !== ''
        || ($filters['cutoff_filter'] ?? '') !== ''
        || $filters['employee_id']
        || ! $isDefaultRange;
    $rangeParams = [
        'starts_on' => $filters['starts_on'],
        'ends_on' => $filters['ends_on'],
        'scope' => $filters['scope'],
    ];
    if ($filters['all_dates'] ?? false) {
        $rangeParams['all_dates'] = 1;
    }
    $colCount = $canDecide ? 10 : 9;
@endphp
<div id="gpBoard" data-gp-scope="{{ $filters['scope'] }}" data-gp-total="{{ $passes->total() }}">
    <div class="lv-stats g c4">
        <a class="card kp {{ $filters['status'] === 'pending' ? 'is-active' : '' }}" href="{{ route('gate-passes.index', $rangeParams + ['status' => 'pending']) }}" data-gp-filter>
            <small>{{ __('New requested') }}</small>
            <b>{{ $stats['pending'] }}</b>
            <span>{{ __('Waiting approval in range') }}</span>
        </a>
        <a class="card kp {{ $filters['status'] === 'approved' ? 'is-active' : '' }}" href="{{ route('gate-passes.index', $rangeParams + ['status' => 'approved']) }}" data-gp-filter>
            <small>{{ __('Approved') }}</small>
            <b>{{ $stats['approved_today'] }}</b>
            <span>{{ __('Approved in selected dates') }}</span>
        </a>
        <a class="card kp" href="{{ route('gate-passes.index', $rangeParams + ['status' => 'approved']) }}" data-gp-filter>
            <small>{{ __('Active now') }}</small>
            <b>{{ $stats['active'] }}</b>
            <span>{{ __('Valid right now') }}</span>
        </a>
        <a class="card kp {{ $filters['status'] === '' ? 'is-active' : '' }}" href="{{ route('gate-passes.index', $rangeParams) }}" data-gp-filter>
            <small>{{ __('Total passes') }}</small>
            <b>{{ $stats['total'] }}</b>
            <span>{{ $filters['starts_on'] && $filters['ends_on'] ? ($filters['starts_on'] === $filters['ends_on'] ? \Carbon\Carbon::parse($filters['starts_on'])->format('d M Y') : \Carbon\Carbon::parse($filters['starts_on'])->format('d M').' – '.\Carbon\Carbon::parse($filters['ends_on'])->format('d M Y')) : __('All dates') }}</span>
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
        <form class="tbar el-bar lv-bar gp-tbar" method="get" action="{{ route('gate-passes.index') }}" id="gatePassFilters" data-ajax-filter>
            <input type="hidden" name="per_page" value="{{ request('per_page', $passes->perPage()) }}">
            <input type="hidden" name="starts_on" id="gpStartsOn" value="{{ $filters['starts_on'] }}">
            <input type="hidden" name="ends_on" id="gpEndsOn" value="{{ $filters['ends_on'] }}">
            <input type="hidden" name="scope" id="gpScopeInput" value="{{ $filters['scope'] }}">

            <div class="el-find gp-find-row">
                <div class="sr el-search lv-search gp-search">
                    <span><x-i name="search" /></span>
                    <input type="search" name="q" value="{{ $filters['q'] }}" placeholder="{{ __('Search name, ID or GP…') }}" autocomplete="off">
                </div>
                @if($canSeeOthers)
                    <div class="gp-scope-switch" role="group" aria-label="{{ __('Gate pass scope') }}">
                        <button type="button" class="gp-scope-btn {{ $filters['scope'] === 'all' ? 'is-on' : '' }}" data-gp-scope-btn="all">{{ __('All gate passes') }}</button>
                        <button type="button" class="gp-scope-btn {{ $filters['scope'] === 'mine' ? 'is-on' : '' }}" data-gp-scope-btn="mine">{{ __('My gate passes') }}</button>
                    </div>
                @else
                    <div class="gp-scope-switch">
                        <span class="gp-scope-btn is-on">{{ __('My gate passes') }}</span>
                    </div>
                @endif
                <button class="btn el-filter-open {{ $hasFilters ? 'on' : '' }}" id="elFilterOpen" type="button" aria-controls="elFilterSheet" aria-expanded="false" aria-label="{{ __('Filter') }}">
                    <x-i name="set" :size="18" />
                </button>
            </div>

            <div class="el-sheet gp-filter-row" id="elFilterSheet">
                <div class="el-sheet-bar">
                    <b>{{ __('Filters') }}</b>
                    <button class="ib" id="elFilterClose" type="button" aria-label="{{ __('Close filters') }}">×</button>
                </div>

                <div class="gp-range-wrap" title="{{ __('Select start and end date') }}">
                    <input class="in gp-range-in" id="gpDateRange" aria-label="{{ __('Date range') }}" type="text" placeholder="{{ __('Date range') }}" readonly>
                </div>

                <select class="in gp-f-sel" name="work_type" data-filter form="gatePassFilters" aria-label="{{ __('Work type') }}">
                    <option value="">{{ __('All types') }}</option>
                    <option value="personal" @selected($filters['work_type'] === 'personal')>{{ __('Personal') }}</option>
                    <option value="office" @selected($filters['work_type'] === 'office')>{{ __('Office') }}</option>
                </select>

                <select class="in gp-f-sel" name="leave_kind" data-filter form="gatePassFilters" aria-label="{{ __('Return or Early Leave') }}">
                    <option value="">{{ __('Return & Early') }}</option>
                    <option value="return" @selected(($filters['leave_kind'] ?? '') === 'return')>{{ __('Return pass') }}</option>
                    <option value="early" @selected(($filters['leave_kind'] ?? '') === 'early')>{{ __('Early leave') }}</option>
                </select>

                <select class="in gp-f-sel" name="duration_filter" data-filter form="gatePassFilters" aria-label="{{ __('Hours / duration') }}">
                    <option value="">{{ __('All hours') }}</option>
                    <option value="0-30" @selected(($filters['duration_filter'] ?? '') === '0-30')>{{ __('≤ 30 min') }}</option>
                    <option value="31-60" @selected(($filters['duration_filter'] ?? '') === '31-60')>{{ __('31m – 1 hr') }}</option>
                    <option value="61-120" @selected(($filters['duration_filter'] ?? '') === '61-120')>{{ __('1 – 2 hrs') }}</option>
                    <option value="121-180" @selected(($filters['duration_filter'] ?? '') === '121-180')>{{ __('2 – 3 hrs') }}</option>
                    <option value="181+" @selected(($filters['duration_filter'] ?? '') === '181+')>{{ __('3+ hrs / Early') }}</option>
                </select>

                <select class="in gp-f-sel" name="cutoff_filter" data-filter form="gatePassFilters" aria-label="{{ __('Cutoff status') }}">
                    <option value="">{{ __('Cutoff: All') }}</option>
                    <option value="cutoff" @selected(($filters['cutoff_filter'] ?? '') === 'cutoff')>{{ __('Cutoff') }}</option>
                    <option value="no_cutoff" @selected(($filters['cutoff_filter'] ?? '') === 'no_cutoff')>{{ __('No cutoff') }}</option>
                </select>

                <select class="in gp-f-sel" name="status" data-filter form="gatePassFilters" aria-label="{{ __('Status') }}">
                    <option value="">{{ __('All statuses') }}</option>
                    @foreach($statusLabels as $value => $label)
                        <option value="{{ $value }}" @selected($filters['status'] === $value)>{{ $label }}</option>
                    @endforeach
                </select>

                @if($canSeeOthers && $filters['scope'] !== 'mine')
                    <select class="in gp-f-emp" name="employee_id" data-filter form="gatePassFilters" aria-label="{{ __('Employee') }}">
                        <option value="">{{ __('All people') }}</option>
                        @foreach($employees as $employee)
                            <option value="{{ $employee->id }}" @selected((string) $filters['employee_id'] === (string) $employee->id)>{{ $employee->employee_code }} — {{ $employee->full_name }}</option>
                        @endforeach
                    </select>
                @endif

                <div class="el-sheet-actions">
                    <a class="btn el-reset lv-reset" href="{{ route('gate-passes.index') }}" aria-label="{{ __('Reset to today') }}" title="{{ __('Reset to today') }}" data-gp-filter>
                        <x-i name="reset" :size="17" />
                    </a>
                    <button class="btn pr" id="elFilterApply" type="submit" form="gatePassFilters">{{ __('Apply') }}</button>
                </div>
            </div>
            <div class="el-sheet-bg" id="elFilterBg"></div>
            <div class="sp"></div>
            <span class="lv-meta">{{ $passes->total() }} {{ \Illuminate\Support\Str::plural('pass', $passes->total()) }}</span>
        </form>

        @if($canDecide)
            <div class="gp-bulk-bar" id="gpBulkBar">
                <div class="gp-bulk-checks">
                    <label class="gp-bulk-chk"><input type="checkbox" id="gpPickPage"> {{ __('This page') }}</label>
                    <label class="gp-bulk-chk"><input type="checkbox" id="gpPickAll"> {{ __('All matching') }} ({{ $passes->total() }})</label>
                    <span class="gp-bulk-cnt" id="gpBulkCount">0 {{ __('selected') }}</span>
                </div>
                <div class="gp-bulk-ops">
                    <button class="btn sm gp-bulk-btn is-keep" type="button" id="gpBulkNoCutoff" data-bulk-cutoff="1" disabled>{{ __('Set No cutoff') }}</button>
                    <button class="btn sm gp-bulk-btn is-cut" type="button" id="gpBulkCutoff" data-bulk-cutoff="0" disabled>{{ __('Set Cutoff') }}</button>
                </div>
            </div>
        @endif

        <div data-live-list="gate-passes" data-page="{{ $passes->currentPage() }}" data-last="{{ $passes->lastPage() }}">
            <div class="tw lv-table gp-table-wrap">
                <table class="gp-table">
                    <colgroup>
                        @if($canDecide)<col class="gp-col-chk">@endif
                        <col class="gp-col-pass">
                        <col class="gp-col-emp">
                        <col class="gp-col-time">
                        <col class="gp-col-type">
                        <col class="gp-col-reason">
                        <col class="gp-col-req">
                        <col class="gp-col-dec">
                        <col class="gp-col-st">
                        <col class="gp-col-act">
                    </colgroup>
                    <thead>
                        <tr>
                            @if($canDecide)<th class="gp-chk-th"></th>@endif
                            <th>{{ __('Pass') }}</th>
                            <th>{{ __('Employee') }}</th>
                            <th>{{ __('Time') }}</th>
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
                            $isCutoffEligible = $canDecide
                                && ! $row->isOfficeWork()
                                && in_array($row->status, [\App\Models\GatePass::STATUS_APPROVED, \App\Models\GatePass::STATUS_EXPIRED], true)
                                && $row->employee
                                && $actor->canDecideGatePassFor($row->employee);
                        @endphp
                        <tr class="cl {{ $row->isPending() ? 'lv-row-pending' : '' }}" onclick="if(!event.target.closest('form,button,a,input,label')) location.href='{{ route('gate-passes.show', $row) }}'">
                            @if($canDecide)
                                <td class="gp-chk-td" onclick="event.stopPropagation()">
                                    <input
                                        type="checkbox"
                                        class="gp-pick-row"
                                        value="{{ $row->id }}"
                                        data-cutoff-eligible="{{ $isCutoffEligible ? '1' : '0' }}"
                                        aria-label="{{ __('Select :number', ['number' => $row->number]) }}"
                                        @unless($isCutoffEligible) disabled title="{{ __('Cutoff change applies only to approved/expired personal passes you supervise') }}" @endunless
                                    >
                                </td>
                            @endif
                            <td class="gp-pass-cell">
                                <b class="gp-ellip" title="{{ $row->number }}">{{ $row->number }}</b>
                                <small class="gp-ellip" title="{{ $row->formatted_date }}">{{ $row->formatted_date }}</small>
                            </td>
                            <td>
                                @if($row->employee)
                                    <div class="who gp-who">
                                        <x-employee-avatar :employee="$row->employee" :size="28" />
                                        <div class="gp-who-copy">
                                            <b class="gp-ellip" title="{{ $row->employee->full_name }}">{{ $row->employee->full_name }}</b>
                                            <small class="gp-ellip" title="{{ $row->employee->employee_code }}@if($row->employee->department) · {{ $row->employee->department->name }}@endif">{{ $row->employee->employee_code }}@if($row->employee->department) · {{ $row->employee->department->name }}@endif</small>
                                        </div>
                                    </div>
                                @endif
                            </td>
                            <td>
                                <b class="gp-ellip" title="{{ $row->formatted_out_time }}">{{ $row->formatted_out_time }}</b>
                                <small class="gp-ellip" title="{{ $row->duration_label }}">{{ $row->duration_label }}</small>
                            </td>
                            <td>
                                <span class="gp-ellip" title="{{ $row->work_type_label }}">{{ $row->work_type_label }}</span>
                                <small class="gp-ellip gp-cut-pill {{ $row->isOfficeWork() ? 'is-off' : ($row->no_cutoff ? 'is-keep' : 'is-cut') }}" title="{{ $row->cutoff_label }}">
                                    {{ $row->isOfficeWork() ? __('No cut') : ($row->no_cutoff ? __('No cutoff') : __('Cutoff')) }}
                                </small>
                            </td>
                            <td>
                                <span class="lv-reason gp-ellip" title="{{ $row->reason }}">{{ $row->reason }}</span>
                                @if(($row->isRejected() || $row->isCancelled()) && $row->decision_note)
                                    <small class="ad-reason-inline gp-ellip" title="{{ $row->decision_note }}">{{ $row->decision_note }}</small>
                                @endif
                            </td>
                            <td class="ad-actor-cell gp-actor-cell">
                                @if($creator)
                                    <b class="gp-ellip" title="{{ $creator['name'] }} ({{ $creator['code'] }})">{{ $creator['name'] }} <span class="ad-id-chip">{{ $creator['code'] }}</span></b>
                                    <small class="gp-ellip" title="{{ $creator['at'] }}">{{ $creator['at'] }}</small>
                                @else
                                    <span class="ad-muted">—</span>
                                @endif
                            </td>
                            <td class="ad-actor-cell gp-actor-cell">
                                @if($approver)
                                    <b class="gp-ellip" title="{{ $approver['name'] }} ({{ $approver['code'] }})">{{ $approver['name'] }} <span class="ad-id-chip">{{ $approver['code'] }}</span></b>
                                    <small class="gp-ellip {{ ($row->isRejected() || $row->isCancelled()) ? 'gp-decided-rej' : '' }}" title="{{ $decisionVerb }} · {{ $approver['at'] }}">{{ $decisionVerb }} · {{ $approver['at'] }}</small>
                                @elseif($row->isPending())
                                    <span class="ad-muted gp-ellip" title="{{ __('Waiting approval') }}">{{ __('Waiting approval') }}</span>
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
                            <td colspan="{{ $colCount }}" class="lv-empty-row">{{ __('No Gate Passes match these filters.') }}</td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>

            <div class="el-blocks gp-blocks" id="gpBlocksList" data-list-rows>
                @include('operations.gate-passes._cards', ['passes' => $passes, 'canDecide' => $canDecide])
            </div>

            <div class="gp-mobile-more" id="gpMobileLoader" data-next-page="{{ $passes->hasMorePages() ? $passes->currentPage() + 1 : '' }}" data-has-more="{{ $passes->hasMorePages() ? '1' : '0' }}">
                @if($passes->hasMorePages())
                    <span class="gp-spinner" aria-hidden="true"></span>
                    <span>{{ __('Scroll to load more') }} ({{ $passes->count() }} / {{ $passes->total() }})</span>
                @elseif($passes->total() > 0)
                    <span>{{ __('Showing all :count passes', ['count' => $passes->total()]) }}</span>
                @endif
            </div>

            <div class="gp-pgn-desktop">
                @include('partials.list-footer', ['paginator' => $passes])
            </div>
        </div>
    </section>
</div>
