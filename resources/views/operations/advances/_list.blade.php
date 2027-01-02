@php
    $money = fn ($value) => '₹'.number_format((float) $value, 2);
    $pieceNets = $pieceNets ?? [];
    $isSuperAdmin = (bool) ($isSuperAdmin ?? false);
    $basisFor = function ($advance) use ($pieceNets) {
        $employee = $advance->employee;
        $net = $employee ? ($pieceNets[(int) $employee->id] ?? null) : null;

        return \App\Support\AdvancePayBasis::for($employee, $employee && $employee->isPieceSalary() ? $net : null);
    };
    $statusMeta = [
        'pending' => ['label' => 'Pending', 'badge' => 'wn'],
        'active' => ['label' => 'Approved', 'badge' => 'ok'],
        'rejected' => ['label' => 'Rejected', 'badge' => 'er'],
        'completed' => ['label' => 'Deducted', 'badge' => 'ok'],
        'closed' => ['label' => 'Closed', 'badge' => ''],
    ];
@endphp
<div
    class="ad-body"
    data-live-list="advances"
    data-page="{{ $advances->currentPage() }}"
    data-last="{{ $advances->lastPage() }}"
    data-total="{{ $advances->total() }}"
    data-pending="{{ $stats['pending'] }}"
    data-active="{{ $stats['active'] }}"
    data-deducted="{{ $stats['deducted'] }}"
    data-balance="{{ number_format($stats['balance'], 2) }}"
