@extends('layouts.app')
@section('title', __('Profile'))
@section('content')
    @php
        $bits = preg_split('/\s+/', trim($employee?->full_name ?: $account->name)) ?: [];
        $initials = strtoupper(collect($bits)->map(fn ($part) => mb_substr($part, 0, 1))->take(2)->join(''));
        $showBankForm = $employee && (($activeBank && $canEditBank) || (! $activeBank && ($canAddBank || $canEditBank)));
        $hasBankSection = $employee && ($canViewBank || $canAddBank || $canEditBank);
        $hasDocSection = $employee && ($canViewDocuments || $canAddDocuments);
    @endphp

    <div class="pf-page">
        @include('operations.errors')

        <section class="card pf-hero">
            <div class="pf-hero-top">
                <x-back :href="route('more')" :label="__('Back')" />
                <div class="pf-av-wrap">
                    @if($employee)
                        <x-employee-avatar :employee="$employee" :size="72" class="pf-av" />
                    @else
                        <span class="av pf-av">{{ $initials }}</span>
                    @endif
                    <span class="visually-hidden" title="{{ __('Profile photo is locked') }}">
                        <x-i name="lock" :size="11" /> {{ __('Photo locked') }}
                    </span>
                </div>
                <div class="pf-hero-meta">
                    <div class="pf-badges">
                        @if($employee?->employee_code)
                            <span class="el-id">{{ $employee->employee_code }}</span>
                        @endif
                        <span class="b ok">{{ $roleLabel }}</span>
                        @if($employee?->employmentStatus)
                            <span class="b {{ $employee->employmentStatus->is_exit ? 'er' : 'wn' }}">{{ $employee->employmentStatus->name }}</span>
                        @endif
                    </div>
                    <h2>{{ $employee?->full_name ?: $account->name }}</h2>
                    <p>
                        @if($employee)
                            {{ collect([$employee->employeeType?->name, $employee->manager ? __('Parent').' · '.$employee->manager->full_name : null])->filter()->join(' · ') }}
                        @else
                            {{ $account->email }}
                        @endif
                    </p>
                </div>
                @if($employee && $account->hasPermission('employees.view'))
                    <a class="ib pf-sheet-link" href="{{ route('employees.show', $employee) }}" title="{{ __('Full employee sheet') }}" aria-label="{{ __('Full employee sheet') }}"><x-i name="file" :size="16" /></a>
                @endif
            </div>

            @if($employee)
                <div class="pf-facts">
                    <div><span>{{ __('Department') }}</span><b>{{ $employee->department?->name ?: '—' }}</b></div>
                    <div><span>{{ __('Role') }}</span><b>{{ $employee->role?->name ?: $roleLabel }}</b></div>
                    <div><span>{{ __('Date of birth') }}</span><b>{{ $employee->date_of_birth?->format('d M Y') ?: '—' }}</b></div>
                    <div><span>{{ __('Joining date') }}</span><b>{{ $employee->joining_date?->format('d M Y') ?: '—' }}</b></div>
                </div>
            @endif
        </section>

        <div class="pf-grid {{ ! $employee ? 'pf-single' : '' }}">
            <div class="pf-main">
                <section class="card pf-section">
                    <header>
                        <h3>{{ __('Contact details') }}</h3>
                        @if($canEditProfile)
                            <button class="btn sm" type="button" data-bs-toggle="modal" data-bs-target="#pfContact"><x-i name="pen" :size="14" /> {{ __('Edit') }}</button>
                        @else
                            <span class="b">{{ __('View only') }}</span>
                        @endif
                    </header>
                    <div class="cb pf-facts">
                        <div class="pf-wide"><span>{{ __('Email') }}</span><b>{{ $employee?->email ?: $account->email }}</b></div>
                        @if($employee)
                            <div><span>{{ __('Phone') }}</span><b>{{ $employee->phone ?: '—' }}</b></div>
                            <div><span>{{ __('Alternate phone') }}</span><b>{{ $employee->alternate_phone ?: '—' }}</b></div>
                            <div class="pf-wide"><span>{{ __('Address') }}</span><b>{{ $employee->address ?: '—' }}</b></div>
                            <div><span>{{ __('City') }}</span><b>{{ $employee->city ?: '—' }}</b></div>
                            <div><span>{{ __('State') }}</span><b>{{ $employee->state ?: '—' }}</b></div>
                            <div><span>{{ __('Postal code') }}</span><b>{{ $employee->postal_code ?: '—' }}</b></div>
                        @endif
                    </div>
                </section>

                @if($employee)
                    <section class="card pf-section">
                        <header><h3>{{ __('Salary & rent') }}</h3><span class="b">{{ $employee->salaryTypeLabel() }}</span></header>
                        <div class="cb pf-facts pf-pay">
                            <div>
                                <span>{{ __('Monthly salary') }}</span>
                                @if($salary = $employee->currentSalary)
                                    <b>₹{{ number_format((float) $salary->gross_monthly, 2) }}</b>
                                    <small>{{ __('From') }} {{ $salary->effective_from->format('d M Y') }}</small>
                                @else
                                    <b>{{ __('Not set') }}</b>
                                @endif
                            </div>
                            <div>
                                <span>{{ __('Monthly rent') }}</span>
                                @if($rent = $employee->currentRent)
                                    <b>₹{{ number_format((float) $rent->monthly_amount, 2) }}</b>
                                    <small>{{ __('From') }} {{ $rent->effective_from?->format('d M Y') ?: $rent->monthLabel() }}</small>
                                @else
                                    <b>{{ __('Not set') }}</b>
                                @endif
                            </div>
                        </div>
                    </section>

                    <section class="card pf-section">
                        <header><h3>{{ __('Login details') }}</h3><span class="b">{{ __('Managed by HR') }}</span></header>
                        <div class="cb pf-facts">
                            <div><span>{{ __('Employee ID') }}</span><b>{{ $employee->employee_code }}</b></div>
                            <div>
                                <span>{{ __('Password') }}</span>
                                <div class="pf-secret">
                                    <b id="pfPassword">{{ $employee->getRawOriginal('generated_password') ? '••••••••' : __('Not available') }}</b>
                                    @if($employee->getRawOriginal('generated_password') && $account->hasAnyPermission(['profile.view', 'profile.edit']))
                                        <button class="ib" type="button" id="pfReveal" aria-label="{{ __('Show password') }}" aria-pressed="false"><x-i name="eye" :size="15" /></button>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </section>
                @endif
            </div>

            @if($employee)
                <aside class="pf-side">
                    @include('account._schedule')
                    @if($hasBankSection)
                        <section class="card ef-sec" id="pfBank">
                            <header>
                                <div>
                                    <h3>{{ __('Bank details') }}</h3>
                                    <p>{{ ($canAddBank || $canEditBank) ? __('Payout account for salary transfer') : __('View-only payout account') }}</p>
                                </div>
                                @if($showBankForm)
                                    <div class="pf-actions">
                                        @if($activeBank)
                                            <button class="btn sm" type="button" data-bs-toggle="modal" data-bs-target="#pfBankModal">{{ __('Edit') }}</button>
                                        @endif
                                        @if(! $activeBank || $canAddBank)
                                            <button class="btn sm pr" type="button" data-bs-toggle="modal" data-bs-target="#pfBankModal" data-new-bank>{{ __('Add') }}</button>
                                        @endif
                                    </div>
                                @endif
                            </header>
                            <div class="cb">
                                <div class="ed-stack">
                                    @forelse($employee->bankAccounts as $bankAccount)
                                        @php
                                            $bankName = \App\Support\BankName::orFromIfsc($bankAccount->bank_name, $bankAccount->ifsc);
                                            $acctNum = $canViewBank ? (string) $bankAccount->account_number : $bankAccount->masked_account;
                                            $copyBank = implode("\n", array_filter([
                                                __('Beneficiary').': '.($bankAccount->beneficiary_name ?: '—'),
                                                __('Bank').': '.$bankName,
                                                __('Account').': '.$acctNum,
                                                filled($bankAccount->ifsc) ? __('IFSC').': '.$bankAccount->ifsc : null,
                                                $bankAccount->branch_name ? __('Branch').': '.$bankAccount->branch_name : null,
                                            ]));
                                        @endphp
                                        <div class="ed-bank {{ $bankAccount->is_active ? 'on' : '' }}">
                                            <div class="ed-bank-top">
                                                <b>{{ $bankName !== '' ? $bankName : '—' }}</b>
                                                <span class="b {{ $bankAccount->is_active ? 'ok' : '' }}">{{ $bankAccount->is_active ? __('Active') : __('Historical') }}</span>
                                            </div>
                                            <span>{{ $bankAccount->masked_account }}</span>
                                            <small>@if(filled($bankAccount->ifsc)){{ $bankAccount->ifsc }} · @endif{{ $bankAccount->effective_from?->format('d M Y') }}</small>
                                            @if($bankAccount->beneficiary_name)
                                                <small>{{ __('Beneficiary') }}: {{ $bankAccount->beneficiary_name }}</small>
                                            @endif
                                            @if($canViewBank)
                                                <div class="el-ops ed-bank-ops">
                                                    @include('partials.copy-btn', [
                                                        'value' => $copyBank,
                                                        'aria' => __('Copy bank details'),
                                                        'class' => 'ib',
                                                    ])
                                                    <button
                                                        class="ib"
                                                        type="button"
                                                        title="{{ __('View') }}"
                                                        aria-label="{{ __('View') }}"
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#pfBankViewModal"
                                                        data-bank="{{ $bankName }}"
                                                        data-beneficiary="{{ $bankAccount->beneficiary_name }}"
                                                        data-account="{{ $acctNum }}"
                                                        data-ifsc="{{ $bankAccount->ifsc }}"
                                                        data-branch="{{ $bankAccount->branch_name }}"
                                                        data-from="{{ $bankAccount->effective_from?->format('d M Y') }}"
                                                        data-status="{{ $bankAccount->is_active ? __('Active') : __('Historical') }}"
                                                    ><x-i name="eye" :size="15" /></button>
                                                </div>
                                            @endif
                                        </div>
                                    @empty
                                        <p class="ed-empty">{{ __('No bank account recorded.') }}</p>
                                    @endforelse
                                </div>
                            </div>
                        </section>
                    @endif

                    @if($hasDocSection)
                        <section class="card ef-sec" id="pfDocuments">
                            <header>
                                <div>
                                    <h3>{{ __('Documents') }}</h3>
                                </div>
                                @if($canAddDocuments)
                                    <button class="btn sm pr" type="button" data-bs-toggle="modal" data-bs-target="#pfDocModal">
                                        <x-i name="plus" :size="14" /> {{ __('Add') }}
                                    </button>
                                @endif
                            </header>
                            <div class="cb">
                                <div class="ed-docs">
                                    @forelse($employee->documents as $doc)
                                        @php
                                            $mime = (string) ($doc->mime ?? '');
                                            $isImage = str_starts_with($mime, 'image/');
                                            $isPdf = $mime === 'application/pdf' || str_ends_with(strtolower((string) $doc->original_name), '.pdf');
                                        @endphp
                                        <article class="ed-doc">
                                            <div class="ed-doc-preview">
                                                @if($isImage)
                                                    <img src="{{ route('employees.documents.view', [$employee, $doc]) }}" alt="{{ $doc->title }}">
                                                @else
                                                    <div class="ed-doc-fallback">
                                                        <x-i name="file" :size="20" />
                                                        <span>{{ $isPdf ? 'PDF' : strtoupper(pathinfo((string) $doc->original_name, PATHINFO_EXTENSION) ?: 'FILE') }}</span>
                                                    </div>
                                                @endif
                                            </div>
                                            <div class="ed-doc-meta">
                                                <b>{{ $doc->title }}</b>
                                                <small>{{ $doc->original_name }}</small>
                                                <div class="el-ops">
                                                    @if($canViewDocuments)
                                                        <button
                                                            class="ib"
                                                            type="button"
                                                            title="{{ __('View') }}"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#pfDocViewModal"
                                                            data-title="{{ $doc->title }}"
                                                            data-src="{{ route('employees.documents.view', [$employee, $doc]) }}"
                                                            data-kind="{{ $isImage ? 'image' : ($isPdf ? 'pdf' : 'file') }}"
                                                            data-download="{{ route('employees.documents.download', [$employee, $doc]) }}"
                                                        ><x-i name="eye" :size="14" /></button>
                                                        <a class="ib" href="{{ route('employees.documents.download', [$employee, $doc]) }}" title="{{ __('Download') }}"><x-i name="dl" :size="14" /></a>
                                                    @endif
                                                    @if($canEditDocuments)
                                                        <button class="ib" type="button" data-bs-toggle="modal" data-bs-target="#pfDocModal"
                                                            data-update="{{ route('profile.documents.update', $doc) }}" data-title="{{ $doc->title }}"
                                                            aria-label="{{ __('Edit document') }}" title="{{ __('Edit document') }}"><x-i name="pen" :size="14" /></button>
                                                    @endif
                                                    @if($canDeleteDocuments)
                                                        <form method="post" action="{{ route('employees.documents.destroy', [$employee, $doc]) }}" data-confirm="{{ __('Delete this document?') }}">
                                                            @csrf @method('delete')
                                                            <button class="ib er" type="submit" title="{{ __('Delete') }}"><x-i name="trash" :size="14" /></button>
                                                        </form>
                                                    @endif
                                                </div>
                                            </div>
                                        </article>
                                    @empty
                                        <p class="ed-empty">{{ __('No documents uploaded yet.') }}</p>
                                    @endforelse
                                </div>
                            </div>
                        </section>
                    @endif
                </aside>
            @endif
        </div>
    </div>

    @if($canEditProfile)
        <div class="modal fade" id="pfContact" tabindex="-1" aria-label="{{ __('Edit contact details') }}">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">{{ __('Edit contact details') }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <form method="post" action="{{ route('profile.update') }}" class="pf-form">
                            @csrf
                            @method('put')
                            @if($employee)
                                <div class="g c2">
                                    <x-text-field name="email" :label="__('Email')" type="email" :value="old('email', $employee->email ?? $account->email)" />
                                    <x-text-field name="phone" :label="__('Phone')" :value="old('phone', $employee->phone ?? '')" />
                                    <x-text-field name="alternate_phone" :label="__('Alternate phone')" :value="old('alternate_phone', $employee->alternate_phone ?? '')" />
                                    <x-text-field name="postal_code" :label="__('Postal code')" :value="old('postal_code', $employee->postal_code ?? '')" />
                                </div>
                                <div class="mt-2">
                                    <x-text-field name="address" :label="__('Address')" :value="old('address', $employee->address ?? '')" />
                                </div>
                                <div class="g c2">
                                    <x-text-field name="city" :label="__('City')" :value="old('city', $employee->city ?? '')" />
                                    <x-text-field name="state" :label="__('State')" :value="old('state', $employee->state ?? '')" />
                                </div>
                            @else
                                <div class="g c2">
                                    <x-text-field name="name" :label="__('Name')" :value="old('name', $account->name)" required />
                                    <x-text-field name="email" :label="__('Email')" type="email" :value="old('email', $account->email)" required />
                                </div>
                            @endif
                            <div class="more-save mt-3">
                                <button class="btn pr" type="submit">{{ __('Save details') }}</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if($employee && $canViewBank)
        <div class="modal fade" id="pfBankViewModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title" id="pfBankViewTitle">{{ __('Bank account') }}</h5>
                            <small class="ed-muted" id="pfBankViewStatus"></small>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <div class="ed-kv ed-kv-1">
                            <div><span>{{ __('Beneficiary') }}</span><b id="pfBankViewBeneficiary">—</b></div>
                            <div><span>{{ __('Bank') }}</span><b id="pfBankViewBank">—</b></div>
                            <div><span>{{ __('Account number') }}</span><b id="pfBankViewAccount">—</b></div>
                            <div><span>{{ __('IFSC') }}</span><b id="pfBankViewIfsc">—</b></div>
                            <div><span>{{ __('Branch') }}</span><b id="pfBankViewBranch">—</b></div>
                            <div><span>{{ __('Effective from') }}</span><b id="pfBankViewFrom">—</b></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endif

    @if($showBankForm)
        <div class="modal fade" id="pfBankModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <form class="modal-content" method="post" action="{{ route('employees.bank-accounts.store', $employee) }}">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">{{ $activeBank ? __('Edit bank account') : __('Add bank account') }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        @if($activeBank)
                            <p class="ef-hint">{{ __('Saving sets this as your active payout account and keeps history.') }}</p>
                        @endif
                        <x-text-field name="beneficiary_name" :label="__('Beneficiary')" :value="$activeBank?->beneficiary_name ?: $employee->full_name" required />
                        <x-text-field name="bank_name" :label="__('Bank')" :value="$activeBank?->bank_name" :placeholder="__('Filled from IFSC when blank')" />
                        <x-text-field name="account_number" :label="__('Account number')" :value="$activeBank?->account_number" required />
                        <x-text-field name="ifsc" :label="__('IFSC')" :value="$activeBank?->ifsc" :placeholder="__('Optional')" />
                        <x-text-field name="branch_name" :label="__('Branch')" :value="$activeBank?->branch_name" />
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

    @if($employee && $canAddDocuments)
        <div class="modal fade" id="pfDocModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" method="post" action="{{ route('employees.documents.store', $employee) }}" enctype="multipart/form-data">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">{{ __('Add document') }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <x-text-field name="title" :label="__('Title')" required placeholder="{{ __('e.g. Aadhaar Card / PAN Card') }}" />
                        <x-text-field name="document" :label="__('File')" type="file" required />
                        <small class="text-muted" id="pfKeepFile" hidden>{{ __('Leave blank to keep the existing file.') }}</small>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button class="btn pr" type="submit">{{ __('Upload') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if($employee && $canViewDocuments)
        <div class="modal fade" id="pfDocViewModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title" id="pfDocViewTitle">{{ __('Document') }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body ed-viewer">
                        <img id="pfDocViewImg" alt="" hidden>
                        <iframe id="pfDocViewFrame" title="{{ __('Document preview') }}" hidden></iframe>
                        <div id="pfDocViewFile" class="ed-viewer-file" hidden>
                            <x-i name="file" :size="28" />
                            <p>{{ __('Preview is not available for this file type.') }}</p>
                            <a class="btn pr" id="pfDocViewDl" href="#">{{ __('Download file') }}</a>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endsection

@push('scripts')
<script>
(function () {
    const reveal = document.getElementById('pfReveal');
    if (reveal) {
        const output = document.getElementById('pfPassword');
        let hideTimer;
        let pending;
        function hidePassword() {
            pending?.abort();
            clearTimeout(hideTimer);
            output.textContent = '••••••••';
            reveal.setAttribute('aria-pressed', 'false');
            reveal.setAttribute('aria-label', @json(__('Show password')));
        }
        reveal.addEventListener('click', async function () {
            if (reveal.getAttribute('aria-pressed') === 'true') return hidePassword();
            pending = new AbortController();
            reveal.disabled = true;
            try {
                const response = await fetch(@json(route('profile.login-password')), {
                    method: 'POST', cache: 'no-store', signal: pending.signal,
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': @json(csrf_token()) }
                });
                if (!response.ok) throw new Error();
                const data = await response.json();
                if (document.hidden || pending.signal.aborted) return;
                output.textContent = data.password;
                reveal.setAttribute('aria-pressed', 'true');
                reveal.setAttribute('aria-label', @json(__('Hide password')));
                hideTimer = setTimeout(hidePassword, 15000);
            } catch (error) {
                if (error.name !== 'AbortError') output.textContent = @json(__('Unavailable'));
            } finally {
                reveal.disabled = false;
            }
        });
        window.addEventListener('pagehide', hidePassword);
        document.addEventListener('visibilitychange', () => { if (document.hidden) hidePassword(); });
    }

    document.getElementById('pfBankModal')?.addEventListener('show.bs.modal', function (event) {
        const form = this.querySelector('form');
        const add = event.relatedTarget?.hasAttribute('data-new-bank');
        form.reset();
        if (add) {
            ['account_number', 'bank_name', 'ifsc', 'branch_name'].forEach(key => form.elements[key].value = '');
            form.elements.beneficiary_name.value = @json($employee?->full_name);
        }
        const date = form.elements.effective_from;
        const value = add ? @json(today()->toDateString()) : date.defaultValue;
        if (date._flatpickr) date._flatpickr.setDate(value);
        else date.value = value;
        this.querySelector('.modal-title').textContent = add ? @json(__('Add bank account')) : @json(__('Edit bank account'));
        this.querySelector('[type=submit]').textContent = add ? @json(__('Save account')) : @json(__('Save changes'));
    });

    document.getElementById('pfDocModal')?.addEventListener('show.bs.modal', function (event) {
        const form = this.querySelector('form');
        const button = event.relatedTarget;
        const update = button?.dataset.update;
        form.reset();
        form.dataset.store ||= form.action;
        form.action = update || form.dataset.store;
        form.querySelector('[name="_method"]')?.remove();
        if (update) form.insertAdjacentHTML('beforeend', '<input type="hidden" name="_method" value="PUT">');
        form.elements.title.value = button?.dataset.title || '';
        form.elements.document.required = !update;
        form.querySelector('label[for=document] .text-danger')?.toggleAttribute('hidden', !!update);
        document.getElementById('pfKeepFile').hidden = !update;
        this.querySelector('.modal-title').textContent = update ? @json(__('Edit document')) : @json(__('Add document'));
        this.querySelector('[type=submit]').textContent = update ? @json(__('Save changes')) : @json(__('Upload'));
    });

    const bankModal = document.getElementById('pfBankViewModal');
    if (bankModal) {
        bankModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            if (!btn) return;
            document.getElementById('pfBankViewTitle').textContent = btn.getAttribute('data-bank') || @json(__('Bank account'));
            document.getElementById('pfBankViewStatus').textContent = btn.getAttribute('data-status') || '';
            document.getElementById('pfBankViewBeneficiary').textContent = btn.getAttribute('data-beneficiary') || '—';
            document.getElementById('pfBankViewBank').textContent = btn.getAttribute('data-bank') || '—';
            document.getElementById('pfBankViewAccount').textContent = btn.getAttribute('data-account') || '—';
            document.getElementById('pfBankViewIfsc').textContent = btn.getAttribute('data-ifsc') || '—';
            document.getElementById('pfBankViewBranch').textContent = btn.getAttribute('data-branch') || '—';
            document.getElementById('pfBankViewFrom').textContent = btn.getAttribute('data-from') || '—';
        });
    }

    const docModal = document.getElementById('pfDocViewModal');
    if (docModal) {
        const img = document.getElementById('pfDocViewImg');
        const frame = document.getElementById('pfDocViewFrame');
        const fileBox = document.getElementById('pfDocViewFile');
        const dl = document.getElementById('pfDocViewDl');
        docModal.addEventListener('show.bs.modal', function (event) {
            const btn = event.relatedTarget;
            if (!btn) return;
            document.getElementById('pfDocViewTitle').textContent = btn.getAttribute('data-title') || @json(__('Document'));
            const kind = btn.getAttribute('data-kind');
            const src = btn.getAttribute('data-src') || '';
            if (dl) dl.href = btn.getAttribute('data-download') || '#';
            img.hidden = frame.hidden = fileBox.hidden = true;
            img.removeAttribute('src');
            frame.removeAttribute('src');
            if (kind === 'image') { img.src = src; img.hidden = false; }
            else if (kind === 'pdf') { frame.src = src; frame.hidden = false; }
            else { fileBox.hidden = false; }
        });
        docModal.addEventListener('hidden.bs.modal', function () {
            img.removeAttribute('src');
            frame.removeAttribute('src');
        });
    }
})();
</script>
@endpush
