@php
    $canEdit = $canEdit ?? false;
    $canDelete = $canDelete ?? false;
    $canBlock = $canBlock ?? false;
    $canSalary = $canSalary ?? false;
    $isManagerView = $isManagerView ?? false;
    $devSalary = $devSalary ?? false;
    $salaryAnalytics = $salaryAnalytics ?? null;
    $credentialSlots = $credentialSlots ?? [];
    $assignedCounts = $assignedCounts ?? [];
    $visibleParentIds = $visibleParentIds ?? null;
    $seesBlocked = app(\App\Services\AccessScope::class)->seesInactiveInDirectory(auth()->user());
    $colSpan = 9 + ($canBlock ? 1 : 0) + ($isManagerView ? 0 : 4) + ($devSalary ? 1 : 0);
    $salTotal = (float) ($salaryAnalytics['total_salary'] ?? 0);
    $salCount = (int) ($salaryAnalytics['salary_employees'] ?? 0);
    $salAvg = (float) ($salaryAnalytics['avg_salary'] ?? 0);
    $resolvePayBadge = function (\App\Models\Employee $employee): array {
        if ($employee->isPieceSalary()) {
            return ['label' => __('Piece'), 'class' => 'is-piece', 'title' => __('Piece based salary')];
        }
        if ($employee->isHoursSalary()) {
            return ['label' => __('Salary'), 'class' => 'is-salary', 'title' => __('Salary (Hours based)')];
        }

        return ['label' => __('Unset'), 'class' => 'is-unset', 'title' => __('Salary type not set')];
    };
    $formatSalaryAmount = function (\App\Models\Employee $employee): ?string {
        if (! $employee->isHoursSalary()) {
            return null;
        }
        $amount = $employee->currentSalary?->gross_monthly;
        if ($amount === null || (float) $amount <= 0) {
            return null;
        }
        $floatVal = (float) $amount;

        return '₹'.number_format($floatVal, fmod($floatVal, 1) !== 0.0 ? 2 : 0);
    };
    $formatRentAmount = function (\App\Models\Employee $employee): ?string {
        $rent = $employee->currentRent?->monthly_amount;
        if ($rent === null || (float) $rent <= 0) {
            return null;
        }
        $floatVal = (float) $rent;

        return '₹'.number_format($floatVal, fmod($floatVal, 1) !== 0.0 ? 2 : 0).'/mo';
    };
    $resolveParent = function (\App\Models\Employee $employee) use ($seesBlocked, $visibleParentIds): ?\App\Models\Employee {
        $manager = $employee->manager;
        if (! $manager || ($manager->is_blocked && ! $seesBlocked)) {
            return null;
        }
        if ($visibleParentIds !== null && ! isset($visibleParentIds[(int) $manager->id])) {
            return null;
        }

        return $manager;
    };
