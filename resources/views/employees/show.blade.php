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
    @endphp

    <div class="ph">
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
                <a class="btn pr" href="{{ route('attendance.show', ['employee' => $employee, 'date' => now()->toDateString()]) }}">{{ __('Attendance') }}</a>
            @endif
            @if($canEditOwnProfile && ! $canEdit)
                <a class="btn" href="{{ route('profile.edit') }}"><x-i name="pen" :size="14" />{{ __('My Profile') }}</a>
            @endif
            @if($canBiometrics ?? false)
                <button class="btn" type="button" id="syncBiometrics" data-url="{{ route('employees.biometrics.sync', $employee) }}">{{ __('Sync face & finger') }}</button>
            @endif
            @if($canEdit)
                <a class="btn" href="{{ route('employees.edit', $employee) }}"><x-i name="pen" :size="14" />{{ __('Edit') }}</a>
            @endif
        </div>
    </div>

    <div class="ed">
        @if(session('login'))
            <section class="card ed-login-flash">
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

        <section class="card ed-hero">
            <div class="ed-hero-main">
                <x-employee-avatar :employee="$employee" :size="72" class="ed-av" />
                <div class="ed-hero-copy">
                    <div class="ed-hero-top">
                        <span class="el-id">{{ $employee->employee_code }}</span>
                        <span class="b {{ $badge }}">{{ $status }}</span>
                        @if($employee->is_blocked)
                            <span class="b er">Blocked</span>
                        @endif
                    </div>
                    <h2>{{ $employee->full_name }}</h2>
                    <p>{{ $employee->department?->name ?? 'No department' }}@if($category) · {{ $category }}@endif</p>
                    <div class="ed-chips">
                        <span>{{ $employee->department?->name ?? 'No department' }}</span>
                        @php $shiftToday = app(\App\Services\Operations\ShiftSchedule::class)->kindOn($employee, now()); @endphp
                        <span class="et-badge {{ $shiftToday === 'night' ? 'is-night' : 'is-day' }}">{{ $shiftToday === 'night' ? 'Night' : 'Day' }}</span>
                    </div>
                </div>
            </div>
            <div class="ed-login-box">
                @include('partials.copy-field', ['label' => 'Employee ID', 'value' => $employee->employee_code])
                @include('partials.copy-field', ['label' => 'Password', 'value' => $employee->generated_password])
                @if($employee->generated_password)
                    @include('partials.copy-btn', [
                        'value' => $employee->loginCopyText(),
                        'text' => 'Copy login',
                        'aria' => 'Copy login',
                    ])
                @endif
            </div>
            <div class="ed-hero-meta">
                <div>
                    <small>Email</small>
                    <b>{{ $employee->email ?? '—' }}</b>
                </div>
                <div>
                    <small>Phone</small>
                    <b>{{ $employee->phone ?? '—' }}</b>
                </div>
                <div>
                    <small>Joined</small>
                    <b>{{ $employee->joining_date?->format('d M Y') ?? '—' }}</b>
                </div>
                <div>
                    <small>Salary type</small>
                    <b>{{ $employee->salaryTypeLabel() }}</b>
                </div>
                @php $shownManager = $employee->manager?->is_blocked && ! app(\App\Services\AccessScope::class)->seesBlocked(auth()->user()) ? null : $employee->manager; @endphp
                <div>
                    <small>Parent</small>
                    <b>{{ $shownManager?->full_name ?? '—' }}</b>
                </div>
            </div>
        </section>

        <div class="ed-grid">
            <div class="ed-main">
                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Identity') }}</h3>
                            <p>Name and how they appear on the roster</p>
                        </div>
                    </header>
                    <div class="cb">
                        <div class="ed-kv">
                            <div><span>First name</span><b>{{ $employee->first_name }}</b></div>
                            <div><span>Middle name</span><b>{{ $employee->middle_name ?: '—' }}</b></div>
                            <div><span>Last name</span><b>{{ $employee->last_name }}</b></div>
                            <div><span>Gender</span><b>{{ $employee->gender ? ucfirst($employee->gender) : '—' }}</b></div>
                            <div><span>Date of birth</span><b>{{ $employee->date_of_birth?->format('d M Y') ?? '—' }}</b></div>
                        </div>
                    </div>
                </section>

                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Contact') }}</h3>
                            <p>How you reach them at work</p>
                        </div>
                    </header>
                    <div class="cb">
                        <div class="ed-kv">
                            <div><span>Email</span><b>{{ $employee->email ?? '—' }}</b></div>
                            <div><span>Phone</span><b>{{ $employee->phone ?? '—' }}</b></div>
                            <div><span>Alternate phone</span><b>{{ $employee->alternate_phone ?? '—' }}</b></div>
                        </div>
                    </div>
                </section>

                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Address') }}</h3>
                            <p>Where they live</p>
                        </div>
                    </header>
                    <div class="cb">
                        <div class="ed-kv">
                            <div><span>Address</span><b>{{ $employee->address ?: '—' }}</b></div>
                            <div><span>City</span><b>{{ $employee->city ?: '—' }}</b></div>
                            <div><span>State</span><b>{{ $employee->state ?: '—' }}</b></div>
                            <div><span>Postal code</span><b>{{ $employee->postal_code ?: '—' }}</b></div>
                        </div>
                    </div>
                </section>

                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Placement') }}</h3>
                            <p>Where they sit in the organisation</p>
                        </div>
                    </header>
                    <div class="cb">
                        <div class="ed-kv">
                            <div><span>Department</span><b>{{ $employee->department?->name ?? '—' }}</b></div>
                            <div><span>Category</span><b>{{ $category ?? '—' }}</b></div>
                            <div><span>Category</span><b>{{ $category ?: '—' }}</b></div>
                            <div><span>Status</span><b>{{ $status }}</b></div>
                            <div><span>Role</span><b>{{ $employee->role?->name ?? '—' }}</b></div>
                            <div><span>Parent</span><b>{{ $shownManager?->full_name ?? 'No parent' }}@if($shownManager) <small class="ed-muted">· {{ $shownManager->employee_code }}@if($shownManager->role) · {{ $shownManager->role->name }}@elseif($shownManager->department) · {{ $shownManager->department->name }}@endif</small>@endif</b></div>
                        </div>
                    </div>
                </section>

                {{-- Working times and Day and night stay on Hours & pay. Not on this page.
                @include('employees._times', [
                    'employee' => $employee,
                    'times' => $times,
                    'canEditTimes' => $canEdit,
                    'standalone' => true,
                ])

                @include('employees._shift_month', ['employee' => $employee])
                --}}

                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Employment terms') }}</h3>
                            <p>Joining, probation, notice, and how pay is counted</p>
                        </div>
                    </header>
                    <div class="cb">
                        <div class="ed-kv">
                            <div><span>Joining date</span><b>{{ $employee->joining_date?->format('d M Y') ?? '—' }}</b></div>
                            <div><span>Confirmation date</span><b>{{ $employee->confirmation_date?->format('d M Y') ?? '—' }}</b></div>
                            <div><span>Probation</span><b>{{ $employee->probation_days !== null ? $employee->probation_days.' days' : '—' }}</b></div>
                            <div><span>Notice period</span><b>{{ $employee->notice_period_days !== null ? $employee->notice_period_days.' days' : '—' }}</b></div>
                            <div><span>Salary type</span><b>{{ $employee->salaryTypeLabel() }}</b></div>
                        </div>
                        @if($employee->isPieceSalary())
                            <p class="ef-hint mt-2 mb-0">Piece based — attendance only. This person is not included on salary sheets.</p>
                        @endif
                    </div>
                </section>

                @if($customFields->isNotEmpty())
                    <section class="card ef-sec">
                        <header>
                            <div>
                                <h3>{{ __('Custom fields') }}</h3>
                                <p>Extra details for this company</p>
                            </div>
                        </header>
                        <div class="cb">
                            <div class="ed-kv">
                                @foreach($customFields as $field)
                                    @php $current = optional($employee->customValues->firstWhere('employee_custom_field_id', $field->id))->value; @endphp
                                    <div><span>{{ $field->name }}</span><b>{{ $current ?: '—' }}</b></div>
                                @endforeach
                            </div>
                        </div>
                    </section>
                @endif

                @if($attendanceRows !== null)
                    <section class="card ef-sec" id="attendance">
                        <header>
                            <div>
                                <h3>{{ __('Attendance') }}</h3>
                                <p>Today first, then earlier days</p>
                            </div>
                            <a class="btn sm" href="{{ route('attendance.show', $employee) }}">Open register</a>
                        </header>
                        <div class="cb">
                            <div class="ed-att">
                                @foreach($attendanceRows as $row)
                                    @php
                                        $day = $row['day'];
                                        $worked = $day?->minutes_worked;
                                        $workedLabel = $worked === null || $worked === '' ? '—' : ((int) intdiv((int) $worked, 60) > 0 ? sprintf('%dh %02dm', intdiv((int) $worked, 60), ((int) $worked) % 60) : sprintf('%dm', (int) $worked));
                                        $when = \Carbon\Carbon::parse($row['date']);
                                    @endphp
                                    <a class="ed-att-row" href="{{ route('attendance.show', ['employee' => $employee, 'date' => $when->toDateString()]) }}">
                                        <b>{{ $when->isToday() ? 'Today' : $when->format('D, d M Y') }}</b>
                                        <span>{{ \App\Support\Clock::time($day?->punch_in) }} – {{ \App\Support\Clock::time($day?->punch_out) }}</span>
                                        <span>{{ $workedLabel }}</span>
                                        <span class="b">{{ $day ? str_replace('_', ' ', (string) $day->status) : 'Not calculated' }}</span>
                                    </a>
                                @endforeach
                            </div>
                        </div>
                    </section>
                @endif

                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Movement history') }}</h3>
                            <p>Transfers and status changes</p>
                        </div>
                    </header>
                    <div class="cb">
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
                                <p class="ed-empty">No transfers or status changes recorded.</p>
                            @endforelse
                        </div>
                    </div>
                </section>

                @if(!empty($advanceHistory))
                    @include('employees._advances', ['advanceHistory' => $advanceHistory])
                @endif
            </div>

            <aside class="ed-side">
                @if($hasDocumentSection)
                <section class="card ef-sec" id="documents">
                    <header>
                        <div>
                            <h3>{{ __('Documents') }}</h3>
                            <p>{{ ($canDeleteDocuments ?? false) ? __('Files linked to this person') : __('View-only documents (no inline edit)') }}</p>
                        </div>
                        @if($canAddDocuments ?? false)
                            <button class="btn sm" type="button" data-bs-toggle="modal" data-bs-target="#docUploadModal"><x-i name="plus" :size="14" />{{ __('Add') }}</button>
                        @endif
                    </header>
                    <div class="cb">
                        <div class="ed-docs">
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
                <section class="card ef-sec" id="bank">
                    <header>
                        <div>
                            <h3>{{ __('Bank accounts') }}</h3>
                            <p>{{ __('Used when a salary payment file is prepared') }}</p>
                        </div>
                        @if($activeBank && ($canEditBank ?? false))
                            <button class="ib" type="button" title="{{ __('Edit') }}" aria-label="{{ __('Edit') }}" data-bs-toggle="modal" data-bs-target="#bankModal"><x-i name="pen" :size="15" /></button>
                        @elseif(! $activeBank && (($canAddBank ?? false) || ($canEditBank ?? false)))
                            <button class="btn sm" type="button" data-bs-toggle="modal" data-bs-target="#bankModal"><x-i name="plus" :size="14" />{{ __('Add') }}</button>
                        @endif
                    </header>
                    <div class="cb">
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
                                    <small>@if(filled($account->ifsc)){{ $account->ifsc }} · @endif from {{ $account->effective_from->format('d M Y') }}</small>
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

                @if($canExits ?? false)
                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Exit') }}</h3>
                            <p>{{ __('Resignation and final working dates') }}</p>
                        </div>
                        @if($employee->latestExit)
                            <button class="ib" type="button" title="{{ __('Edit') }}" aria-label="{{ __('Edit') }}" data-bs-toggle="modal" data-bs-target="#exitModal"><x-i name="pen" :size="15" /></button>
                        @else
                            <button class="btn sm" type="button" data-bs-toggle="modal" data-bs-target="#exitModal"><x-i name="plus" :size="14" />{{ __('Add') }}</button>
                        @endif
                    </header>
                    <div class="cb">
                        @if($employee->latestExit)
                            <div class="ed-kv ed-kv-1">
                                <div><span>{{ __('Resignation') }}</span><b>{{ $employee->latestExit->resignation_date?->format('d M Y') ?? '—' }}</b></div>
                                <div><span>{{ __('Last working day') }}</span><b>{{ $employee->latestExit->last_working_date?->format('d M Y') ?? '—' }}</b></div>
                                <div><span>{{ __('Reason') }}</span><b>{{ $employee->latestExit->reason ?: '—' }}</b></div>
                                <div><span>{{ __('Status') }}</span><b>{{ $employee->latestExit->employmentStatus?->name ?? '—' }}</b></div>
                                <div><span>{{ __('FnF') }}</span><b>{{ str_replace('_', ' ', ucfirst($employee->latestExit->fnf_status ?? '—')) }}</b></div>
                                @if($employee->latestExit->notes)
                                    <div><span>{{ __('Notes') }}</span><b>{{ $employee->latestExit->notes }}</b></div>
                                @endif
                            </div>
                        @else
                            <p class="ed-empty">{{ __('No exit recorded. Use Add to capture resignation details.') }}</p>
                        @endif
                    </div>
                </section>
                @endif
            </aside>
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
                    <x-text-field name="ifsc" :label="__('IFSC')" :value="$activeBank?->ifsc" required data-ifsc-kotak-optional :placeholder="__('Optional for Kotak')" />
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
    function paintSunday(root) {
        if (!root) return;
        var box = root.querySelector('[data-sunday]');
        if (!box) return;
        var on = box.checked;
        root.querySelectorAll('[data-sunday-times]').forEach(function (el) { el.hidden = !on; });
        root.querySelectorAll('[data-sunday-off]').forEach(function (el) { el.hidden = on; });
        root.querySelectorAll('[data-sunday-times] input[name]').forEach(function (input) {
            window.HRMS.setTimeFieldState(input, {
                disabled: false,
                required: on && input.name.indexOf('break') === -1,
            });
        });
        var label = root.querySelector('.et-switch-txt');
        if (label) label.textContent = on ? 'On' : 'Off';
    }
    paintSunday(document.getElementById('empTimes'));
    function applyKind(root) {
        if (!root) return;
        var picked = root.querySelector('[data-kind]:checked');
        var hold = root.querySelector('[data-kind-clocks]');
        if (!picked || !hold) return;
        var night = picked.value === 'night';
        function set(name, value) {
            var input = root.querySelector('[name="' + name + '"]');
            if (input) window.HRMS.setTimeFieldValue(input, value);
        }
        set('weekday_start', night ? hold.dataset.nightStart : hold.dataset.dayStart);
        set('weekday_end', night ? hold.dataset.nightEnd : hold.dataset.dayEnd);
        set('sunday_start', night ? hold.dataset.nightSundayStart : hold.dataset.daySundayStart);
        set('sunday_end', night ? hold.dataset.nightSundayEnd : hold.dataset.daySundayEnd);
        set('weekday_break_start', night ? hold.dataset.nightBreakStart : hold.dataset.dayBreakStart);
        set('weekday_break_end', night ? hold.dataset.nightBreakEnd : hold.dataset.dayBreakEnd);
        set('sunday_break_start', night ? hold.dataset.nightSundayBreakStart : hold.dataset.daySundayBreakStart);
        set('sunday_break_end', night ? hold.dataset.nightSundayBreakEnd : hold.dataset.daySundayBreakEnd);
        var badge = root.querySelector('[data-kind-badge]');
        if (badge) {
            badge.textContent = night ? 'Night' : 'Day';
            badge.classList.toggle('is-night', night);
            badge.classList.toggle('is-day', !night);
        }
        var title = root.querySelector('[data-sunday-title]');
        if (title) title.textContent = night ? 'Sunday night' : 'Sunday';
        paintSunday(root);
    }
    document.addEventListener('change', function (event) {
        var root = event.target.closest('#empTimes');
        if (!root) return;
        if (event.target.matches('[data-sunday]')) paintSunday(root);
        if (event.target.matches('[data-kind]')) applyKind(root);
    });
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || form.id !== 'empTimesForm') return;
        event.preventDefault();
        var button = form.querySelector('button');
        button.disabled = true;
        $.ajax({
            url: form.action,
            method: 'POST',
            data: $(form).serialize(),
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
        }).done(function (body) {
            var card = document.getElementById('empTimes');
            if (card) card.outerHTML = body.html;
            var nextCard = document.getElementById('empTimes');
            if (window.HRMS && typeof window.HRMS.initTimePickers === 'function') {
                window.HRMS.initTimePickers(nextCard);
            }
            paintSunday(nextCard);
            applyKind(nextCard);
            window.toast(body.message);
        }).fail(function (xhr) {
            var errors = xhr.responseJSON && xhr.responseJSON.errors;
            var message = errors ? Object.values(errors)[0][0] : 'Could not save these times';
            window.toast(message, 'er');
        }).always(function () { button.disabled = false; });
    });
})(jQuery);
</script>

<script>
(function () {
    const viewModal = document.getElementById('docViewModal');
    if (!viewModal) return;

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
})();

(function () {
    const modal = document.getElementById('bankViewModal');
    if (!modal) return;
    const copyBtn = modal.querySelector('[data-copy]');
    modal.addEventListener('show.bs.modal', function (event) {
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
})();

(function ($) {
    const syncButton = document.getElementById('syncBiometrics');
    if (!syncButton) return;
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
})(jQuery);
</script>
@endpush
