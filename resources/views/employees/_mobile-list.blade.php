@php
    $today = now('Asia/Kolkata');
    $schedule = app(\App\Services\Operations\ShiftSchedule::class);
    $viewer = auth()->user();
    $companyPay = $canSalary && \App\Support\PayAccess::companySalary($viewer);
@endphp
<div class="el-body directory-mobile" data-live-list="employees" data-total="{{ $employees->total() }}"
     data-page="{{ $employees->currentPage() }}" data-last="{{ $employees->lastPage() }}">
    <div class="directory-cards" data-list-rows>
        @forelse($employees as $employee)
            @php
                $night = $schedule->kindOn($employee, $today) === 'night';
                $role = $employee->role ?? $employee->user?->roles->first();
                $salary = ($companyPay || ($canSalary && $employee->user_id === $viewer->id)) && $employee->isHoursSalary()
                    ? $employee->currentSalary?->gross_monthly : null;
            @endphp
            <article class="directory-person" data-employee-row="{{ $employee->id }}">
                <div class="directory-name">
                    <x-employee-avatar :employee="$employee" :size="42" />
                    <div>
                        <strong>{{ $employee->full_name }}</strong>
                        <span>{{ $role?->name ?? '—' }} · {{ $employee->department?->name ?? '—' }}</span>
                    </div>
                </div>
                <div class="directory-info">
                    <span class="et-badge {{ $night ? 'is-night' : 'is-day' }}">{{ $night ? __('Night') : __('Day') }}</span>
                    <span>{{ $employee->isPieceSalary() ? __('Piece') : ($employee->isHoursSalary() ? __('Hours') : __('Unset')) }}</span>
                    @if($salary !== null)<b>₹{{ number_format((float) $salary, 2) }}</b>@endif
                    <span>{{ $employee->phone ?: '—' }}</span>
                </div>
                <div class="directory-login">
                    <div><small>{{ __('Employee ID') }}</small><b>{{ $employee->employee_code ?: '—' }}</b></div>
                    @if($canViewCredentials)
                        <div><small>{{ __('Password') }}</small><code>{{ filled($employee->generated_password) ? \App\Models\Employee::maskCredential($employee->generated_password) : '—' }}</code></div>
                        @if(filled($employee->employee_code))
                            @include('partials.copy-btn', [
                                'value' => $employee->loginCopyText(),
                                'text' => __('Copy'),
                                'aria' => __('Copy Employee ID and Password'),
                                'toast' => filled($employee->generated_password) ? __('Employee ID & Password copied') : __('Employee ID copied'),
                            ])
                        @endif
                    @endif
                </div>
            </article>
        @empty
            <div class="el-empty" data-list-empty>{{ __('No employees match your filters') }}</div>
        @endforelse
    </div>
    <div class="pgn" hidden>
        @if($employees->hasMorePages())
            <a href="{{ $employees->nextPageUrl() }}" rel="next">{{ __('Load more') }}</a>
        @endif
    </div>
</div>
