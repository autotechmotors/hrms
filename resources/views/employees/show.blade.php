@extends('layouts.app')
@section('title', $employee->full_name)
@section('content')
    @php
        $status = $employee->employmentStatus?->name ?? '—';
        $badge = $employee->employmentStatus?->is_exit ? 'er' : (str_contains(strtolower($status), 'probation') ? 'wn' : 'ok');
        $category = $employee->employeeType?->name;
        $canEdit = auth()->user()->hasPermission('employees.edit');
        $isSelf = (int) (auth()->user()->employee?->id ?? 0) === (int) $employee->id;
        $canEditOwnProfile = $isSelf && auth()->user()->hasPermission('profile.edit');
        $hasDocumentSection = ($canViewDocuments ?? false) || ($canAddDocuments ?? false);
        $hasBankSection = ($canViewAccount ?? false) || ($canAddBank ?? false) || ($canEditBank ?? false);
        $showBankForm = ($activeBank && ($canEditBank ?? false))
            || (! $activeBank && (($canAddBank ?? false) || ($canEditBank ?? false)));
        $shownManager = $employee->manager?->is_blocked && ! app(\App\Services\AccessScope::class)->seesBlocked(auth()->user())
            ? null
            : $employee->manager;
        $shiftToday = app(\App\Services\Operations\ShiftSchedule::class)->kindOn($employee, now());
        $payTag = $employee->isPieceSalary()
            ? ['label' => __('Piece'), 'class' => 'is-piece']
            : ($employee->isHoursSalary()
                ? ['label' => __('Salary'), 'class' => 'is-salary']
                : ['label' => __('Unset'), 'class' => 'is-unset']);

        $attStats = ['total' => 0, 'present' => 0, 'absent' => 0, 'off' => 0];
        if ($attendanceRows !== null) {
            $attStats['total'] = count($attendanceRows);
            foreach ($attendanceRows as $r) {
                $st = (string) ($r['day']?->status ?? '');
                if (in_array($st, ['present', 'late', 'half_day'], true)) {
                    $attStats['present']++;
                } elseif ($st === 'absent') {
                    $attStats['absent']++;
                } elseif (in_array($st, ['on_leave', 'holiday', 'weekly_off'], true)) {
                    $attStats['off']++;
                }
            }
        }

        $hoursPayDetail = $hoursPayDetail ?? null;
        $assignedSummary = $assignedSummary ?? ['direct' => 0, 'total' => 0];
        $canViewSalaryAmt = (bool) ($hoursPayDetail['canViewSalary'] ?? false);
        $canViewRentAmt = (bool) ($hoursPayDetail['canViewRent'] ?? false);
        $canEditRentFlag = (bool) ($canEditRent ?? ($hoursPayDetail['canEditRent'] ?? false));
        $currentSalaryAmt = $canViewSalaryAmt ? ($hoursPayDetail['current']?->gross_monthly ?? null) : null;
        $currentRentAmt = $canViewRentAmt ? ($hoursPayDetail['rentDetail']['current']?->monthly_amount ?? null) : null;
        $nextRentObj = $canViewRentAmt ? ($hoursPayDetail['rentDetail']['upcoming'] ?? null) : null;
        $hoursPayCountLabel = match (true) {
            ! $employee->isPieceSalary() && $currentSalaryAmt && $currentRentAmt > 0 => '₹'.number_format((float) $currentSalaryAmt, 0).' + ₹'.number_format((float) $currentRentAmt, 0).'R',
            ! $employee->isPieceSalary() && $currentSalaryAmt => '₹'.number_format((float) $currentSalaryAmt, 0),
            $currentRentAmt > 0 => 'Rent ₹'.number_format((float) $currentRentAmt, 0),
            $nextRentObj !== null => 'Next ₹'.number_format((float) $nextRentObj->monthly_amount, 0).'R',
            default => null,
        };

        // Advance history intentionally sits above Attendance in both the right menu and stage flow.
        $sections = array_filter([
            'identity' => ['label' => __('Identity & login'), 'hint' => __('Name, ID and password'), 'icon' => 'face', 'count' => null],
            'contact' => ['label' => __('Contact & address'), 'hint' => __('Phone, email and home'), 'icon' => 'phone', 'count' => null],
            'placement' => ['label' => __('Placement & terms'), 'hint' => __('Dept, role, joining and team'), 'icon' => 'building', 'count' => $assignedSummary['total'] > 0 ? (string) $assignedSummary['total'] : null],
            'hours_pay' => ! empty($hoursPayDetail) ? ['label' => __('Hours, shift & salary'), 'hint' => $employee->isPieceSalary() ? __('Clocks, shift, pay type & rent') : __('Working hours, shift, salary & rent'), 'icon' => 'wallet', 'count' => $hoursPayCountLabel] : null,
            'advances' => ! empty($advanceHistory) ? ['label' => __('Advance history'), 'hint' => __('Advances and recoveries'), 'icon' => 'wallet', 'count' => (string) $advanceHistory['taken']] : null,
            'attendance' => $attendanceRows !== null ? ['label' => __('Attendance'), 'hint' => __('Summary and view log'), 'icon' => 'clock', 'count' => $attStats['total'].'d'] : null,
            'documents' => $hasDocumentSection ? ['label' => __('Documents'), 'hint' => __('Files and ID proofs'), 'icon' => 'file', 'count' => (string) $employee->documents->count()] : null,
            'bank' => $hasBankSection ? ['label' => __('Bank account'), 'hint' => __('Salary payout account'), 'icon' => 'bank', 'count' => (string) $employee->bankAccounts->count()] : null,
            'custom' => $customFields->isNotEmpty() ? ['label' => __('Custom fields'), 'hint' => __('Extra company details'), 'icon' => 'set', 'count' => (string) $customFields->count()] : null,
            'history' => ['label' => __('Movement & exit'), 'hint' => __('Transfers and exit info'), 'icon' => 'log', 'count' => (string) $employee->events->count()],
        ]);
        $paneAttrs = fn (string $key) => 'id="ef-pane-'.$key.'" role="tabpanel" aria-labelledby="ef-tab-'.$key.'" data-ef-pane="'.$key.'"';
        $paneClass = fn (string $key) => 'card ef-sec ef-pane'.($key === 'identity' ? ' is-on' : '');
    @endphp

    <div class="ph ef-head">
        <div>
            <x-back :href="route('employees.index')" :label="__('Employees')" />
            <h1>{{ $employee->full_name }}</h1>
            <p>{{ $employee->employee_code }} · {{ $employee->department?->name ?? '—' }}@if($category) · {{ $category }}@endif</p>
        </div>
        <div class="ac">
            @if(!empty($deviceParity))
                <div id="syncBiometricsParity">
                    @include('employees._parity', ['parity' => $deviceParity])
                </div>
            @endif
            @if($attendanceRows !== null)
                <a class="btn" href="{{ route('attendance.show', ['employee' => $employee, 'date' => now()->toDateString()]) }}">{{ __('Attendance') }}</a>
            @endif
            @if($canEditOwnProfile && ! $canEdit)
                <a class="btn" href="{{ route('profile.edit') }}"><x-i name="pen" :size="14" />{{ __('My Profile') }}</a>
            @endif
            @if($canBiometrics ?? false)
                <button class="btn" type="button" id="syncBiometrics" data-url="{{ route('employees.biometrics.sync', $employee) }}">{{ __('Sync face & finger') }}</button>
            @endif
            @if($canEdit)
                <a class="btn pr" href="{{ route('employees.edit', $employee) }}"><x-i name="pen" :size="14" />{{ __('Edit') }}</a>
            @elseif($canEditRentFlag)
                <a class="btn pr" href="{{ route('employees.edit', $employee) }}#hoursAndPaySection"><x-i name="pen" :size="14" />{{ __('Edit rent') }}</a>
            @endif
        </div>
    </div>

    @if(session('login'))
        <section class="card ed-login-flash mb-3">
            <header>
                <div>
                    <h3>{{ __('Login created') }}</h3>
                    <p>{{ session('login.name') }} can sign in with Employee ID and password</p>
                </div>
                @include('partials.copy-btn', [
                    'value' => 'Employee ID: '.session('login.employee_id')."\nPassword: ".session('login.password'),
                    'text' => 'Copy both',
                    'aria' => 'Copy login',
                ])
            </header>
            <div class="cb ed-login-grid">
                @include('partials.copy-field', ['label' => 'Employee ID', 'value' => session('login.employee_id')])
                @include('partials.copy-field', ['label' => 'Password', 'value' => session('login.password')])
            </div>
        </section>
    @endif

    <div class="ef-studio ed-studio" id="employeeProfileStudio" data-ef-active="identity">
        <noscript><style>.ef-pane{display:block!important}.ef-rail,.ef-step{display:none!important}.ef-studio{display:block!important}</style></noscript>

        <div class="ef-stage">
            <div class="ef-main">
                <section class="{{ $paneClass('identity') }}" {!! $paneAttrs('identity') !!}>
                    <header>
                        <span class="ef-ico"><x-i name="face" :size="18" /></span>
                        <div>
                            <h3>{{ __('Identity & login') }}</h3>
                            <p>{{ __('Name, personal identity, and login credentials on the roster') }}</p>
                        </div>
                    </header>
                    <div class="cb">
                        <h4 class="ef-group">{{ __('Personal details') }}</h4>
                        <div class="ed-kv ed-kv-3">
                            <div><span>{{ __('First name') }}</span><b>{{ $employee->first_name }}</b></div>
                            <div><span>{{ __('Middle name') }}</span><b>{{ $employee->middle_name ?: '—' }}</b></div>
                            <div><span>{{ __('Last name') }}</span><b>{{ $employee->last_name }}</b></div>
                            <div><span>{{ __('Gender') }}</span><b>{{ $employee->gender ? ucfirst($employee->gender) : '—' }}</b></div>
                            <div><span>{{ __('Date of birth') }}</span><b>{{ $employee->date_of_birth?->format('d M Y') ?? '—' }}</b></div>
                            <div><span>{{ __('Status & Pay') }}</span><b>{{ $status }} · {{ $payTag['label'] }}</b></div>
                        </div>

                        <h4 class="ef-group mt-4">{{ __('Login credentials') }}</h4>
                        <div class="ed-cred-row">
                            <span class="copy-field">
                                <span class="copy-field-label">{{ __('Employee ID') }}</span>
                                <span class="copy-field-box"><code class="copy-field-value">{{ $employee->employee_code ?: '—' }}</code></span>
                            </span>
                            @if($canViewCredentials ?? false)
                                <span class="copy-field">
                                    <span class="copy-field-label">{{ __('Password') }}</span>
                                    <span class="copy-field-box"><code class="copy-field-value">{{ filled($employee->generated_password) ? \App\Models\Employee::maskCredential($employee->generated_password) : '—' }}</code></span>
                                </span>
                                @if(filled($employee->employee_code))
                                    <div class="ed-cred-copy">
                                        @include('partials.copy-btn', [
                                            'value' => $employee->loginCopyText(),
                                            'text' => __('Copy login'),
                                            'aria' => __('Copy Employee ID and Password'),
                                            'toast' => filled($employee->generated_password)
                                                ? __('Employee ID & Password copied')
                                                : __('Employee ID copied'),
                                        ])
                                    </div>
                                @endif
                            @else
                                <span class="copy-field">
                                    <span class="copy-field-label">{{ __('Password') }}</span>
                                    <span class="copy-field-box"><code class="copy-field-value">••••</code></span>
                                </span>
                            @endif
                        </div>
                    </div>
                </section>

                <section class="{{ $paneClass('contact') }}" {!! $paneAttrs('contact') !!}>
                    <header>
                        <span class="ef-ico"><x-i name="phone" :size="18" /></span>
                        <div>
                            <h3>{{ __('Contact & address') }}</h3>
                            <p>{{ __('How you reach them at work and where they live') }}</p>
                        </div>
                    </header>
                    <div class="cb">
                        <h4 class="ef-group">{{ __('Contact') }}</h4>
                        <div class="ed-kv ed-kv-3">
                            <div>
                                <span>{{ __('Phone') }}</span>
                                <b>
                                    @if(filled($employee->phone))
                                        <a class="el-link" href="tel:{{ preg_replace('/[^\d+]/', '', $employee->phone) }}">{{ $employee->phone }}</a>
                                    @else
                                        —
                                    @endif
                                </b>
                            </div>
                            <div><span>{{ __('Alternate phone') }}</span><b>{{ $employee->alternate_phone ?? '—' }}</b></div>
                            <div><span>{{ __('Email') }}</span><b>{{ $employee->email ?? '—' }}</b></div>
                        </div>

                        <h4 class="ef-group mt-4">{{ __('Address') }}</h4>
                        <div class="ed-kv ed-kv-3">
                            <div><span>{{ __('Address') }}</span><b>{{ $employee->address ?: '—' }}</b></div>
                            <div><span>{{ __('City') }}</span><b>{{ $employee->city ?: '—' }}</b></div>
                            <div><span>{{ __('State') }}</span><b>{{ $employee->state ?: '—' }}</b></div>
                            <div><span>{{ __('Postal code') }}</span><b>{{ $employee->postal_code ?: '—' }}</b></div>
                        </div>
                    </div>
                </section>

                <section class="{{ $paneClass('placement') }}" {!! $paneAttrs('placement') !!}>
                    <header>
                        <span class="ef-ico"><x-i name="building" :size="18" /></span>
                        <div>
                            <h3>{{ __('Placement & terms') }}</h3>
                            <p>{{ __('Where they sit in the organisation, joining, and pay terms') }}</p>
                        </div>
                    </header>
                    <div class="cb">
                        <h4 class="ef-group">{{ __('Organisation') }}</h4>
                        <div class="ed-kv ed-kv-3">
                            <div><span>{{ __('Department') }}</span><b>{{ $employee->department?->name ?? '—' }}</b></div>
                            <div><span>{{ __('Category') }}</span><b>{{ $category ?: '—' }}</b></div>
                            <div><span>{{ __('Status') }}</span><b>{{ $status }}</b></div>
                            <div><span>{{ __('Role') }}</span><b>{{ $employee->role?->name ?? '—' }}</b></div>
                            <div>
                                <span>{{ __('Parent') }}</span>
                                <b>
                                    {{ $shownManager?->full_name ?? __('No parent') }}
                                    @if($shownManager)
                                        <small class="ed-muted">· {{ $shownManager->employee_code }}@if($shownManager->role) · {{ $shownManager->role->name }}@elseif($shownManager->department) · {{ $shownManager->department->name }}@endif</small>
                                    @endif
                                </b>
                            </div>
                            <div>
                                <span>{{ __('Assigned team') }}</span>
                                <b>{{ $assignedSummary['total'] > 0 ? __(':total assigned (:direct direct)', ['total' => $assignedSummary['total'], 'direct' => $assignedSummary['direct']]) : '—' }}</b>
                            </div>
                        </div>

                        <h4 class="ef-group mt-4">{{ __('Employment terms') }}</h4>
                        <div class="ed-kv ed-kv-3">
                            <div><span>{{ __('Joining date') }}</span><b>{{ $employee->joining_date?->format('d M Y') ?? '—' }}</b></div>
                            <div><span>{{ __('Confirmation date') }}</span><b>{{ $employee->confirmation_date?->format('d M Y') ?? '—' }}</b></div>
                            <div><span>{{ __('Probation period') }}</span><b>{{ $employee->probation_days !== null ? $employee->probation_days.' '.__('days') : '—' }}</b></div>
                            <div><span>{{ __('Notice period') }}</span><b>{{ $employee->notice_period_days !== null ? $employee->notice_period_days.' '.__('days') : '—' }}</b></div>
                            <div><span>{{ __('Salary type') }}</span><b>{{ $employee->salaryTypeLabel() }}</b></div>
                            <div><span>{{ __('Shift today') }}</span><b>{{ $shiftToday === 'night' ? __('Night') : __('Day') }}</b></div>
                        </div>
                        @if($employee->isPieceSalary())
                            <p class="ef-hint mt-2 mb-0">{{ __('Piece based — attendance only. This person is not included on salary sheets.') }}</p>
                        @endif
                    </div>
                </section>

                @if(! empty($hoursPayDetail))
                    <section class="ef-hp-wrap ef-pane" id="ef-pane-hours_pay" role="tabpanel" aria-labelledby="ef-tab-hours_pay" data-ef-pane="hours_pay" data-hp="all">
                        <div class="card ef-hp-head">
                            <div class="ef-hp-title">
                                <span class="ef-ico"><x-i name="wallet" :size="18" /></span>
                                <div>
                                    <h2>{{ __('Working hours, salary & rent') }}</h2>
                                    <p>{{ ($hoursPayDetail['canEditSalary'] ?? false)
                                        ? __('Edit clocks, day/night shift schedule, salary, and monthly rent below.')
                                        : (($hoursPayDetail['canEditRent'] ?? false)
                                            ? ($hoursPayDetail['canEditHours'] ?? false
                                                ? __('Edit working hours, shift schedule, and monthly rent below.')
                                                : __('Add and update monthly rent for this employee below.'))
                                            : (($hoursPayDetail['canEditHours'] ?? false)
                                                ? __('Edit working hours and day/night shift schedule. Salary, rent & history stay view-only.')
                                                : __('Full working hours, day/night shift schedule, and rent history.'))) }}</p>
                                </div>
                            </div>
                            <div class="ef-subtabs" role="tablist" aria-label="{{ __('Working hours & salary') }}">
                                @php
                                    $hpTabs = [['all', __('All'), 'list'], ['hours', __('Working hours'), 'clock'], ['shift', __('Day and night'), 'cal']];
                                    if ($hoursPayDetail['canViewSalary'] ?? false) {
                                        $hpTabs[] = ['salary', __('Salary & history'), 'wallet'];
                                    }
                                    if ($hoursPayDetail['canViewRent'] ?? false) {
                                        $hpTabs[] = ['rent', __('Monthly rent'), 'building'];
                                    }
                                @endphp
                                @foreach($hpTabs as $sub)
                                    <button type="button" role="tab" class="ef-sub{{ $loop->first ? ' is-on' : '' }}" data-hp-tab="{{ $sub[0] }}" aria-selected="{{ $loop->first ? 'true' : 'false' }}">
                                        <x-i :name="$sub[2]" :size="14" />{{ $sub[1] }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                        <div class="hp" id="hpDetail">
                            @include('operations.hours-pay._detail', $hoursPayDetail)
                        </div>
                    </section>
                @endif

                @if(!empty($advanceHistory))
                    <div class="ef-pane ed-pane-wrap" {!! $paneAttrs('advances') !!}>
                        @include('employees._advances', ['advanceHistory' => $advanceHistory])
                    </div>
                @endif

                @if($attendanceRows !== null)
                    <section class="{{ $paneClass('attendance') }}" {!! $paneAttrs('attendance') !!} data-ed-attendance>
                        <header>
                            <span class="ef-ico"><x-i name="clock" :size="18" /></span>
                            <div class="ed-hdr-copy">
                                <h3>{{ __('Attendance') }}</h3>
                                <p>{{ __('Recent :count days summary — click View to inspect daily punches', ['count' => $attStats['total']]) }}</p>
                            </div>
                            <div class="ed-att-actions">
                                <button
                                    type="button"
                                    class="btn pr sm"
                                    id="edAttToggleBtn"
                                    aria-expanded="false"
                                    aria-controls="edAttListWrap"
                                    data-label-view="{{ __('View') }}"
                                    data-label-hide="{{ __('Hide') }}"
                                >
                                    <x-i name="eye" :size="14" />
                                    <span>{{ __('View') }}</span>
                                </button>
                                <a class="btn sm" href="{{ route('attendance.show', $employee) }}">{{ __('Open register') }}</a>
                            </div>
                        </header>
                        <div class="cb" id="attendance">
                            <div class="ed-att-summary">
                                <div><small>{{ __('Recent days') }}</small><b>{{ $attStats['total'] }}</b></div>
                                <div><small>{{ __('Present / Late') }}</small><b class="is-ok">{{ $attStats['present'] }}</b></div>
                                <div><small>{{ __('Absent') }}</small><b class="is-er">{{ $attStats['absent'] }}</b></div>
                                <div><small>{{ __('Leave / Holiday / Off') }}</small><b>{{ $attStats['off'] }}</b></div>
                            </div>
                            <div id="edAttListWrap" hidden>
                                <div class="ed-att">
                                    @foreach($attendanceRows as $row)
                                        @php
                                            $day = $row['day'];
                                            $worked = $day?->minutes_worked;
                                            $workedLabel = $worked === null || $worked === '' ? '—' : ((int) intdiv((int) $worked, 60) > 0 ? sprintf('%dh %02dm', intdiv((int) $worked, 60), ((int) $worked) % 60) : sprintf('%dm', (int) $worked));
                                            $when = \Carbon\Carbon::parse($row['date']);
                                        @endphp
                                        <a class="ed-att-row" href="{{ route('attendance.show', ['employee' => $employee, 'date' => $when->toDateString()]) }}">
                                            <b>{{ $when->isToday() ? __('Today') : $when->format('D, d M Y') }}</b>
                                            <span>{{ \App\Support\Clock::time($day?->punch_in) }} – {{ \App\Support\Clock::time($day?->punch_out) }}</span>
                                            <span>{{ $workedLabel }}</span>
                                            <span class="b">{{ $day ? str_replace('_', ' ', (string) $day->status) : __('Not calculated') }}</span>
                                        </a>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </section>
                @endif

                @if($hasDocumentSection)
                    <section class="{{ $paneClass('documents') }}" {!! $paneAttrs('documents') !!}>
                        <header>
                            <span class="ef-ico"><x-i name="file" :size="18" /></span>
                            <div class="ed-hdr-copy">
                                <h3>{{ __('Documents') }}</h3>
                                <p>{{ ($canDeleteDocuments ?? false) ? __('Files linked to this person') : __('View-only documents (no inline edit)') }}</p>
                            </div>
                            @if($canAddDocuments ?? false)
                                <button class="btn sm pr" type="button" data-bs-toggle="modal" data-bs-target="#docUploadModal"><x-i name="plus" :size="14" />{{ __('Add') }}</button>
                            @endif
                        </header>
                        <div class="cb" id="documents">
                            <div class="ed-docs ed-docs-grid">
                                @forelse($employee->documents as $document)
                                    @php
                                        $mime = (string) ($document->mime ?? '');
                                        $isImage = str_starts_with($mime, 'image/');
                                        $isPdf = $mime === 'application/pdf' || str_ends_with(strtolower((string) $document->original_name), '.pdf');
                                        $sizeKb = $document->size ? round($document->size / 1024, 1).' KB' : null;
                                    @endphp
                                    <article class="ed-doc">
                                        <div class="ed-doc-preview">
                                            @if($isImage)
                                                <img src="{{ route('employees.documents.view', [$employee, $document]) }}" alt="{{ $document->title }}">
                                            @else
                                                <div class="ed-doc-fallback">
                                                    <x-i name="file" :size="22" />
                                                    <span>{{ $isPdf ? 'PDF' : strtoupper(pathinfo((string) $document->original_name, PATHINFO_EXTENSION) ?: 'FILE') }}</span>
                                                </div>
                                            @endif
                                        </div>
                                        <div class="ed-doc-meta">
                                            <b>{{ $document->title }}</b>
                                            <small>{{ $document->original_name }}@if($sizeKb) · {{ $sizeKb }}@endif</small>
                                            <div class="el-ops">
                                                @if($canViewDocuments ?? false)
                                                    <button class="ib" type="button" title="{{ __('View') }}" aria-label="{{ __('View') }}"
                                                        data-bs-toggle="modal" data-bs-target="#docViewModal"
                                                        data-title="{{ $document->title }}"
                                                        data-name="{{ $document->original_name }}"
                                                        data-src="{{ route('employees.documents.view', [$employee, $document]) }}"
                                                        data-kind="{{ $isImage ? 'image' : ($isPdf ? 'pdf' : 'file') }}"
                                                        data-download="{{ route('employees.documents.download', [$employee, $document]) }}">
                                                        <x-i name="eye" :size="14" />
                                                    </button>
                                                    <a class="ib" href="{{ route('employees.documents.download', [$employee, $document]) }}" title="{{ __('Download') }}" aria-label="{{ __('Download') }}"><x-i name="dl" :size="14" /></a>
                                                @endif
                                                @if($canDeleteDocuments ?? false)
                                                    <form method="post" action="{{ route('employees.documents.destroy', [$employee, $document]) }}" data-confirm="{{ __('Delete this document?') }}">
                                                        @csrf @method('delete')
                                                        <button class="ib er" type="submit" title="{{ __('Delete') }}" aria-label="{{ __('Delete') }}"><x-i name="trash" :size="14" /></button>
                                                    </form>
                                                @endif
                                            </div>
                                        </div>
                                    </article>
                                @empty
                                    <p class="ed-empty">{{ __('No documents uploaded.') }}</p>
                                @endforelse
                            </div>
                        </div>
                    </section>
                @endif

                @if($hasBankSection)
                    <section class="{{ $paneClass('bank') }}" {!! $paneAttrs('bank') !!}>
                        <header>
                            <span class="ef-ico"><x-i name="bank" :size="18" /></span>
                            <div class="ed-hdr-copy">
                                <h3>{{ __('Bank accounts') }}</h3>
                                <p>{{ __('Used when a salary payment file is prepared') }}</p>
                            </div>
                            @if($activeBank && ($canEditBank ?? false))
                                <button class="ib" type="button" title="{{ __('Edit') }}" aria-label="{{ __('Edit') }}" data-bs-toggle="modal" data-bs-target="#bankModal"><x-i name="pen" :size="15" /></button>
                            @elseif(! $activeBank && (($canAddBank ?? false) || ($canEditBank ?? false)))
                                <button class="btn sm pr" type="button" data-bs-toggle="modal" data-bs-target="#bankModal"><x-i name="plus" :size="14" />{{ __('Add') }}</button>
                            @endif
                        </header>
                        <div class="cb" id="bank">
                            <div class="ed-stack">
                                @forelse($employee->bankAccounts as $account)
                                    @php
                                        $accountNumber = ($canViewAccount || ($canManageBank ?? false))
                                            ? (string) $account->account_number
                                            : $account->masked_account;
                                        $bankName = \App\Support\BankName::orFromIfsc($account->bank_name, $account->ifsc);
                                        $copyText = implode("\n", array_filter([
                                            __('Beneficiary').': '.($account->beneficiary_name ?: '—'),
                                            __('Bank').': '.$bankName,
                                            __('Account').': '.$accountNumber,
                                            filled($account->ifsc) ? __('IFSC').': '.$account->ifsc : null,
                                            $account->branch_name ? __('Branch').': '.$account->branch_name : null,
                                            __('Effective from').': '.$account->effective_from->format('d M Y'),
                                            __('Status').': '.($account->is_active ? __('Active') : __('Historical')),
                                        ]));
                                    @endphp
                                    <div class="ed-bank {{ $account->is_active ? 'on' : '' }}">
                                        <div class="ed-bank-top">
                                            <b>{{ $bankName !== '' ? $bankName : '—' }}</b>
                                            <span class="b {{ $account->is_active ? 'ok' : '' }}">{{ $account->is_active ? __('Active') : __('Historical') }}</span>
                                        </div>
                                        <span>{{ $account->masked_account }}</span>
                                        <small>@if(filled($account->ifsc)){{ $account->ifsc }} · @endif{{ __('from') }} {{ $account->effective_from->format('d M Y') }}</small>
                                        @if($account->beneficiary_name)
                                            <small>{{ __('Beneficiary') }}: {{ $account->beneficiary_name }}</small>
                                        @endif
                                        <div class="el-ops ed-bank-ops">
                                            @include('partials.copy-btn', [
                                                'value' => $copyText,
                                                'aria' => __('Copy bank details'),
                                                'class' => 'ib',
                                            ])
                                            <button
                                                class="ib"
                                                type="button"
                                                title="{{ __('View') }}"
                                                aria-label="{{ __('View') }}"
                                                data-bs-toggle="modal"
                                                data-bs-target="#bankViewModal"
                                                data-bank="{{ $bankName }}"
                                                data-beneficiary="{{ $account->beneficiary_name }}"
                                                data-account="{{ $accountNumber }}"
                                                data-masked="{{ $account->masked_account }}"
                                                data-ifsc="{{ $account->ifsc }}"
                                                data-branch="{{ $account->branch_name }}"
                                                data-from="{{ $account->effective_from->format('d M Y') }}"
                                                data-status="{{ $account->is_active ? __('Active') : __('Historical') }}"
                                                data-copy="{{ $copyText }}"
                                            ><x-i name="eye" :size="15" /></button>
                                        </div>
                                    </div>
                                @empty
                                    <p class="ed-empty">{{ __('No bank account recorded.') }}</p>
                                @endforelse
                            </div>
                        </div>
                    </section>
                @endif

                @if($customFields->isNotEmpty())
                    <section class="{{ $paneClass('custom') }}" {!! $paneAttrs('custom') !!}>
                        <header>
                            <span class="ef-ico"><x-i name="set" :size="18" /></span>
                            <div>
                                <h3>{{ __('Custom fields') }}</h3>
                                <p>{{ __('Extra details configured for this company') }}</p>
                            </div>
                        </header>
                        <div class="cb">
                            <div class="ed-kv ed-kv-3">
                                @foreach($customFields as $field)
                                    @php $current = optional($employee->customValues->firstWhere('employee_custom_field_id', $field->id))->value; @endphp
                                    <div><span>{{ $field->name }}</span><b>{{ $current ?: '—' }}</b></div>
                                @endforeach
                            </div>
                        </div>
                    </section>
                @endif

                <section class="{{ $paneClass('history') }}" {!! $paneAttrs('history') !!}>
                    <header>
                        <span class="ef-ico"><x-i name="log" :size="18" /></span>
                        <div class="ed-hdr-copy">
                            <h3>{{ __('Movement & exit') }}</h3>
                            <p>{{ __('Transfers, status changes, and exit details') }}</p>
                        </div>
                        @if($canExits ?? false)
                            @if($employee->latestExit)
                                <button class="ib" type="button" title="{{ __('Edit exit') }}" aria-label="{{ __('Edit exit') }}" data-bs-toggle="modal" data-bs-target="#exitModal"><x-i name="pen" :size="15" /></button>
                            @else
                                <button class="btn sm" type="button" data-bs-toggle="modal" data-bs-target="#exitModal"><x-i name="plus" :size="14" />{{ __('Record exit') }}</button>
                            @endif
                        @endif
                    </header>
                    <div class="cb" id="history">
                        <h4 class="ef-group">{{ __('Movement history') }}</h4>
                        <div class="ed-timeline">
                            @forelse($employee->events as $event)
                                <div class="ed-tl-item">
                                    <span class="ed-tl-dot"></span>
                                    <div>
                                        <b>{{ ucfirst(str_replace('_', ' ', $event->event_type)) }}</b>
                                        <small>{{ $event->effective_date->format('d M Y') }}</small>
                                        <p>{{ $event->reason }}</p>
                                    </div>
                                </div>
                            @empty
                                <p class="ed-empty">{{ __('No transfers or status changes recorded.') }}</p>
                            @endforelse
                        </div>

                        @if($canExits ?? false)
                            <div id="exit">
                                <h4 class="ef-group mt-4">{{ __('Exit details') }}</h4>
                                @if($employee->latestExit)
                                    <div class="ed-kv ed-kv-3">
                                        <div><span>{{ __('Resignation') }}</span><b>{{ $employee->latestExit->resignation_date?->format('d M Y') ?? '—' }}</b></div>
                                        <div><span>{{ __('Last working day') }}</span><b>{{ $employee->latestExit->last_working_date?->format('d M Y') ?? '—' }}</b></div>
                                        <div><span>{{ __('Status') }}</span><b>{{ $employee->latestExit->employmentStatus?->name ?? '—' }}</b></div>
                                        <div><span>{{ __('Reason') }}</span><b>{{ $employee->latestExit->reason ?: '—' }}</b></div>
                                        <div><span>{{ __('FnF') }}</span><b>{{ str_replace('_', ' ', ucfirst($employee->latestExit->fnf_status ?? '—')) }}</b></div>
                                        @if($employee->latestExit->notes)
                                            <div><span>{{ __('Notes') }}</span><b>{{ $employee->latestExit->notes }}</b></div>
                                        @endif
                                    </div>
                                @else
                                    <p class="ed-empty">{{ __('No exit recorded. Use Record exit to capture resignation details.') }}</p>
                                @endif
                            </div>
                        @endif
                    </div>
                </section>
            </div>

            <div class="ef-bar">
                <div class="ef-step">
                    <button type="button" class="btn" data-ef-step="-1" disabled><x-i name="back" :size="15" />{{ __('Previous') }}</button>
                    <span class="ef-count"><b data-ef-index>1</b> / {{ count($sections) }}</span>
                    <button type="button" class="btn" data-ef-step="1">{{ __('Next') }}<x-i name="right" :size="15" /></button>
                </div>
                <div class="ef-save">
                    <button type="button" class="btn" id="edViewAllBtn" aria-pressed="false">{{ __('View all') }}</button>
                    @if($canEdit)
                        <a class="btn pr" href="{{ route('employees.edit', $employee) }}"><x-i name="pen" :size="14" />{{ __('Edit employee') }}</a>
                    @elseif($canEditRentFlag)
                        <a class="btn pr" href="{{ route('employees.edit', $employee) }}#hoursAndPaySection"><x-i name="pen" :size="14" />{{ __('Edit rent') }}</a>
                    @endif
                </div>
            </div>
        </div>

        <aside class="card ef-rail">
            <section class="ef-person">
                <div class="ef-person-top">
                    <button
                        type="button"
                        class="att-zoom ef-thumb"
                        @if($employee->photograph_path) data-photo="{{ route('employees.photo', $employee) }}" @endif
                        title="{{ __('Photograph') }}"
                    >
                        <x-employee-avatar :employee="$employee" :size="60" />
                    </button>
                    <div class="ef-person-copy">
                        <b>{{ $employee->full_name }}</b>
                        <small data-ef-code>{{ $employee->employee_code }}</small>
                        <small>{{ $employee->department?->name ?? __('No department') }}</small>
                        <div class="ed-person-badges">
                            <span class="b {{ $badge }}">{{ $status }}</span>
                            <span class="et-badge {{ $shiftToday === 'night' ? 'is-night' : 'is-day' }}">{{ $shiftToday === 'night' ? __('Night') : __('Day') }}</span>
                            <span class="el-pay-tag {{ $payTag['class'] }}">{{ $payTag['label'] }}</span>
                            @if($employee->is_blocked)
                                <span class="b er">{{ __('Blocked') }}</span>
                            @endif
                        </div>
                    </div>
                </div>
            </section>

            <nav class="ef-tabs" role="tablist" aria-orientation="vertical" aria-label="{{ __('Sections') }}">
                <small class="ef-tabs-cap">{{ __('Sections') }}</small>
                @foreach($sections as $key => $section)
                    <button type="button" role="tab" id="ef-tab-{{ $key }}" class="ef-tab{{ $loop->first ? ' is-on' : '' }}"
                        data-ef-tab="{{ $key }}"
                        aria-controls="ef-pane-{{ $key }}"
                        aria-selected="{{ $loop->first ? 'true' : 'false' }}"
                        tabindex="{{ $loop->first ? '0' : '-1' }}">
                        <span class="ef-tab-ico"><x-i :name="$section['icon']" :size="16" /></span>
                        <span class="ef-tab-copy"><b>{{ $section['label'] }}</b><small>{{ $section['hint'] }}</small></span>
                        @if($section['count'] !== null)
                            <span class="ed-count-pill">{{ $section['count'] }}</span>
                        @endif
                    </button>
                @endforeach
            </nav>
            <p class="ef-rail-foot">
                <span>{{ $employee->phone ?: __('No phone') }}</span>
                <span>{{ $employee->joining_date?->format('d M Y') ?? '—' }}</span>
            </p>
        </aside>

        <div id="attView" class="att-view" hidden>
            <button type="button" class="att-view-x btn" data-close>{{ __('Close') }}</button>
            <img id="attViewImg" alt="{{ $employee->full_name }}">
        </div>
    </div>

    @if($canAddDocuments ?? false)
    <div class="modal fade" id="docUploadModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form class="modal-content" method="post" action="{{ route('employees.documents.store', $employee) }}" enctype="multipart/form-data">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">{{ __('Upload document') }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body">
                    <x-text-field name="title" :label="__('Title')" required />
                    <x-text-field name="document" :label="__('File')" type="file" required />
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                    <button class="btn pr" type="submit">{{ __('Upload') }}</button>
                </div>
            </form>
        </div>
    </div>
    @endif

    @if($canViewDocuments ?? false)
    <div class="modal fade" id="docViewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="docViewTitle">{{ __('Document') }}</h5>
                        <small class="ed-muted" id="docViewName"></small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body ed-viewer">
                    <img id="docViewImage" alt="" hidden>
                    <iframe id="docViewFrame" title="{{ __('Document preview') }}" hidden></iframe>
                    <div id="docViewFile" class="ed-viewer-file" hidden>
                        <x-i name="file" :size="28" />
                        <p>{{ __('Preview is not available for this file type.') }}</p>
                        <a class="btn pr" id="docViewDownload" href="#">{{ __('Download file') }}</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
    @endif

    <div class="modal fade" id="bankViewModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title" id="bankViewTitle">{{ __('Bank account') }}</h5>
                        <small class="ed-muted" id="bankViewStatus"></small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body">
                    <div class="ed-kv ed-kv-1" id="bankViewFacts">
                        <div><span>{{ __('Beneficiary') }}</span><b id="bankViewBeneficiary">—</b></div>
                        <div><span>{{ __('Bank') }}</span><b id="bankViewBank">—</b></div>
                        <div><span>{{ __('Account number') }}</span><b id="bankViewAccount">—</b></div>
                        <div><span>{{ __('IFSC') }}</span><b id="bankViewIfsc">—</b></div>
                        <div><span>{{ __('Branch') }}</span><b id="bankViewBranch">—</b></div>
                        <div><span>{{ __('Effective from') }}</span><b id="bankViewFrom">—</b></div>
                    </div>
                </div>
                <div class="modal-footer">
                    @include('partials.copy-btn', [
                        'value' => '',
                        'text' => __('Copy details'),
                        'aria' => __('Copy bank details'),
                        'class' => 'btn',
                    ])
                    <button type="button" class="btn pr" data-bs-dismiss="modal">{{ __('Close') }}</button>
                </div>
            </div>
        </div>
    </div>

    @if($showBankForm)
    <div class="modal fade" id="bankModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form class="modal-content" method="post" action="{{ route('employees.bank-accounts.store', $employee) }}">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">{{ $activeBank ? __('Edit bank account') : __('Add bank account') }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body">
                    @if($activeBank)
                        <p class="ef-hint">{{ __('Saving creates the new active account and keeps the previous one in history.') }}</p>
                    @endif
                    <x-text-field name="beneficiary_name" :label="__('Beneficiary')" :value="$activeBank?->beneficiary_name ?: $employee->full_name" required />
                    <x-text-field name="bank_name" :label="__('Bank')" :value="$activeBank?->bank_name" :placeholder="__('Filled from IFSC when blank')" />
                    <x-text-field name="account_number" :label="__('Account number')" :value="$activeBank?->account_number" required />
                    <x-text-field name="ifsc" :label="__('IFSC')" :value="$activeBank?->ifsc" :placeholder="__('Optional')" />
                    <x-text-field name="effective_from" :label="__('Effective from')" type="date" :value="optional($activeBank?->effective_from)->toDateString() ?: now()->toDateString()" required />
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                    <button class="btn pr" type="submit">{{ $activeBank ? __('Save changes') : __('Save account') }}</button>
                </div>
            </form>
        </div>
    </div>
    @endif

    @if($canExits ?? false)
    <div class="modal fade" id="exitModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog">
            <form class="modal-content" method="post" action="{{ route('employees.exit.store', $employee) }}">
                @csrf
                <div class="modal-header">
                    <h5 class="modal-title">{{ $employee->latestExit ? __('Edit exit') : __('Record exit') }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                </div>
                <div class="modal-body">
                    <p class="ef-hint">{{ __('Salary settlement is calculated in payroll, not on this screen.') }}</p>
                    <x-text-field name="resignation_date" :label="__('Resignation date')" type="date" :value="optional($employee->latestExit?->resignation_date)->toDateString()" required />
                    <x-text-field name="last_working_date" :label="__('Last working date')" type="date" :value="optional($employee->latestExit?->last_working_date)->toDateString()" required />
                    <x-text-field name="reason" :label="__('Reason')" :value="$employee->latestExit?->reason" required />
                    <x-select-field name="employment_status_id" :label="__('Exit status')" required>
                        <option value="">{{ __('Select') }}</option>
                        @foreach($exitStatuses as $exitStatus)
                            <option value="{{ $exitStatus->id }}" @selected(old('employment_status_id', $employee->latestExit?->employment_status_id) == $exitStatus->id)>{{ $exitStatus->name }}</option>
                        @endforeach
                    </x-select-field>
                    <x-select-field name="fnf_status" :label="__('Full and final status')" required>
                        @foreach(['not_started' => __('Not started'), 'pending' => __('Pending'), 'completed' => __('Completed')] as $value => $label)
                            <option value="{{ $value }}" @selected(old('fnf_status', $employee->latestExit?->fnf_status ?? 'not_started') === $value)>{{ $label }}</option>
                        @endforeach
                    </x-select-field>
                    <x-text-field name="notes" :label="__('Notes')" type="textarea" :value="$employee->latestExit?->notes" />
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                    <button class="btn pr" type="submit">{{ __('Save exit') }}</button>
                </div>
            </form>
        </div>
    </div>
    @endif
@endsection

@push('scripts')
<script>
(function ($) {
    const studio = document.getElementById('employeeProfileStudio');
    if (studio) {
        const order = Array.from(studio.querySelectorAll('[data-ef-tab]')).map((b) => b.dataset.efTab);
        const panes = {};
        studio.querySelectorAll('[data-ef-pane]').forEach((pane) => {
            panes[pane.dataset.efPane] = pane;
        });
        const viewAllBtn = document.getElementById('edViewAllBtn');
        let showingAll = false;

        function tabFor(key) {
            return studio.querySelector('[data-ef-tab="' + key + '"]');
        }

        function remember(key) {
            if (window.history && window.history.replaceState) {
                const nextHash = key === 'identity' ? '' : '#' + key;
                window.history.replaceState(null, '', window.location.pathname + window.location.search + nextHash);
            }
        }

        function showPane(key, options) {
            if (!panes[key]) return;
            const opts = options || {};
            showingAll = false;
            studio.dataset.efActive = key;
            if (viewAllBtn) {
                viewAllBtn.classList.remove('on');
                viewAllBtn.setAttribute('aria-pressed', 'false');
                viewAllBtn.textContent = @json(__('View all'));
            }

            order.forEach((name) => {
                const on = name === key;
                if (panes[name]) panes[name].classList.toggle('is-on', on);
                const tab = tabFor(name);
                if (tab) {
                    tab.classList.toggle('is-on', on);
                    tab.setAttribute('aria-selected', on ? 'true' : 'false');
                    tab.tabIndex = on ? 0 : -1;
                }
            });

            const index = order.indexOf(key);
            const idxEl = studio.querySelector('[data-ef-index]');
            const prevEl = studio.querySelector('[data-ef-step="-1"]');
            const nextEl = studio.querySelector('[data-ef-step="1"]');
            if (idxEl) idxEl.textContent = index + 1;
            if (prevEl) prevEl.disabled = index <= 0;
            if (nextEl) nextEl.disabled = index >= order.length - 1;

            const activeTab = tabFor(key);
            const strip = activeTab && activeTab.parentElement;
            if (strip && strip.scrollWidth > strip.clientWidth + 2) {
                strip.scrollTo({ left: activeTab.offsetLeft - strip.offsetLeft - 12, behavior: opts.quiet ? 'auto' : 'smooth' });
            }
            if (opts.focus && activeTab) activeTab.focus({ preventScroll: true });
            if (!opts.quiet) {
                remember(key);
                const stage = studio.querySelector('.ef-stage');
                const stripH = strip && getComputedStyle(strip).position === 'sticky' ? strip.offsetHeight + 12 : 0;
                const limit = topBarSpace() + stripH;
                const top = stage ? stage.getBoundingClientRect().top : 0;
                if (stage && top < limit - 4) {
                    window.scrollTo({ top: Math.max(0, window.scrollY + top - limit), behavior: 'smooth' });
                }
            }
        }

        function toggleAll() {
            showingAll = !showingAll;
            if (!showingAll) {
                showPane(studio.dataset.efActive || 'identity');
                return;
            }
            order.forEach((name) => {
                if (panes[name]) panes[name].classList.add('is-on');
                const tab = tabFor(name);
                if (tab) tab.classList.remove('is-on');
            });
            if (viewAllBtn) {
                viewAllBtn.classList.add('on');
                viewAllBtn.setAttribute('aria-pressed', 'true');
                viewAllBtn.textContent = @json(__('Single view'));
            }
        }

        function fromHash() {
            const hash = window.location.hash.replace('#', '').toLowerCase();
            if (hash === 'exit') return 'history';
            if (hash === 'hoursandpaysection' || hash === 'hours' || hash === 'salary' || hash === 'rent') return 'hours_pay';
            return panes[hash] ? hash : null;
        }

        function pickHpSub(name) {
            const wrap = panes.hours_pay;
            if (!wrap) return;
            wrap.dataset.hp = name || 'all';
            wrap.querySelectorAll('[data-hp-tab]').forEach((b) => {
                const on = b.dataset.hpTab === wrap.dataset.hp;
                b.classList.toggle('is-on', on);
                b.setAttribute('aria-selected', on ? 'true' : 'false');
            });
        }

        function topBarSpace() {
            const bar = document.querySelector('.tb');
            const style = bar && getComputedStyle(bar);
            const stuck = style && (style.position === 'sticky' || style.position === 'fixed');
            const space = (stuck ? (parseFloat(style.top) || 0) + bar.offsetHeight : 0) + 12;
            studio.style.setProperty('--ef-top', space + 'px');
            return space;
        }

        topBarSpace();
        window.addEventListener('resize', topBarSpace);

        showPane(fromHash() || 'identity', { quiet: true });
        window.addEventListener('hashchange', () => {
            const key = fromHash();
            if (key) showPane(key, { quiet: true });
        });

        studio.addEventListener('click', (event) => {
            const tab = event.target.closest('[data-ef-tab]');
            if (tab) showPane(tab.dataset.efTab);
            const step = event.target.closest('[data-ef-step]');
            if (step) {
                const nextKey = order[order.indexOf(studio.dataset.efActive) + Number(step.dataset.efStep)];
                if (nextKey) showPane(nextKey);
            }
            const sub = event.target.closest('[data-hp-tab]');
            if (sub) {
                pickHpSub(sub.dataset.hpTab);
            }
        });

        if (viewAllBtn) {
            viewAllBtn.addEventListener('click', toggleAll);
        }

        const tabStrip = studio.querySelector('.ef-tabs');
        if (tabStrip) {
            tabStrip.addEventListener('keydown', (event) => {
                const index = order.indexOf(studio.dataset.efActive);
                const moves = { ArrowDown: index + 1, ArrowRight: index + 1, ArrowUp: index - 1, ArrowLeft: index - 1, Home: 0, End: order.length - 1 };
                if (!(event.key in moves)) return;
                event.preventDefault();
                showPane(order[(moves[event.key] + order.length) % order.length], { focus: true });
            });
        }

        $(document).on('click', '#employeeProfileStudio [data-photo]', function (event) {
            event.preventDefault();
            const src = this.getAttribute('data-photo');
            if (!src) return;
            $('#attViewImg').attr('src', src);
            $('#attView').removeAttr('hidden');
        });
        $('#attView').on('click', function (event) {
            if (event.target === this || event.target.closest('[data-close]')) {
                this.hidden = true;
                $('#attViewImg').attr('src', '');
            }
        });

        const attToggle = document.getElementById('edAttToggleBtn');
        const attWrap = document.getElementById('edAttListWrap');
        if (attToggle && attWrap) {
            attToggle.addEventListener('click', function () {
                const open = attWrap.hidden;
                attWrap.hidden = !open;
                attToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
                const label = attToggle.querySelector('span');
                if (label) {
                    label.textContent = open
                        ? (attToggle.getAttribute('data-label-hide') || 'Hide')
                        : (attToggle.getAttribute('data-label-view') || 'View');
                }
            });
        }
    }

    const viewModal = document.getElementById('docViewModal');
    if (viewModal) {
        const title = document.getElementById('docViewTitle');
        const name = document.getElementById('docViewName');
        const image = document.getElementById('docViewImage');
        const frame = document.getElementById('docViewFrame');
        const fileBox = document.getElementById('docViewFile');
        const download = document.getElementById('docViewDownload');

        viewModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            if (!btn) return;
            const kind = btn.getAttribute('data-kind');
            const src = btn.getAttribute('data-src');
            title.textContent = btn.getAttribute('data-title') || @json(__('Document'));
            name.textContent = btn.getAttribute('data-name') || '';
            download.href = btn.getAttribute('data-download') || '#';

            image.hidden = true;
            frame.hidden = true;
            fileBox.hidden = true;
            image.removeAttribute('src');
            frame.removeAttribute('src');

            if (kind === 'image') {
                image.src = src;
                image.alt = title.textContent;
                image.hidden = false;
            } else if (kind === 'pdf') {
                frame.src = src;
                frame.hidden = false;
            } else {
                fileBox.hidden = false;
            }
        });

        viewModal.addEventListener('hidden.bs.modal', function () {
            image.removeAttribute('src');
            frame.removeAttribute('src');
        });
    }

    const bankModal = document.getElementById('bankViewModal');
    if (bankModal) {
        const copyBtn = bankModal.querySelector('[data-copy]');
        bankModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            if (!btn) return;
            document.getElementById('bankViewTitle').textContent = btn.getAttribute('data-bank') || @json(__('Bank account'));
            document.getElementById('bankViewStatus').textContent = btn.getAttribute('data-status') || '';
            document.getElementById('bankViewBeneficiary').textContent = btn.getAttribute('data-beneficiary') || '—';
            document.getElementById('bankViewBank').textContent = btn.getAttribute('data-bank') || '—';
            document.getElementById('bankViewAccount').textContent = btn.getAttribute('data-account') || btn.getAttribute('data-masked') || '—';
            document.getElementById('bankViewIfsc').textContent = btn.getAttribute('data-ifsc') || '—';
            document.getElementById('bankViewBranch').textContent = btn.getAttribute('data-branch') || '—';
            document.getElementById('bankViewFrom').textContent = btn.getAttribute('data-from') || '—';
            if (copyBtn) copyBtn.setAttribute('data-copy', btn.getAttribute('data-copy') || '');
        });
    }

    const syncButton = document.getElementById('syncBiometrics');
    if (syncButton) {
        syncButton.addEventListener('click', function () {
            const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const label = syncButton.textContent;
            syncButton.disabled = true;
            syncButton.textContent = 'Syncing...';
            $.ajax({
                url: syncButton.getAttribute('data-url'),
                method: 'POST',
                timeout: 120000,
                data: { _token: token },
                headers: { 'X-Requested-With': 'XMLHttpRequest' },
            }).done(function (res) {
                if (window.toast) window.toast((res && res.message) || 'Face and fingerprint synced.', 'ok');
                const parityBox = document.getElementById('syncBiometricsParity');
                const p = res && res.parity;
                if (parityBox && p && p.status && p.status !== 'unavailable') {
                    const inF = p.in ? p.in.face : 0;
                    const inP = p.in ? p.in.finger : 0;
                    const outF = p.out ? p.out.face : 0;
                    const outP = p.out ? p.out.finger : 0;
                    const cls = p.status === 'synced' ? 'ok' : (p.status === 'mismatch' ? 'er' : 'mu');
                    const txt = p.status === 'synced'
                        ? 'IN = OUT · ' + inF + 'F ' + inP + 'P'
                        : (p.status === 'mismatch'
                            ? 'IN ' + inF + 'F ' + inP + 'P ≠ OUT ' + outF + 'F ' + outP + 'P'
                            : 'IN 0F 0P · OUT 0F 0P');
                    parityBox.innerHTML = '<div class="ac-parity"><span class="el-pill ' + cls + '"><span class="el-dot"></span>' + txt + '</span></div>';
                }
            }).fail(function (xhr) {
                const message = xhr.responseJSON && xhr.responseJSON.message;
                if (window.toast) window.toast(message || 'The face and fingerprint could not be synced.', 'er');
            }).always(function () {
                syncButton.disabled = false;
                syncButton.textContent = label;
            });
        });
    }
})(jQuery);
</script>
@if(! empty($hoursPayDetail))
    @include('operations.hours-pay._detail-script')
@endif
@endpush
