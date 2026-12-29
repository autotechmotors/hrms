@extends('layouts.app')
@section('title', $canEditProfile ? __('My profile') : __('View profile'))
@section('content')
    @php
        $bits = preg_split('/\s+/', trim($employee?->full_name ?: $account->name)) ?: [];
        $initials = strtoupper(collect($bits)->map(fn ($part) => mb_substr($part, 0, 1))->take(2)->join(''));
        $showBankForm = $employee && (($activeBank && $canEditBank) || (! $activeBank && ($canAddBank || $canEditBank)));
        $hasBankSection = $employee && ($canViewBank || $canAddBank || $canEditBank);
        $hasDocSection = $employee && ($canViewDocuments || $canAddDocuments);
    @endphp

    <div class="pf-page">
        <div class="ph">
            <div>
                <x-back :href="route('more')" :label="__('More')" />
                <h1>{{ $canEditProfile ? __('My profile') : __('Profile overview') }}</h1>
                <p>{{ $canEditProfile ? __('View your profile and update permitted contact details. Employee ID, photo, and password stay locked.') : __('Read-only profile summary based on your role permissions.') }}</p>
            </div>
            @if($employee && auth()->user()->hasPermission('employees.view'))
                <div class="ac">
                    <a class="btn" href="{{ route('employees.show', $employee) }}">{{ __('Full employee sheet') }}</a>
                </div>
            @endif
        </div>

        @include('operations.errors')

        <section class="card pf-hero">
            <div class="pf-hero-top">
                <div class="pf-av-wrap">
                    @if($employee)
                        <x-employee-avatar :employee="$employee" :size="72" class="pf-av" />
                    @else
                        <span class="av pf-av">{{ $initials }}</span>
                    @endif
                    <span class="pf-av-lock" title="{{ __('Profile photo is locked') }}">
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
                            {{ $employee->department?->name ?? __('No department') }}
                            @if($employee->employeeType) · {{ $employee->employeeType->name }} @endif
                            @if($employee->manager) · {{ __('Parent') }}: {{ $employee->manager->full_name }} @endif
                        @else
                            {{ $account->email }}
                        @endif
                    </p>
                </div>
            </div>

            <div class="pf-locks">
                <div class="pf-lock-item">
                    <span><x-i name="lock" :size="13" /> {{ __('Employee ID') }}</span>
                    <b>{{ $employee?->employee_code ?: '—' }}</b>
                    <small>{{ __('Locked') }}</small>
                </div>
                <div class="pf-lock-item">
                    <span><x-i name="lock" :size="13" /> {{ __('Profile image') }}</span>
                    <b>{{ $employee?->photograph_path ? __('On file') : __('System avatar') }}</b>
                    <small>{{ __('View only') }}</small>
                </div>
                <div class="pf-lock-item">
                    <span><x-i name="lock" :size="13" /> {{ __('Password') }}</span>
                    <b>••••••</b>
                    <small>{{ __('Protected · Managed by HR') }}</small>
                </div>
                @if($employee)
                    <div class="pf-lock-item">
                        <span><x-i name="cal" :size="13" /> {{ __('Joining & Pay') }}</span>
                        <b>{{ $employee->joining_date?->format('d M Y') ?? '—' }}</b>
                        <small>{{ $employee->salaryTypeLabel() }}</small>
                    </div>
                @endif
            </div>
        </section>

        <div class="pf-grid">
            <div class="pf-main">
                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Personal & contact details') }}</h3>
                            <p>{{ $canEditProfile ? __('Update your phone, email, or address below.') : __('Your role does not permit editing personal details.') }}</p>
                        </div>
                        <span class="b {{ $canEditProfile ? 'ok' : '' }}">{{ $canEditProfile ? __('Editable') : __('View only') }}</span>
                    </header>

                    <div class="cb">
                        @if($canEditProfile)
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
                                    <a class="btn" href="{{ route('more') }}">{{ __('Back') }}</a>
                                    <button class="btn pr" type="submit">{{ __('Save details') }}</button>
                                </div>
                            </form>
                        @else
                            <div class="ed-kv">
                                @if($employee)
                                    <div><span>{{ __('Full name') }}</span><b>{{ $employee->full_name }}</b></div>
                                    <div><span>{{ __('Email') }}</span><b>{{ $employee->email ?? $account->email ?? '—' }}</b></div>
                                    <div><span>{{ __('Phone') }}</span><b>{{ $employee->phone ?: '—' }}</b></div>
                                    <div><span>{{ __('Alternate phone') }}</span><b>{{ $employee->alternate_phone ?: '—' }}</b></div>
                                    <div><span>{{ __('Address') }}</span><b>{{ $employee->address ?: '—' }}</b></div>
                                    <div><span>{{ __('City / State') }}</span><b>{{ collect([$employee->city, $employee->state, $employee->postal_code])->filter()->join(', ') ?: '—' }}</b></div>
                                @else
                                    <div><span>{{ __('Name') }}</span><b>{{ $account->name }}</b></div>
                                    <div><span>{{ __('Email') }}</span><b>{{ $account->email }}</b></div>
                                @endif
                            </div>
                        @endif
                    </div>
                </section>
            </div>

            @if($hasBankSection || $hasDocSection)
                <aside class="pf-side">
                    @if($hasBankSection)
                        <section class="card ef-sec" id="pfBank">
                            <header>
                                <div>
                                    <h3>{{ __('Bank details') }}</h3>
                                    <p>{{ ($canAddBank || $canEditBank) ? __('Payout account for salary transfer') : __('View-only payout account') }}</p>
                                </div>
                                @if($activeBank && $canEditBank)
                                    <button class="btn sm" type="button" data-bs-toggle="modal" data-bs-target="#pfBankModal">
                                        <x-i name="pen" :size="14" /> {{ __('Edit') }}
                                    </button>
                                @elseif(! $activeBank && ($canAddBank || $canEditBank))
                                    <button class="btn sm pr" type="button" data-bs-toggle="modal" data-bs-target="#pfBankModal">
                                        <x-i name="plus" :size="14" /> {{ __('Add') }}
                                    </button>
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
                                    <p>{{ __('Uploaded files are view-only and cannot be edited.') }}</p>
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
            <div class="modal-dialog modal-dialog-centered">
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
                        <x-text-field name="ifsc" :label="__('IFSC')" :value="$activeBank?->ifsc" required data-ifsc-kotak-optional :placeholder="__('Optional for Kotak')" />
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
                        <p class="ef-hint">{{ __('Documents can only be added and viewed. Uploaded files cannot be edited.') }}</p>
                        <x-text-field name="title" :label="__('Title')" required placeholder="{{ __('e.g. Aadhaar Card / PAN Card') }}" />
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