@endphp
<div class="el-body" data-live-list="employees" data-total="{{ $employees->total() }}" data-count="{{ $employees->count() }}" data-page="{{ $employees->currentPage() }}" data-last="{{ $employees->lastPage() }}" @if($isManagerView) data-manager-view="1" @endif @if($devSalary) data-dev-salary="1" @if($salaryAnalytics !== null) data-sal-total="{{ $salTotal }}" data-sal-count="{{ $salCount }}" data-sal-avg="{{ $salAvg }}" @endif @endif @if($canBlock) data-doors="{{ route('employees.doors') }}" data-biometrics="{{ route('employees.biometrics.bulk') }}" @endif>
    @if($canBlock)
        <div class="el-bulk">
            <label class="el-bulk-check"><input type="checkbox" class="el-pick-all"> {{ __('This page') }}</label>
            <label class="el-bulk-check"><input type="checkbox" class="el-bulk-all"> {{ __('Everyone in this filter') }}</label>
            <span class="el-bulk-count"></span>
            <button class="btn" type="button" data-door="in_suspended" data-value="0">{{ __('IN Open') }}</button>
            <button class="btn" type="button" data-door="in_suspended" data-value="1">{{ __('IN Suspend') }}</button>
            <button class="btn" type="button" data-door="out_door_closed" data-value="0">{{ __('OUT Open') }}</button>
            <button class="btn" type="button" data-door="out_door_closed" data-value="1">{{ __('OUT Close') }}</button>
            <button class="btn" type="button" data-sync-bulk="1">{{ __('Sync face & finger') }}</button>
            <button class="btn pr" type="button" data-bulk-assign-toggle="1" aria-expanded="false" aria-controls="elBulkAssignPanel"><x-i name="pen" :size="13" /> {{ __('Assign Role / Parent / Person') }}</button>
            <span class="el-bulk-progress"></span>
        </div>
    @endif
    <div class="el-table tw {{ $isManagerView ? 'is-manager' : '' }}">
        <table>
            <thead>
                <tr>
                    @if($canBlock)
                        <th class="el-pick"></th>
                    @endif
                    <th>{{ __('Employee') }}</th>
                    <th>{{ __('Parent') }}</th>
                    <th class="el-assign-cell" title="{{ __('Assigned people under this parent') }}">{{ __('Assigned') }}</th>
                    <th title="{{ __('Employee ID & Password') }}">{{ __('ID & Password') }}</th>
                    @if(! $isManagerView)
                        <th>{{ __('Status') }}</th>
                    @endif
                    <th title="{{ __('Phone number') }}">{{ __('Phone') }}</th>
                    <th title="{{ __('Salary type & monthly salary') }}">{{ __('Salary type') }}</th>
                    <th>{{ __('Checklist') }}</th>
                    @if($devSalary)
                        <th class="el-sal-h">{{ __('Salary info') }}</th>
                    @endif
                    @if(! $isManagerView)
                        <th title="{{ __('Access Credentials') }}">{{ __('Access') }}</th>
                        <th title="{{ __('Blocked') }}">{{ __('Block') }}</th>
                    @endif
                    <th title="{{ __('IN Door (On = Open, Off = Suspended)') }}">{{ __('IN') }}</th>
                    <th title="{{ __('OUT Door (On = Open, Off = Closed)') }}">{{ __('OUT') }}</th>
                    @if(! $isManagerView)
                        <th class="el-act">{{ __('Actions') }}</th>
                    @endif
                </tr>
            </thead>
            <tbody data-list-rows>
            @forelse($employees as $employee)
                @php
                    $status = $employee->employmentStatus?->name ?? '—';
                    $badge = $employee->employmentStatus?->is_exit ? 'er' : (str_contains(strtolower($status), 'probation') ? 'wn' : 'ok');
                    $hasDocs = (int) ($employee->documents_count ?? 0) > 0;
                    $hasBank = (int) ($employee->active_bank_accounts_count ?? 0) > 0;
                    $pending = ! $hasDocs || ! $hasBank;
                    $blocked = (bool) $employee->is_blocked;
                    $inOpen = ! $blocked && ! (bool) $employee->in_suspended;
                    $outOpen = ! $blocked && ! (bool) $employee->out_door_closed;
                    $today = now()->toDateString();
                    $spanKind = $employee->shiftSpans->first(function ($span) use ($today) {
                        return $span->starts_on->toDateString() <= $today
                            && ($span->ends_on === null || $span->ends_on->toDateString() >= $today);
                    })?->kind;
                    $night = ($spanKind ?? $employee->workHour?->shift_kind) === 'night';
                    $parentEmp = $resolveParent($employee);
                    $assignInfo = $assignedCounts[$employee->id] ?? ['direct' => 0, 'total' => 0];
                    $rowHasChild = (bool) (($employee->role ?? $employee->user?->roles?->first())?->appearsInManagerList());
                @endphp
                <tr class="{{ $pending ? 'el-pending' : '' }} {{ $blocked ? 'el-blocked' : '' }}" data-employee-row="{{ $employee->id }}" data-has-child="{{ $rowHasChild ? '1' : '0' }}">
                    @if($canBlock)
                        <td class="el-pick"><input type="checkbox" class="el-pick-row" value="{{ $employee->id }}" aria-label="{{ __('Select :name', ['name' => $employee->full_name]) }}"></td>
                    @endif
                    <td>
                        <div class="who">
                            <a class="el-avatar-link" href="{{ route('employees.show', $employee) }}" aria-label="{{ $employee->full_name }}">
                                <x-employee-avatar :employee="$employee" :size="42" />
                            </a>
                            <div>
                                <a class="el-link" href="{{ route('employees.show', $employee) }}">
                                    <span class="el-name"><b title="{{ $employee->full_name }}">{{ $employee->full_name }}</b></span>
                                </a>
                                <small>{{ $employee->department?->name ?? '—' }} · {{ $night ? __('Night') : __('Day') }}</small>
                            </div>
                        </div>
                    </td>
                    <td>
                        @if($parentEmp)
                            <div class="el-parent-cell" title="{{ $parentEmp->full_name }} ({{ $parentEmp->employee_code }})">
                                <b>{{ $parentEmp->full_name }}</b>
                                <small>{{ $parentEmp->employee_code }}</small>
                            </div>
                        @else
                            <span class="el-parent-empty">-</span>
                        @endif
                    </td>
                    <td class="el-assign-cell">
                        @if($assignInfo['total'] > 0)
                            <button
                                type="button"
                                class="el-assign-btn"
                                data-assigned-url="{{ route('employees.assigned', $employee) }}"
                                data-assigned-name="{{ $employee->full_name }}"
                                data-assigned-code="{{ $employee->employee_code }}"
                                title="{{ __(':total assigned (:direct direct) — click to view tree', ['total' => $assignInfo['total'], 'direct' => $assignInfo['direct']]) }}"
                            >{{ $assignInfo['total'] }}</button>
                        @else
                            <span class="el-parent-empty">-</span>
                        @endif
                    </td>
                    @php
                        $canCopyCredentials = (bool) ($canViewCredentials ?? false);
                    @endphp
                    <td>
                        <div class="el-cred-row">
                            <div class="el-cred-stack">
                                <code class="el-cred-code">{{ $employee->employee_code ?: '—' }}</code>
                                @if($canCopyCredentials)
                                    <code class="el-cred-pass">{{ filled($employee->generated_password) ? \App\Models\Employee::maskCredential($employee->generated_password) : '—' }}</code>
                                @else
                                    <span class="el-cred-locked" title="{{ __('Login password hidden') }}">••••</span>
                                @endif
                            </div>
                            @if($canCopyCredentials && filled($employee->employee_code))
                                @include('partials.copy-btn', [
                                    'value' => $employee->loginCopyText(),
                                    'text' => __('Copy'),
                                    'aria' => __('Copy Employee ID and Password'),
                                    'class' => 'is-login',
                                    'toast' => filled($employee->generated_password)
                                        ? __('Employee ID & Password copied')
                                        : __('Employee ID copied'),
                                ])
                            @endif
                        </div>
                    </td>
                    @php
                        $payType = $resolvePayBadge($employee);
                        $salDisplay = $formatSalaryAmount($employee);
                        $rentDisplay = $formatRentAmount($employee);
                    @endphp
                    @if(! $isManagerView)
                        <td><span class="b {{ $badge }}">{{ $status }}</span></td>
                    @endif
                    <td class="el-phone-cell">
                        @if(filled($employee->phone))
                            <a class="el-phone-link" href="tel:{{ preg_replace('/[^\d+]/', '', $employee->phone) }}" title="{{ $employee->phone }}">{{ $employee->phone }}</a>
                        @else
                            <span class="el-phone-empty">—</span>
                        @endif
                    </td>
                    <td class="el-salary-type-cell">
                        <div class="el-salary-type">
                            <span class="el-pay-tag {{ $payType['class'] }}" title="{{ $payType['title'] }}">{{ $payType['label'] }}</span>
                            @if($salDisplay !== null)
                                <b class="el-salary-amt">{{ $salDisplay }}</b>
                            @endif
                            @if($rentDisplay !== null)
                                <span class="el-rent-tag" title="{{ __('Monthly rent allowance') }}">{{ __('Rent') }}: {{ $rentDisplay }}</span>
                            @endif
                        </div>
                    </td>
                    <td>
                        <div class="el-check">
                            <a class="el-pill {{ $hasDocs ? 'ok' : 'wn' }}" href="{{ route('employees.show', $employee) }}#documents" title="{{ $hasDocs ? 'Documents added' : 'Documents pending' }}">
                                <span class="el-dot"></span>{{ __('Docs') }}
                            </a>
                            <a class="el-pill {{ $hasBank ? 'ok' : 'wn' }}" href="{{ route('employees.show', $employee) }}#bank" title="{{ $hasBank ? 'Bank details added' : 'Bank details pending' }}">
                                <span class="el-dot"></span>{{ __('Bank') }}
                            </a>
                        </div>
                    </td>
                    @if($devSalary)
                        <td class="el-sal">
                            @php
                                $salAmt = $employee->currentSalary?->gross_monthly;
                                $salLabel = $employee->isPieceSalary()
                                    ? __('Piece')
                                    : ($employee->isHoursSalary() ? __('Hours') : '—');
                                $salMoney = $employee->isPieceSalary()
                                    ? '—'
                                    : ($salAmt !== null && (float) $salAmt > 0
                                        ? '₹'.number_format((float) $salAmt, 0)
                                        : '—');
                            @endphp
                            <b>{{ $salLabel }}</b>
                            <small>{{ $salMoney }}</small>
                        </td>
                    @endif
                    @if(! $isManagerView)
                        <td>
                            @php
                                $rowParity = $deviceParity[$employee->id] ?? null;
                            @endphp
                            @include('employees._credentials', ['employee' => $employee, 'counts' => $credentialCounts[$employee->id] ?? [], 'slots' => ($credentialSlots[$employee->id] ?? []), 'canAdd' => $canBlock])
                            @include('employees._parity', ['parity' => $rowParity])
                        </td>
                        <td>
                            @if($canBlock)
                                <label class="el-block-switch" title="{{ $blocked ? 'Blocked — click to unblock' : 'Active — click to block' }}">
                                    <input type="checkbox" class="el-block-toggle" data-url="{{ route('employees.blocked', $employee) }}" @checked($blocked)>
                                    <span class="el-switch-ui" aria-hidden="true"></span>
                                    <span class="el-block-label">{{ $blocked ? __('Blocked') : __('Active') }}</span>
                                </label>
                            @else
                                <span class="b {{ $blocked ? 'er' : 'ok' }}">{{ $blocked ? __('Blocked') : __('Active') }}</span>
                            @endif
                        </td>
                    @endif
                    <td class="el-door">
                        @include('employees._door-switch', [
                            'isDoor' => true,
                            'invert' => true,
                            'checked' => $inOpen,
                            'field' => 'in_suspended',
                            'url' => route('employees.suspended', $employee),
                            'on' => __('IN Open'),
                            'off' => __('IN Suspended'),
                            'titleOn' => __('IN open (On) — click to turn Off and suspend on the IN device'),
                            'titleOff' => __('IN suspended (Off) — click to turn On and open on the IN device'),
                        ])
                    </td>
                    <td class="el-door">
                        @include('employees._door-switch', [
                            'isDoor' => true,
                            'invert' => true,
                            'checked' => $outOpen,
                            'field' => 'out_door_closed',
                            'url' => route('employees.out-door', $employee),
                            'on' => __('OUT Open'),
                            'off' => __('OUT Closed'),
                            'titleOn' => __('OUT open (On, follows shift) — click to turn Off and close the OUT door'),
                            'titleOff' => __('OUT closed (Off) — click to turn On and follow the shift again'),
                        ])
                    </td>
                    @if(! $isManagerView)
                        <td class="el-act">
                            <div class="el-ops">
                                <a class="ib" href="{{ route('employees.show', $employee) }}" title="View" aria-label="{{ __('View') }}"><x-i name="eye" :size="15" /></a>
                                @if($canEdit)
                                    <button class="ib {{ ($rowParity['status'] ?? '') === 'mismatch' ? 'er' : '' }}" type="button" data-sync="{{ route('employees.biometrics.sync', $employee) }}" title="{{ ($rowParity['status'] ?? '') === 'mismatch' ? __('Mismatch on IN/OUT — Click to sync both') : __('Sync face & finger') }}" aria-label="{{ __('Sync face & finger') }}"><x-i name="reset" :size="15" /></button>
                                    <a class="ib" href="{{ isset($listReturnUrl) && $listReturnUrl !== '' && $listReturnUrl !== route('employees.index', [], false) ? route('employees.edit', ['employee' => $employee, 'return_to' => $listReturnUrl]) : route('employees.edit', $employee) }}" data-edit-link title="{{ __('Edit') }}" aria-label="{{ __('Edit') }}"><x-i name="pen" :size="15" /></a>
                                @endif
                                @if($canDelete)
                                    <form class="el-del" method="post" action="{{ route('employees.destroy', $employee) }}" data-confirm="{{ __('Delete :name? This cannot be undone.', ['name' => $employee->full_name]) }}">
                                        @csrf @method('delete')
                                        <button class="ib er" type="submit" title="Delete" aria-label="{{ __('Delete') }}"><x-i name="trash" :size="15" /></button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    @endif
                </tr>
            @empty
                <tr data-list-empty>
                    <td colspan="{{ $colSpan }}" class="el-empty">{{ __('No employees match your filters') }}</td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="el-blocks" data-list-rows>
        @forelse($employees as $employee)
            @php
                $status = $employee->employmentStatus?->name ?? '—';
                $badge = $employee->employmentStatus?->is_exit ? 'er' : (str_contains(strtolower($status), 'probation') ? 'wn' : 'ok');
                $hasDocs = (int) ($employee->documents_count ?? 0) > 0;
                $hasBank = (int) ($employee->active_bank_accounts_count ?? 0) > 0;
                $pending = ! $hasDocs || ! $hasBank;
                $blocked = (bool) $employee->is_blocked;
                $inOpen = ! $blocked && ! (bool) $employee->in_suspended;
                $outOpen = ! $blocked && ! (bool) $employee->out_door_closed;
                $today = now()->toDateString();
                $spanKind = $employee->shiftSpans->first(function ($span) use ($today) {
                    return $span->starts_on->toDateString() <= $today
                        && ($span->ends_on === null || $span->ends_on->toDateString() >= $today);
                })?->kind;
                $night = ($spanKind ?? $employee->workHour?->shift_kind) === 'night';
                $parentEmp = $resolveParent($employee);
                $assignInfo = $assignedCounts[$employee->id] ?? ['direct' => 0, 'total' => 0];
                $rowHasChild = (bool) (($employee->role ?? $employee->user?->roles?->first())?->appearsInManagerList());
            @endphp
            <article class="el-card {{ $pending ? 'el-pending' : '' }} {{ $blocked ? 'el-blocked' : '' }}" data-employee-row="{{ $employee->id }}" data-has-child="{{ $rowHasChild ? '1' : '0' }}">
                @if($canBlock)
                    <label class="el-pick el-card-pick"><input type="checkbox" class="el-pick-row" value="{{ $employee->id }}" aria-label="{{ __('Select :name', ['name' => $employee->full_name]) }}"> {{ __('Select') }}</label>
                @endif
                <a class="el-card-main" href="{{ route('employees.show', $employee) }}">
                    <x-employee-avatar :employee="$employee" :size="48" />
                    <div class="el-card-copy">
                        @php
                            $payType = $resolvePayBadge($employee);
                            $cardSalaryDisplay = $formatSalaryAmount($employee);
                            $cardRent = (float) ($employee->currentRent?->monthly_amount ?? 0);
                        @endphp
                        <div class="el-card-title">
                            <b>{{ $employee->full_name }}</b>
                            <span class="et-badge {{ $night ? 'is-night' : 'is-day' }}">{{ $night ? __('Night') : __('Day') }}</span>
                            @if(! $isManagerView)
                                <span class="b {{ $badge }}">{{ $status }}</span>
                            @endif
                            <span class="el-pay-tag {{ $payType['class'] }}" title="{{ $payType['title'] }}">{{ $payType['label'] }}</span>
                            @if($cardSalaryDisplay !== null)
                                <b class="el-salary-amt is-card">{{ $cardSalaryDisplay }}</b>
                            @endif
                            @if($cardRent > 0)
                                <span class="el-rent-tag" title="{{ __('Monthly rent allowance') }}">{{ __('Rent') }}: ₹{{ number_format($cardRent, 0) }}/{{ __('mo') }}</span>
                            @endif
                        </div>
                        <small>{{ $employee->department?->name ?? '—' }}@if($employee->role) · {{ $employee->role->name }}@endif</small>
                        @if(filled($employee->phone))
                            <small class="el-phone el-phone-card">{{ $employee->phone }}</small>
                        @endif
                        <small>
                            {{ __('Parent:') }}
                            @if($parentEmp)
                                {{ $parentEmp->full_name }} ({{ $parentEmp->employee_code }})
                            @else
                                -
                            @endif
                            @if($assignInfo['total'] > 0)
                                · <button type="button" class="el-assign-btn" data-assigned-url="{{ route('employees.assigned', $employee) }}" data-assigned-name="{{ $employee->full_name }}" data-assigned-code="{{ $employee->employee_code }}">{{ __(':count assigned', ['count' => $assignInfo['total']]) }}</button>
                            @endif
                        </small>
                    </div>
                </a>
                <div class="el-card-creds">
                    <div class="el-cred-row">
                        <div class="el-cred-stack">
                            <code class="el-cred-code">{{ $employee->employee_code ?: '—' }}</code>
                            @if($canCopyCredentials)
                                <code class="el-cred-pass">{{ filled($employee->generated_password) ? \App\Models\Employee::maskCredential($employee->generated_password) : '—' }}</code>
                            @else
                                <span class="el-cred-locked" title="{{ __('Login password hidden') }}">••••</span>
                            @endif
                        </div>
                        @if($canCopyCredentials && filled($employee->employee_code))
                            @include('partials.copy-btn', [
                                'value' => $employee->loginCopyText(),
                                'text' => __('Copy'),
                                'aria' => __('Copy Employee ID and Password'),
                                'class' => 'is-login',
                                'toast' => filled($employee->generated_password)
                                    ? __('Employee ID & Password copied')
                                    : __('Employee ID copied'),
                            ])
                        @endif
                    </div>
                </div>
                <div class="el-card-body">
                    <div class="el-check">
                        <a class="el-pill {{ $hasDocs ? 'ok' : 'wn' }}" href="{{ route('employees.show', $employee) }}#documents">
                            <span class="el-dot"></span>Docs {{ $hasDocs ? 'done' : 'pending' }}
                        </a>
                        <a class="el-pill {{ $hasBank ? 'ok' : 'wn' }}" href="{{ route('employees.show', $employee) }}#bank">
                            <span class="el-dot"></span>Bank {{ $hasBank ? 'done' : 'pending' }}
                        </a>
                    </div>
                    @if($devSalary)
                        @php
                            $cardSalAmt = $employee->currentSalary?->gross_monthly;
                            $cardSalLabel = $employee->isPieceSalary()
                                ? __('Piece')
                                : ($employee->isHoursSalary() ? __('Hours') : '—');
                            $cardSalMoney = $employee->isPieceSalary()
                                ? '—'
                                : ($cardSalAmt !== null && (float) $cardSalAmt > 0
                                    ? '₹'.number_format((float) $cardSalAmt, 0)
                                    : '—');
                        @endphp
                        <div class="el-sal el-sal-card">
                            <b>{{ $cardSalLabel }}</b>
                            <small>{{ $cardSalMoney }}</small>
                        </div>
                    @endif
                    @if(! $isManagerView)
                        <div class="el-card-access">
                            <span>{{ __('Access') }}</span>
                            @php
                                $cardParity = $deviceParity[$employee->id] ?? null;
                            @endphp
                            @include('employees._credentials', ['employee' => $employee, 'counts' => $credentialCounts[$employee->id] ?? [], 'slots' => ($credentialSlots[$employee->id] ?? []), 'canAdd' => $canBlock])
                            @include('employees._parity', ['parity' => $cardParity])
                        </div>
                    @endif
                </div>
                <footer class="el-card-foot">
                    @if($canBlock)
                        <label class="el-block-switch" title="{{ $blocked ? 'Blocked — click to unblock' : 'Active — click to block' }}">
                            <input type="checkbox" class="el-block-toggle" data-url="{{ route('employees.blocked', $employee) }}" @checked($blocked)>
                            <span class="el-switch-ui" aria-hidden="true"></span>
                            <span class="el-block-label">{{ $blocked ? __('Blocked') : __('Active') }}</span>
                        </label>
                        @include('employees._door-switch', [
                            'isDoor' => true,
                            'invert' => true,
                            'checked' => $inOpen,
                            'field' => 'in_suspended',
                            'url' => route('employees.suspended', $employee),
                            'on' => __('IN Open'),
                            'off' => __('IN Suspended'),
                            'titleOn' => __('IN open (On) — click to turn Off and suspend on the IN device'),
                            'titleOff' => __('IN suspended (Off) — click to turn On and open on the IN device'),
                        ])
                        @include('employees._door-switch', [
                            'isDoor' => true,
                            'invert' => true,
                            'checked' => $outOpen,
                            'field' => 'out_door_closed',
                            'url' => route('employees.out-door', $employee),
                            'on' => __('OUT Open'),
                            'off' => __('OUT Closed'),
                            'titleOn' => __('OUT open (On, follows shift) — click to turn Off and close the OUT door'),
                            'titleOff' => __('OUT closed (Off) — click to turn On and follow the shift again'),
                        ])
                    @else
                        @if(! $isManagerView)
                            <span class="b {{ $blocked ? 'er' : 'ok' }}">{{ $blocked ? __('Blocked') : __('Active') }}</span>
                        @endif
                        @include('employees._door-switch', [
                            'isDoor' => true,
                            'invert' => true,
                            'checked' => $inOpen,
                            'field' => 'in_suspended',
                            'url' => route('employees.suspended', $employee),
                            'on' => __('IN Open'),
                            'off' => __('IN Suspended'),
                            'titleOn' => __('IN open (On)'),
                            'titleOff' => __('IN suspended (Off)'),
                        ])
                        @include('employees._door-switch', [
                            'isDoor' => true,
                            'invert' => true,
                            'checked' => $outOpen,
                            'field' => 'out_door_closed',
                            'url' => route('employees.out-door', $employee),
                            'on' => __('OUT Open'),
                            'off' => __('OUT Closed'),
                            'titleOn' => __('OUT open (On)'),
                            'titleOff' => __('OUT closed (Off)'),
                        ])
                    @endif
                    @if(! $isManagerView)
                        <div class="el-ops">
                            <a class="ib" href="{{ route('employees.show', $employee) }}" title="View" aria-label="{{ __('View') }}"><x-i name="eye" :size="15" /></a>
                            @if($canEdit)
                                <button class="ib {{ ($cardParity['status'] ?? '') === 'mismatch' ? 'er' : '' }}" type="button" data-sync="{{ route('employees.biometrics.sync', $employee) }}" title="{{ ($cardParity['status'] ?? '') === 'mismatch' ? __('Mismatch on IN/OUT — Click to sync both') : __('Sync face & finger') }}" aria-label="{{ __('Sync face & finger') }}"><x-i name="reset" :size="15" /></button>
                                <a class="ib" href="{{ isset($listReturnUrl) && $listReturnUrl !== '' && $listReturnUrl !== route('employees.index', [], false) ? route('employees.edit', ['employee' => $employee, 'return_to' => $listReturnUrl]) : route('employees.edit', $employee) }}" data-edit-link title="{{ __('Edit') }}" aria-label="{{ __('Edit') }}"><x-i name="pen" :size="15" /></a>
                            @endif
                            @if($canDelete)
                                <form class="el-del" method="post" action="{{ route('employees.destroy', $employee) }}" data-confirm="{{ __('Delete :name? This cannot be undone.', ['name' => $employee->full_name]) }}">
                                    @csrf @method('delete')
                                    <button class="ib er" type="submit" title="Delete" aria-label="{{ __('Delete') }}"><x-i name="trash" :size="15" /></button>
                                </form>
                            @endif
                        </div>
                    @endif
                </footer>
            </article>
        @empty
            <div class="el-empty" data-list-empty>{{ __('No employees match your filters') }}</div>
        @endforelse
    </div>

    @include('partials.list-footer', ['paginator' => $employees])
</div>
