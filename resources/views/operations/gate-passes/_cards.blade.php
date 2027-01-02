@php
    $actor = auth()->user();
@endphp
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
        $isCutoffEligible = $canDecide
            && ! $row->isOfficeWork()
            && in_array($row->status, [\App\Models\GatePass::STATUS_APPROVED, \App\Models\GatePass::STATUS_EXPIRED], true)
            && $row->employee
            && $actor->canDecideGatePassFor($row->employee);
    @endphp
    <article class="el-card gp-card {{ $row->isPending() ? 'el-pending' : '' }}" data-gp-card="{{ $row->id }}">
        <div class="gp-card-top">
            @if($canDecide)
                <label class="gp-pick-wrap" @unless($isCutoffEligible) title="{{ __('Cutoff change applies only to approved/expired personal passes you supervise') }}" @endunless>
                    <input
                        type="checkbox"
                        class="gp-pick-row"
                        value="{{ $row->id }}"
                        data-cutoff-eligible="{{ $isCutoffEligible ? '1' : '0' }}"
                        @disabled(! $isCutoffEligible)
                    >
                </label>
            @endif
            <div class="gp-card-id">
                <b class="gp-ellip" title="{{ $row->number }}">{{ $row->number }}</b>
                <small>{{ $row->formatted_date }} · {{ $row->formatted_out_time }} · {{ $row->duration_label }}</small>
            </div>
            <span class="b {{ $row->status_badge }}">{{ $row->status_label }}</span>
        </div>

        <a class="el-card-main gp-card-emp" href="{{ route('gate-passes.show', $row) }}">
            <x-employee-avatar :employee="$row->employee" :size="40" />
            <div class="el-card-copy">
                <b class="gp-ellip" title="{{ $row->employee?->full_name }}">{{ $row->employee?->full_name ?? '—' }}</b>
                <small class="gp-ellip">{{ $row->employee?->employee_code }}@if($row->employee?->department) · {{ $row->employee->department->name }}@endif</small>
            </div>
        </a>

        <div class="el-card-body">
            <div class="gp-card-pills">
                <span class="el-pill {{ $row->isOfficeWork() ? 'wn' : 'ok' }}">{{ $row->work_type_label }}</span>
                <span class="gp-cut-pill {{ $row->isOfficeWork() ? 'is-off' : ($row->no_cutoff ? 'is-keep' : 'is-cut') }}">
                    {{ $row->isOfficeWork() ? __('No cut (Office)') : ($row->no_cutoff ? __('No cutoff') : __('Cutoff')) }}
                </span>
            </div>
            <div class="gp-card-reason" title="{{ $row->reason }}">{{ $row->reason }}</div>
            @if(($row->isRejected() || $row->isCancelled()) && $row->decision_note)
                <small class="ad-reason-inline">{{ __('Reason') }}: {{ $row->decision_note }}</small>
            @endif
        </div>

        <div class="gp-card-audit">
            <div>
                <small class="gp-audit-lbl">{{ __('Requested by') }}</small>
                @if($creator)
                    <b class="gp-ellip" title="{{ $creator['name'] }} ({{ $creator['code'] }})">{{ $creator['name'] }} <span class="ad-id-chip">{{ $creator['code'] }}</span></b>
                    <span class="gp-audit-dt">{{ $creator['at'] }}</span>
                @else
                    <b>—</b>
                @endif
            </div>
            <div>
                <small class="gp-audit-lbl">{{ $decisionTitle }}</small>
                @if($approver)
                    <b class="gp-ellip" title="{{ $approver['name'] }} ({{ $approver['code'] }})">{{ $approver['name'] }} <span class="ad-id-chip">{{ $approver['code'] }}</span></b>
                    <span class="gp-audit-dt">{{ $approver['at'] }}</span>
                @else
                    <b>{{ $row->isPending() ? __('Waiting approval') : '—' }}</b>
                @endif
            </div>
        </div>

        <footer class="el-card-foot">
            <a class="btn sm" href="{{ route('gate-passes.show', $row) }}"><x-i name="eye" :size="14" />{{ __('View') }}</a>
            <div class="el-ops">
                @include('operations.gate-passes._actions', ['row' => $row, 'canDecide' => $canDecide, 'live' => true])
            </div>
        </footer>
    </article>
@empty
    <div class="el-empty" data-list-empty>{{ __('No Gate Passes match these filters.') }}</div>
@endforelse