>
    <div class="ad-cards" data-list-rows>
        @forelse($advances as $advance)
            @php
                $meta = $statusMeta[$advance->status] ?? ['label' => ucfirst($advance->status), 'badge' => ''];
                $basis = $basisFor($advance);
                $over = \App\Support\AdvancePayBasis::exceeds($basis['salary'], (float) $advance->amount);
                $creator = \App\Support\PayrollMath::actorSummary($advance->author, $advance->created_at);
                $approver = $advance->decided_at ? \App\Support\PayrollMath::actorSummary($advance->decider, $advance->decided_at) : null;
                $canRowEdit = $isSuperAdmin || ($canEdit && $advance->status === 'pending');
                $canRowDelete = $isSuperAdmin || ($canEdit && in_array($advance->status, ['pending', 'rejected', 'closed'], true));
            @endphp
            <article class="ad-card">
                <div class="ad-card-top">
                    @if($canDecide && $advance->status === 'pending')
                        <label class="ad-check"><input type="checkbox" class="ad-pick-row" value="{{ $advance->id }}" data-amount="{{ number_format((float) $advance->amount, 2, '.', '') }}"></label>
                    @endif
                    @if($advance->employee)
                        <x-employee-avatar :employee="$advance->employee" :size="40" />
                        <div class="ad-copy">
                            <b>{{ $advance->employee->full_name }}</b>
                            <small>{{ $advance->employee->employee_code }}@if($advance->employee->department) · {{ $advance->employee->department->name }}@endif</small>
                        </div>
                    @else
                        <div class="ad-copy"><b>Removed employee</b></div>
                    @endif
                    <span class="b {{ $meta['badge'] }}">{{ $meta['label'] }}</span>
                </div>
                <div class="ad-card-title">{{ $advance->title }}</div>
                <div class="ad-facts">
                    <div><span>Amount</span><b>{{ $money($advance->amount) }}</b></div>
                    <div><span>{{ __('Salary') }}</span><b>{{ $basis['label'] }}</b></div>
                    <div><span>Outstanding</span><b>{{ $money($advance->balance) }}</b></div>
                    <div><span>Salary month</span><b>{{ $advance->starts_on->format('M Y') }}</b></div>
                    <div>
                        <span>{{ __('Created / Requested by') }}</span>
                        <b>{{ $creator['name'] ?? '—' }} ({{ $creator['code'] ?? '—' }})</b>
                        <small class="ad-actor-dt">{{ $creator['at'] ?? '—' }}</small>
                    </div>
                    <div>
                        <span>{{ $advance->status === 'rejected' ? __('Rejected by') : __('Approved by') }}</span>
                        @if($approver)
                            <b>{{ $approver['name'] }} ({{ $approver['code'] }})</b>
                            <small class="ad-actor-dt">{{ $approver['at'] }}</small>
                        @else
                            <b>—</b>
                        @endif
                    </div>
                </div>
                @if($over)
                    <p class="ad-over">{{ __('This advance is more than salary. The extra stays as debt if pay cannot cover it.') }}</p>
                @endif
                @if($advance->status === 'rejected' && $advance->decision_note)
                    <p class="ad-reason">Reason: {{ $advance->decision_note }}</p>
                @endif
                @if(($canDecide && $advance->status === 'pending') || $canRowEdit || $canRowDelete || ($canEdit && $advance->status === 'active'))
                    <div class="ad-ops">
                        @if($canDecide && $advance->status === 'pending')
                            <button class="btn sm pr ad-approve" type="button" data-url="{{ route('advances.approve', $advance) }}" data-name="{{ $advance->employee?->full_name }}" data-amount="{{ number_format((float) $advance->amount, 2, '.', '') }}" data-salary="{{ $basis['salary'] !== null ? number_format((float) $basis['salary'], 2, '.', '') : '' }}" data-over="{{ $over ? '1' : '0' }}">Approve</button>
                            <button class="btn sm ad-reject" type="button" data-url="{{ route('advances.reject', $advance) }}">Reject</button>
                        @endif
                        @if($canEdit && $advance->status === 'active')
                            <button class="btn sm ad-close" type="button" data-url="{{ route('advances.close', $advance) }}">{{ __('Close') }}</button>
                        @endif
                        @if($canRowEdit)
                            <button
                                class="ib ad-edit"
                                type="button"
                                title="{{ __('Edit') }}"
                                data-url="{{ route('advances.update', $advance) }}"
                                data-title="{{ $advance->title }}"
                                data-amount="{{ number_format((float) $advance->amount, 2, '.', '') }}"
                                data-balance="{{ number_format((float) $advance->balance, 2, '.', '') }}"
                                data-starts="{{ $advance->starts_on?->toDateString() }}"
                                data-status="{{ $advance->status }}"
                            ><x-i name="pen" :size="14" /></button>
                        @endif
                        @if($canRowDelete)
                            <button
                                class="ib ad-delete"
                                type="button"
                                title="{{ __('Delete') }}"
                                data-url="{{ route('advances.destroy', $advance) }}"
                            ><x-i name="trash" :size="14" /></button>
                        @endif
                    </div>
                @endif
            </article>
        @empty
            <p class="ad-empty" data-list-empty>No advances match these filters.</p>
        @endforelse
    </div>

    <div class="tw ad-table">
        <table>
            <colgroup>
                @if($canDecide)
                    <col class="ad-col-chk">
                @endif
                <col class="ad-col-emp">
                <col class="ad-col-title">
                <col class="ad-col-amt">
                <col class="ad-col-sal">
                <col class="ad-col-req">
                <col class="ad-col-app">
                <col class="ad-col-mon">
                <col class="ad-col-st">
                <col class="ad-col-act">
            </colgroup>
            <thead>
                <tr>
                    @if($canDecide)
                        <th class="ad-check-col"><input type="checkbox" id="adPickAll" aria-label="{{ __('Select pending advances') }}"></th>
                    @endif
                    <th title="{{ __('Employee') }}">{{ __('Employee') }}</th>
                    <th title="{{ __('Title') }}">{{ __('Title') }}</th>
                    <th class="ad-money" title="{{ __('Amount') }}">Amount</th>
                    <th title="{{ __('Salary') }}">{{ __('Salary') }}</th>
                    <th title="{{ __('Created / Requested by') }}">{{ __('Requested by') }}</th>
                    <th title="{{ __('Approved / Decided by') }}">{{ __('Approved by') }}</th>
                    <th title="{{ __('Salary month') }}">{{ __('Month') }}</th>
                    <th title="{{ __('Status') }}">{{ __('Status') }}</th>
                    <th class="ad-act" title="{{ __('Action') }}">Action</th>
                </tr>
            </thead>
            <tbody data-list-rows>
            @forelse($advances as $advance)
                @php
                    $meta = $statusMeta[$advance->status] ?? ['label' => ucfirst($advance->status), 'badge' => ''];
                    $basis = $basisFor($advance);
                    $over = \App\Support\AdvancePayBasis::exceeds($basis['salary'], (float) $advance->amount);
                    $creator = \App\Support\PayrollMath::actorSummary($advance->author, $advance->created_at);
                    $approver = $advance->decided_at ? \App\Support\PayrollMath::actorSummary($advance->decider, $advance->decided_at) : null;
                    $canRowEdit = $isSuperAdmin || ($canEdit && $advance->status === 'pending');
                    $canRowDelete = $isSuperAdmin || ($canEdit && in_array($advance->status, ['pending', 'rejected', 'closed'], true));
                    $hasAnyAction = ($canDecide && $advance->status === 'pending') || ($canEdit && $advance->status === 'active') || $canRowEdit || $canRowDelete;
                    $empSub = $advance->employee
                        ? $advance->employee->employee_code.($advance->employee->department ? ' · '.$advance->employee->department->name : '')
                        : '';
                @endphp
                <tr>
                    @if($canDecide)
                        <td class="ad-check-col">
                            @if($advance->status === 'pending')
                                <input type="checkbox" class="ad-pick-row" value="{{ $advance->id }}" data-amount="{{ number_format((float) $advance->amount, 2, '.', '') }}">
                            @endif
                        </td>
                    @endif
                    <td>
                        @if($advance->employee)
                            <div class="who">
                                <x-employee-avatar :employee="$advance->employee" :size="28" />
                                <div>
                                    <b class="ad-ellip" title="{{ $advance->employee->full_name }}">{{ $advance->employee->full_name }}</b>
                                    <small class="ad-ellip" title="{{ $empSub }}">{{ $empSub }}</small>
                                </div>
                            </div>
                        @else
                            —
                        @endif
                    </td>
                    <td class="ad-title">
                        <span class="ad-ellip ad-title-main" title="{{ $advance->title }}">{{ $advance->title }}</span>
                        @if($advance->status === 'rejected' && $advance->decision_note)
                            <small class="ad-reason-inline ad-ellip" title="{{ __('Reason: :note', ['note' => $advance->decision_note]) }}">Reason: {{ $advance->decision_note }}</small>
                        @endif
                    </td>
                    <td class="ad-money">
                        <span class="ad-ellip" title="{{ $money($advance->amount) }}">{{ $money($advance->amount) }}</span>
                        @if((float) $advance->balance > 0 && $advance->status === 'active' && abs((float) $advance->balance - (float) $advance->amount) > 0.001)
                            <small class="ad-bal-inline ad-ellip" title="{{ __('Left') }}: {{ $money($advance->balance) }}">{{ __('Left') }}: {{ $money($advance->balance) }}</small>
                        @endif
                        @if($over)
                            <small class="ad-over-inline ad-ellip" title="{{ __('More than salary') }}">{{ __('More than salary') }}</small>
                        @endif
                    </td>
                    <td><span class="ad-ellip" title="{{ $basis['label'] }}">{{ $basis['label'] }}</span></td>
                    <td class="ad-actor-cell">
                        @if($creator)
                            <div class="ad-actor-row" title="{{ $creator['name'] }} ({{ $creator['code'] }})">
                                <b class="ad-ellip">{{ $creator['name'] }}</b>
                                <span class="ad-id-chip">{{ $creator['code'] }}</span>
                            </div>
                            <small class="ad-ellip" title="{{ $creator['at'] }}">{{ $creator['at'] }}</small>
                        @else
                            —
                        @endif
                    </td>
                    <td class="ad-actor-cell">
                        @if($approver)
                            <div class="ad-actor-row" title="{{ $approver['name'] }} ({{ $approver['code'] }})">
                                <b class="ad-ellip">{{ $approver['name'] }}</b>
                                <span class="ad-id-chip">{{ $approver['code'] }}</span>
                            </div>
                            <small class="ad-ellip" title="{{ $approver['at'] }}">{{ $approver['at'] }}</small>
                        @else
                            <span class="ad-muted">—</span>
                        @endif
                    </td>
                    <td><span class="ad-ellip" title="{{ $advance->starts_on->format('M Y') }}">{{ $advance->starts_on->format('M Y') }}</span></td>
                    <td><span class="b {{ $meta['badge'] }}" title="{{ $meta['label'] }}">{{ $meta['label'] }}</span></td>
                    <td class="ad-act">
                        <div class="ad-act-wrap">
                            @if($canDecide && $advance->status === 'pending')
                                <button class="btn sm pr ad-approve" type="button" data-url="{{ route('advances.approve', $advance) }}" data-name="{{ $advance->employee?->full_name }}" data-amount="{{ number_format((float) $advance->amount, 2, '.', '') }}" data-salary="{{ $basis['salary'] !== null ? number_format((float) $basis['salary'], 2, '.', '') : '' }}" data-over="{{ $over ? '1' : '0' }}">Approve</button>
                                <button class="btn sm ad-reject" type="button" data-url="{{ route('advances.reject', $advance) }}">Reject</button>
                            @endif
                            @if($canEdit && $advance->status === 'active')
                                <button class="btn sm ad-close" type="button" data-url="{{ route('advances.close', $advance) }}">{{ __('Close') }}</button>
                            @endif
                            @if($canRowEdit)
                                <button
                                    class="ib ad-edit"
                                    type="button"
                                    title="{{ __('Edit') }}"
                                    data-url="{{ route('advances.update', $advance) }}"
                                    data-title="{{ $advance->title }}"
                                    data-amount="{{ number_format((float) $advance->amount, 2, '.', '') }}"
                                    data-balance="{{ number_format((float) $advance->balance, 2, '.', '') }}"
                                    data-starts="{{ $advance->starts_on?->toDateString() }}"
                                    data-status="{{ $advance->status }}"
                                ><x-i name="pen" :size="14" /></button>
                            @endif
                            @if($canRowDelete)
                                <button
                                    class="ib ad-delete"
                                    type="button"
                                    title="{{ __('Delete') }}"
                                    data-url="{{ route('advances.destroy', $advance) }}"
                                ><x-i name="trash" :size="14" /></button>
                            @endif
                            @if(! $hasAnyAction)
                                <span class="ad-muted">—</span>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr data-list-empty>
                    <td colspan="{{ $canDecide ? 10 : 9 }}" class="ad-empty">No advances match these filters.</td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>
    @include('partials.list-footer', ['paginator' => $advances])
</div>
