@extends('layouts.app')
@section('title', $employee ? __('Edit employee') : __('New employee'))
@section('content')
    @php
        $fallbackRoleId = $employee?->user?->roles
            ->first(fn ($linked) => $roles->contains(fn ($role) => (int) $role->id === (int) $linked->id))
            ?->id;
        $selectedRoleId = old('role_id', $employee->role_id ?? $fallbackRoleId ?? '');
        $selectedRole = $roles->first(fn ($role) => (string) $role->id === (string) $selectedRoleId);
        $showParent = (bool) ($selectedRole?->has_parent);
        $canBank = auth()->user()->hasAnyPermission([
            'bank_accounts.manage',
            'employee_bank.edit',
            'employee_bank.create',
            'employees.create',
        ]) && (! $employee || auth()->user()->hasAnyPermission(['bank_accounts.manage', 'employee_bank.edit', 'employees.edit']) || (! $employee->activeBankAccount && auth()->user()->hasPermission('employee_bank.create')));
        $activeBank = $employee?->activeBankAccount;
        $hasHoursPay = (bool) ($employee && ! empty($hoursPayDetail));
        $rentOnlyEdit = (bool) ($rentOnlyEdit ?? false);
        $photoLocked = (bool) ($employee && ($rentOnlyEdit || ! ($canEditCredentials ?? true)));
        $hasDocs = (bool) ($employee && (($canViewDocuments ?? false) || ($canAddDocuments ?? false)));
        $showBank = $canBank || ($employee && ($canViewAccount ?? false));
        $hasAside = $showBank || $hasDocs;
        $bankHistory = $employee && ($canViewAccount ?? false)
            ? $employee->bankAccounts->where('is_active', false)->sortByDesc('effective_from')
            : collect();
    @endphp
    <div class="ph ef-head">
        <div>
            <x-back :href="$returnTo" :label="__('Employees')" />
            <h1>{{ $employee ? __('Edit employee') : __('New employee') }}</h1>
            <p>{{ $employee ? $employee->full_name.' · '.$employee->employee_code : 'Add someone to your company roster' }}</p>
        </div>
    </div>

    <div class="ef-studio{{ $hasAside ? ' has-aside' : '' }}" id="employeeStudio" data-ef-errors="{{ json_encode($errors->keys()) }}" data-rent-only="{{ $rentOnlyEdit ? '1' : '0' }}">
        <div class="ef-stage">
    @if($rentOnlyEdit)
        <div class="ef-form-alert" style="background:rgba(37,99,235,.07);border-color:rgba(37,99,235,.22);color:#1e3a8a;margin-bottom:14px">
            {{ __('Rent edit mode — profile details are view-only for your role. Add or update Monthly rent below, then click Save changes (or Save rent).') }}
        </div>
    @endif
    <div class="ef-form-alert" id="efFormAlert" role="alert" hidden></div>
    <form id="employeeForm" class="ef" method="post" enctype="multipart/form-data" data-ajax-save="{{ $employee ? '1' : '0' }}" data-rent-only="{{ $rentOnlyEdit ? '1' : '0' }}" action="{{ $employee ? route('employees.update', $employee) : route('employees.store') }}">
        @csrf
        @if($employee) @method('put') @endif
        <input type="hidden" name="return_to" value="{{ old('return_to', $returnTo) }}">

            <div class="ef-main">
                <section class="card ef-sec ef-pane" id="identity" data-ef-pane="identity">
                    <header>
                        <span class="ef-ico"><x-i name="face" :size="18" /></span>
                        <div>
                            <h3>{{ __('Identity') }}</h3>
                            <p>Name and how they appear on the roster</p>
                        </div>
                    </header>
                    <div class="cb">
                        @php $lockedCredentials = (bool) ($employee && ($rentOnlyEdit || ! ($canEditCredentials ?? true))); @endphp
                        <div class="ef-ident">
                        <div class="ef-photo-box">
                            <button type="button" class="att-zoom ef-thumb" @if($employee?->photograph_path) data-photo="{{ route('employees.photo', $employee) }}" @endif data-ef-avatar title="{{ __('Photograph') }}">
                                @if($employee)
                                    <x-employee-avatar :employee="$employee" :size="112" />
                                @else
                                    <span class="ef-blank"><x-i name="face" :size="32" /></span>
                                @endif
                            </button>
                            <div class="ef-photo-copy">
                                @if($photoLocked)
                                    <p class="ef-photo-note">{{ __('Photograph is view-only and cannot be changed for your role.') }}</p>
                                @else
                                    <label class="ef-upload" for="photograph">
                                        <x-i name="plus" :size="14" />
                                        <span data-ef-file>{{ $employee?->photograph_path ? __('Change photo') : __('Upload photo') }}</span>
                                        <input type="file" id="photograph" name="photograph" form="employeeForm" accept="image/jpeg,image/png,image/webp" data-plain-file>
                                    </label>
                                    @error('photograph')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                    @if($employee)
                                        <p class="ef-photo-note">Saving also sends this photo to {{ $terminals->isNotEmpty() ? $terminals->pluck('name')->join(', ') : 'the company terminal' }}.</p>
                                    @endif
                                @endif
                            </div>
                        </div>
                        <div class="ef-ident-fields">
                        <div class="ef-code">
                            <div class="g c2">
                                <div>
                                    <label class="form-label" for="employee_code">{{ __('Employee ID / Code') }}</label>
                                    <input
                                        type="text"
                                        @unless($lockedCredentials) name="employee_code" @endunless
                                        id="employee_code"
                                        value="{{ old('employee_code', $employee->employee_code ?? '') }}"
                                        class="form-control @error('employee_code') is-invalid @enderror"
                                        maxlength="40"
                                        autocomplete="off"
                                        @disabled($lockedCredentials)
                                        placeholder="{{ $employee ? __('Employee ID') : __('Auto-generated if left blank (e.g. AT0001)') }}"
                                    >
                                    <div id="employeeCodeStatus" class="form-text" aria-live="polite">
                                        @if($lockedCredentials)
                                            {{ __('Locked — ID cannot be changed without ID/Password permission.') }}
                                        @elseif($employee)
                                            {{ __('Editable — changing this also updates device IDs on save.') }}
                                        @else
                                            {{ __('Set a custom ID or leave blank to auto-generate.') }}
                                        @endif
                                    </div>
                                    @error('employee_code')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                </div>
                                <div>
                                    <label class="form-label" for="login_password">{{ __('Login password') }}</label>
                                    @if($lockedCredentials)
                                        <input type="text" id="login_password" class="form-control" value="••••••" disabled aria-readonly="true">
                                        <div class="form-text">{{ __('Locked — password cannot be changed without ID/Password permission.') }}</div>
                                    @else
                                        <div class="password-wrap">
                                            <input
                                                type="password"
                                                name="login_password"
                                                id="login_password"
                                                value="{{ old('login_password', '') }}"
                                                class="form-control @error('login_password') is-invalid @enderror"
                                                maxlength="64"
                                                autocomplete="new-password"
                                                placeholder="{{ $employee && $employee->generated_password ? __('Leave blank to keep current password') : __('Auto-generated if left blank') }}"
                                            >
                                            <button type="button" class="toggle-password" data-toggle-pass="#login_password">{{ __('Show') }}</button>
                                        </div>
                                        <div class="form-text">
                                            @if($employee && $employee->generated_password)
                                                {{ __('Current:') }} <code>{{ \App\Models\Employee::maskCredential($employee->generated_password) }}</code> · {{ __('Enter a new password to change it.') }}
                                            @else
                                                {{ __('Set manually or leave blank to auto-generate (first name + last digits).') }}
                                            @endif
                                        </div>
                                        @error('login_password')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                    @endif
                                </div>
                            </div>
                        </div>
                        <div class="g c3">
                            <x-text-field name="first_name" :label="__('First name')" :value="$employee->first_name ?? ''" required />
                            <x-text-field name="middle_name" :label="__('Middle name')" :value="$employee->middle_name ?? ''" />
                            <x-text-field name="last_name" :label="__('Last name')" :value="$employee->last_name ?? ''" required />
                            <x-select-field name="gender" :label="__('Gender')">
                                <option value="">{{ __('Select') }}</option>
                                @foreach(['female' => 'Female', 'male' => 'Male', 'other' => 'Other'] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('gender', $employee->gender ?? '') === $value)>{{ $label }}</option>
                                @endforeach
                            </x-select-field>
                            <x-text-field name="date_of_birth" :label="__('Date of birth')" type="date" :value="optional($employee?->date_of_birth)->toDateString()" />
                        </div>
                        </div>
                        </div>
                    </div>
                </section>

                <section class="card ef-sec ef-pane" id="contact" data-ef-pane="contact">
                    <header>
                        <span class="ef-ico"><x-i name="phone" :size="18" /></span>
                        <div>
                            <h3>{{ __('Contact & address') }}</h3>
                            <p>How you reach them and where they live</p>
                        </div>
                    </header>
                    <div class="cb">
                        <h4 class="ef-group">{{ __('Contact') }}</h4>
                        <div class="g c3">
                            <x-text-field name="email" :label="__('Email')" type="email" :value="$employee->email ?? ''" />
                            <x-text-field name="phone" :label="__('Phone')" :value="$employee->phone ?? ''" />
                            <x-text-field name="alternate_phone" :label="__('Alternate phone')" :value="$employee->alternate_phone ?? ''" />
                        </div>
                        <h4 class="ef-group">{{ __('Address') }}</h4>
                        <div class="g c3">
                            <div class="ef-wide">
                                <x-text-field name="address" :label="__('Address')" :value="$employee->address ?? ''" />
                            </div>
                            <x-text-field name="city" :label="__('City')" :value="$employee->city ?? ''" />
                            <x-text-field name="state" :label="__('State')" :value="$employee->state ?? ''" />
                            <x-text-field name="postal_code" :label="__('Postal code')" :value="$employee->postal_code ?? ''" />
                        </div>
                    </div>
                </section>

                <section class="card ef-sec ef-pane" id="placement" data-ef-pane="placement">
                    <header>
                        <span class="ef-ico"><x-i name="building" :size="18" /></span>
                        <div>
                            <h3>{{ __('Placement') }}</h3>
                            <p>Where they sit in the organisation</p>
                        </div>
                    </header>
                    <div class="cb">
                        <div class="g c3">
                            <div>
                                <x-select-field name="department_id" :label="__('Department')" data-search>
                                    <option value="">{{ __('Auto from Employee ID / Select') }}</option>
                                    @foreach($departments as $department)
                                        <option value="{{ $department->id }}" @selected(old('department_id', $employee->department_id ?? '') == $department->id)>{{ $department->name }}</option>
                                    @endforeach
                                </x-select-field>
                                <div id="departmentAutoHint" class="form-text mt-n2 mb-2">
                                    @if($employee && $employee->department_manually_assigned)
                                        {{ __('Manual override active for this employee.') }}
                                    @else
                                        {{ __('Auto-assigned from Employee ID when matched.') }}
                                    @endif
                                </div>
                            </div>
                            <x-select-field name="employee_type_id" :label="__('Category')" required data-search>
                                <option value="">{{ __('Select') }}</option>
                                @foreach($types as $type)
                                    <option value="{{ $type->id }}" @selected(old('employee_type_id', $employee->employee_type_id ?? '') == $type->id)>{{ $type->name }}</option>
                                @endforeach
                            </x-select-field>
                            <x-select-field name="employment_status_id" :label="__('Status')" required data-search>
                                <option value="">{{ __('Select') }}</option>
                                @foreach($statuses as $status)
                                    <option value="{{ $status->id }}" @selected(old('employment_status_id', $employee->employment_status_id ?? '') == $status->id)>{{ $status->name }}</option>
                                @endforeach
                            </x-select-field>
                        </div>
                        <div class="ef-pair">
                        <div class="ef-role">
                            <x-select-field name="role_id" :label="__('Role')" data-role-list data-search>
                                <option value="" data-has-parent="0" data-has-child="0">No role</option>
                                @foreach($roles as $role)
                                    @php
                                        $roleNote = match (true) {
                                            $role->has_parent && $role->has_child => ' · parent required · can be a parent',
                                            $role->has_parent => ' · parent required',
                                            $role->has_child => ' · can be a parent',
                                            default => '',
                                        };
                                    @endphp
                                    <option
                                        value="{{ $role->id }}"
                                        data-has-parent="{{ $role->has_parent ? '1' : '0' }}"
                                        data-has-child="{{ $role->has_child ? '1' : '0' }}"
                                        @selected((string) $selectedRoleId === (string) $role->id)
                                    >{{ $role->name }}{{ $roleNote }}</option>
                                @endforeach
                            </x-select-field>
                            <p class="form-text">Role is assigned here on the employee. Employee ID and login password can be set in Identity or left blank to auto-generate, and copied securely from the employees list.</p>
                        </div>
                        <div class="ef-parent" data-parent-wrap{!! $showParent ? '' : ' hidden' !!}>
                            <x-select-field name="reporting_manager_id" :label="__('Parent')" :required="$showParent" data-parent-list data-search>
                                <option value="">{{ $showParent ? 'Select parent' : 'No parent' }}</option>
                                @foreach($managers as $manager)
                                    @php
                                        $parentRole = ($manager->role && $manager->role->appearsInManagerList())
                                            ? $manager->role
                                            : $manager->user?->roles->first(fn ($role) => $role->appearsInManagerList());
                                    @endphp
                                    <option value="{{ $manager->id }}" @selected(old('reporting_manager_id', $employee->reporting_manager_id ?? '') == $manager->id)>{{ $manager->full_name }} · {{ $manager->employee_code }}@if($parentRole) · {{ $parentRole->name }}@endif</option>
                                @endforeach
                            </x-select-field>
                            <p class="form-text" id="parentHint" data-empty="{{ $managers->isEmpty() ? '1' : '0' }}">
                                @if($managers->isEmpty())
                                    Nobody is listed yet. First save a Director (or another role with “It has child” on) on a person — they will show up here as parents.
                                @else
                                    This role has a parent. Choose someone whose role has “It has child” on, or who already has people under them.
                                @endif
                            </p>
                        </div>
                        </div>
                        @if($employee)
                            <div class="ef-note">
                                <div class="g c2">
                                    <x-text-field name="movement_reason" :label="__('Reason if placement or status changes')" />
                                    <x-text-field name="movement_effective_date" :label="__('Movement effective date')" type="date" :value="now()->toDateString()" />
                                </div>
                            </div>
                        @endif
                    </div>
                </section>

                {{-- Working times stay on Hours & pay. Not on create or edit.
                @include('employees._times', [
                    'employee' => $employee,
                    'times' => $times,
                    'canEditTimes' => true,
                    'standalone' => false,
                ])
                --}}

                <section class="card ef-sec ef-pane" id="terms" data-ef-pane="terms">
                    <header>
                        <span class="ef-ico"><x-i name="log" :size="18" /></span>
                        <div>
                            <h3>{{ __('Employment terms') }}</h3>
                            <p>Joining, probation, notice, and how pay is counted</p>
                        </div>
                    </header>
                    <div class="cb">
                        <div class="g c3">
                            <x-text-field name="joining_date" :label="__('Joining date')" type="date" :value="optional($employee?->joining_date)->toDateString()" required />
                            <x-text-field name="confirmation_date" :label="__('Confirmation date')" type="date" :value="optional($employee?->confirmation_date)->toDateString()" />
                            <x-text-field name="probation_days" :label="__('Probation days')" type="number" :value="$employee->probation_days ?? ''" />
                            <x-text-field name="notice_period_days" :label="__('Notice period days')" type="number" :value="$employee->notice_period_days ?? ''" />
                            <x-text-field name="block_inactive_days" :label="__('Days without in / out')" type="number" min="1" max="365" :value="old('block_inactive_days', $employee?->block_inactive_days ?? '')" />
                            <x-select-field name="salary_type" :label="__('Salary type')" required>
                                <option value="">{{ __('Select') }}</option>
                                <option value="hours" @selected(old('salary_type', $employee->salary_type ?? '') === 'hours')>Hours based</option>
                                <option value="piece" @selected(old('salary_type', $employee->salary_type ?? '') === 'piece')>Piece based</option>
                            </x-select-field>
                        </div>
                        @if(! $employee && auth()->user()->hasPermission('salary.manage'))
                            <div class="g c3 mt-3 pt-3 border-top">
                                <div>
                                    <label class="form-label" for="monthly_rent">{{ __('Monthly rent (₹)') }}</label>
                                    <input
                                        class="form-control @error('monthly_rent') is-invalid @enderror"
                                        id="monthly_rent"
                                        type="number"
                                        name="monthly_rent"
                                        min="0"
                                        step="0.01"
                                        inputmode="decimal"
                                        value="{{ old('monthly_rent', '') }}"
                                        placeholder="{{ __('Optional (Hours & Piece)') }}"
                                    >
                                    @error('monthly_rent')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                </div>
                                <div>
                                    <label class="form-label" for="rent_effective_month">{{ __('Rent starts from month') }}</label>
                                    <input
                                        class="form-control @error('rent_effective_month') is-invalid @enderror"
                                        id="rent_effective_month"
                                        type="month"
                                        name="rent_effective_month"
                                        value="{{ old('rent_effective_month', now('Asia/Kolkata')->format('Y-m')) }}"
                                    >
                                    @error('rent_effective_month')<div class="invalid-feedback d-block">{{ $message }}</div>@enderror
                                </div>
                                <x-text-field name="rent_note" :label="__('Rent note (optional)')" :value="old('rent_note', '')" :placeholder="__('Room / accommodation rent')" />
                            </div>
                        @endif
                        <p class="ef-hint mt-3 mb-0">Hours based people go on salary sheets. Piece based people stay on attendance only — salary is not generated for them. Monthly rent works for both Hours and Piece employees. Days without in / out, left blank, uses the company setting. When those days pass, Suspend turns on and the IN device blocks this person.</p>
                    </div>
                </section>

                @if($customFields->isNotEmpty())
                    <section class="card ef-sec ef-pane" id="custom" data-ef-pane="custom">
                        <header>
                            <span class="ef-ico"><x-i name="set" :size="18" /></span>
                            <div>
                                <h3>{{ __('Custom fields') }}</h3>
                                <p>Extra details for this company</p>
                            </div>
                        </header>
                        <div class="cb">
                            <div class="g c2">
                                @foreach($customFields as $field)
                                    @php $current = optional($employee?->customValues?->firstWhere('employee_custom_field_id', $field->id))->value; @endphp
                                    <div>
                                        @if($field->field_type === 'select')
                                            <x-select-field name="field_values[{{ $field->id }}]" :label="$field->name" :required="$field->is_required">
                                                <option value="">{{ __('Select') }}</option>
                                                @foreach($field->options ?? [] as $option)
                                                    <option value="{{ $option }}" @selected(old('field_values.'.$field->id, $current) === $option)>{{ $option }}</option>
                                                @endforeach
                                            </x-select-field>
                                        @else
                                            <x-text-field name="field_values[{{ $field->id }}]" :label="$field->name" :type="$field->field_type === 'textarea' ? 'textarea' : ($field->field_type === 'number' ? 'number' : ($field->field_type === 'date' ? 'date' : 'text'))" :value="$current" :required="$field->is_required" />
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    </section>
                @endif
            </div>

    </form>
        </div>

        @if($hasAside)
            <aside class="ef-aside">
                @if($showBank)
                    <section class="card ef-sec ef-pane" id="bank" data-ef-pane="bank">
                        <header>
                            <span class="ef-ico"><x-i name="bank" :size="18" /></span>
                            <div class="ef-aside-title">
                                <h3>{{ __('Bank account') }}</h3>
                                <p>{{ __('Salary payout account') }}</p>
                            </div>
                            @if($activeBank)
                                <span class="b ok">{{ __('Active') }}</span>
                            @endif
                        </header>
                        <div class="cb">
                            @if($canBank)
                                <div class="ef-bank-grid">
                                    <div class="ef-wide">
                                        <x-text-field name="beneficiary_name" :label="__('Beneficiary')" form="employeeForm" :value="old('beneficiary_name', $activeBank?->beneficiary_name ?? '')" :placeholder="$employee?->full_name ?: __('Account holder name')" />
                                    </div>
                                    <div class="ef-wide">
                                        <x-text-field name="bank_name" :label="__('Bank')" form="employeeForm" :value="old('bank_name', $activeBank ? \App\Support\BankName::orFromIfsc($activeBank->bank_name, $activeBank->ifsc) : '')" :placeholder="__('Filled from IFSC when blank')" />
                                    </div>
                                    <x-text-field name="account_number" :label="__('Account number')" form="employeeForm" :value="old('account_number', $activeBank?->account_number ?? '')" />
                                    <x-text-field name="ifsc" :label="__('IFSC')" form="employeeForm" :value="old('ifsc', $activeBank?->ifsc ?? '')" :placeholder="__('Optional')" />
                                    <x-text-field name="branch_name" :label="__('Branch')" form="employeeForm" :value="old('branch_name', $activeBank?->branch_name ?? '')" />
                                    <x-text-field name="effective_from" :label="__('Effective from')" type="date" form="employeeForm" :value="old('effective_from', optional($activeBank?->effective_from)->toDateString() ?? '')" />
                                </div>
                                <p class="ef-aside-note">{{ __('Optional. Saving a new account keeps the previous one as history.') }}</p>
                            @elseif($activeBank)
                                <dl class="ef-bank-facts">
                                    <div><dt>{{ __('Beneficiary') }}</dt><dd>{{ $activeBank->beneficiary_name ?: '—' }}</dd></div>
                                    <div><dt>{{ __('Bank') }}</dt><dd>{{ \App\Support\BankName::orFromIfsc($activeBank->bank_name, $activeBank->ifsc) ?: '—' }}</dd></div>
                                    <div><dt>{{ __('Account number') }}</dt><dd>{{ $activeBank->account_number ?: $activeBank->masked_account }}</dd></div>
                                    <div><dt>{{ __('IFSC') }}</dt><dd>{{ $activeBank->ifsc ?: '—' }}</dd></div>
                                    <div><dt>{{ __('Branch') }}</dt><dd>{{ $activeBank->branch_name ?: '—' }}</dd></div>
                                    <div><dt>{{ __('Effective from') }}</dt><dd>{{ $activeBank->effective_from?->format('d M Y') ?: '—' }}</dd></div>
                                </dl>
                            @else
                                <p class="ef-doc-empty">{{ __('No bank account recorded.') }}</p>
                            @endif

                            @if($bankHistory->isNotEmpty())
                                <details class="ef-bank-history">
                                    <summary>{{ __('Previous accounts') }} ({{ $bankHistory->count() }})</summary>
                                    @foreach($bankHistory as $account)
                                        <div class="ef-bank-old">
                                            <b>{{ \App\Support\BankName::orFromIfsc($account->bank_name, $account->ifsc) ?: '—' }}</b>
                                            <small>{{ $account->masked_account }}@if(filled($account->ifsc)) · {{ $account->ifsc }}@endif @if($account->effective_from) · {{ $account->effective_from->format('d M Y') }}@endif</small>
                                        </div>
                                    @endforeach
                                </details>
                            @endif
                        </div>
                    </section>
                @endif

                @if($hasDocs)
                    <section class="card ef-sec ef-pane" id="documents" data-ef-pane="documents" data-token="{{ csrf_token() }}">
                        <header>
                            <span class="ef-ico"><x-i name="file" :size="18" /></span>
                            <div class="ef-aside-title">
                                <h3>{{ __('Documents') }} <span class="ef-doc-count" data-doc-count>{{ $employee->documents->count() }}</span></h3>
                                <p>{{ __('Files and ID proofs') }}</p>
                            </div>
                            @if($canAddDocuments ?? false)
                                <button class="btn sm pr" type="button" data-doc-toggle aria-expanded="false" aria-controls="efDocUpload"><x-i name="plus" :size="14" />{{ __('Add') }}</button>
                            @endif
                        </header>
                        <div class="cb">
                            @if($canAddDocuments ?? false)
                                <form class="ef-doc-upload" id="efDocUpload" method="post" action="{{ route('employees.documents.store', $employee) }}" enctype="multipart/form-data" hidden>
                                    @csrf
                                    <div>
                                        <label class="form-label" for="efDocTitle">{{ __('Title') }} <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="efDocTitle" name="title" maxlength="160" required>
                                    </div>
                                    <label class="ef-doc-pick" for="efDocFile">
                                        <x-i name="file" :size="18" />
                                        <span>
                                            <b data-doc-file>{{ __('Choose a file') }}</b>
                                            <small>{{ __('PDF, image or Word, up to 5 MB') }}</small>
                                        </span>
                                        <input type="file" id="efDocFile" name="document" accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" required data-plain-file>
                                    </label>
                                    <div class="ef-doc-actions">
                                        <button class="btn sm" type="button" data-doc-toggle>{{ __('Cancel') }}</button>
                                        <button class="btn sm pr" type="submit">{{ __('Upload') }}</button>
                                    </div>
                                </form>
                            @endif
                            <div class="ef-docs" data-doc-list>
                                @include('employees._form-documents', ['documents' => $employee->documents])
                            </div>
                        </div>
                    </section>
                @endif
            </aside>
        @endif

        @if($hasHoursPay)
            <section class="ef-hp-wrap ef-pane" id="hoursAndPaySection" aria-labelledby="efHpHeading" data-ef-pane="pay"
                data-pay-old="{{ json_encode(old('pay_changes', [])) }}">
                <div class="card ef-hp-head">
                    <div class="ef-hp-title">
                        <span class="ef-ico"><x-i name="wallet" :size="18" /></span>
                        <div>
                            <h2 id="efHpHeading">{{ __('Working hours, salary & rent') }}</h2>
                            <p>{{ __('Edit any card below. Save changes stores all of them together.') }}</p>
                        </div>
                    </div>
                </div>
                @error('pay')<div class="ef-pay-error" role="alert">{{ $message }}</div>@enderror
                <div class="hp" id="hpDetail">
                    @include('operations.hours-pay._detail', $hoursPayDetail)
                </div>
            </section>
        @endif

        <div class="ef-bar">
            <span class="ef-dirty" data-ef-dirty hidden>{{ __('Unsaved changes') }}</span>
            <span class="ef-saving-pill" data-ef-saving hidden>{{ __('Saving changes...') }}</span>
            <div class="ef-save">
                <a class="btn" href="{{ $returnTo }}">{{ __('Cancel') }}</a>
                <button class="btn pr" type="submit" form="employeeForm" data-ef-submit data-default-label="{{ $employee ? __('Save changes') : __('Save employee') }}" data-saving-label="{{ __('Saving...') }}"><x-i name="check" :size="15" /><span data-ef-submit-label>{{ $employee ? __('Save changes') : __('Save employee') }}</span></button>
            </div>
        </div>

        <div id="attView" class="att-view" hidden>
            <button type="button" class="att-view-x btn" data-close>{{ __('Close') }}</button>
            <img id="attViewImg" alt="Employee photo">
        </div>
    </div>

    @if($hasDocs && ($canViewDocuments ?? false))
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
    paintSunday(document.getElementById('empTimes'));
    document.addEventListener('change', function (event) {
        var root = event.target.closest('#empTimes');
        if (!root) return;
        if (event.target.matches('[data-sunday]')) paintSunday(root);
        if (event.target.matches('[data-kind]')) applyKind(root);
    });

    $(document).on('click', '#employeeStudio [data-photo]', function (event) {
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

    function destroyParentSelect(parent) {
        if (window.HRMS && typeof window.HRMS.destroySelect2 === 'function') {
            window.HRMS.destroySelect2(parent);
            return;
        }
        if ($.fn.select2 && $(parent).hasClass('select2-hidden-accessible')) {
            $(parent).select2('destroy');
        }
    }

    function initParentSelect(wrap) {
        if (window.HRMS && typeof window.HRMS.initSelect2 === 'function') {
            window.HRMS.initSelect2(wrap);
        }
    }

    function syncParentFromRole() {
        const role = document.getElementById('role_id');
        const wrap = document.querySelector('[data-parent-wrap]');
        const parent = document.getElementById('reporting_manager_id');
        const hint = document.getElementById('parentHint');
        const label = document.querySelector('label[for="reporting_manager_id"]');
        if (!role || !wrap || !parent || !hint || !label) return;

        const picked = role.options[role.selectedIndex];
        const needs = !!(picked && picked.getAttribute('data-has-parent') === '1');

        destroyParentSelect(parent);
        wrap.hidden = !needs;
        parent.required = needs;

        let star = label.querySelector('.text-danger');
        if (needs && !star) {
            star = document.createElement('span');
            star.className = 'text-danger';
            star.textContent = '*';
            label.append(' ', star);
        } else if (!needs && star) {
            star.remove();
        }

        const blank = parent.querySelector('option[value=""]');
        if (blank) {
            blank.textContent = needs ? 'Select parent' : 'No parent';
        }

        if (!needs) {
            parent.value = '';
            return;
        }

        initParentSelect(wrap);

        if (hint.getAttribute('data-empty') === '1') {
            hint.textContent = 'Nobody is listed yet. First save a Director (or another role with “It has child” on) on a person — they will show up here as parents.';
        } else if (needs) {
            hint.textContent = 'This role has a parent. Choose someone whose role has “It has child” on, or who already has people under them.';
        } else {
            hint.textContent = 'Who this person works under. The list is people whose role has “It has child” on, or who already have people under them.';
        }
    }

    $(syncParentFromRole);
    $(document).on('change', '#role_id', syncParentFromRole);

    $(document).on('click', '[data-toggle-pass]', function () {
        const btn = $(this);
        const input = $(btn.data('toggle-pass'));
        if (!input.length) return;
        const show = input.attr('type') === 'password';
        input.attr('type', show ? 'text' : 'password');
        btn.text(show ? @json(__('Hide')) : @json(__('Show')));
    });

    const codeInput = $('#employee_code');
    const codeStatus = $('#employeeCodeStatus');
    const deptSelect = $('#department_id');
    const deptHint = $('#departmentAutoHint');
    const form = $('#employeeForm');
    const checkUrl = @json(route('employees.check-code'));
    const ignoreId = @json((int) ($employee->id ?? 0));
    const initialCode = codeInput.val() ? String(codeInput.val()).trim() : '';
    let manualDeptLocked = @json((bool) ($employee?->department_manually_assigned ?? false));
    let suppressDeptChange = false;
    let codeTimer = null;
    let codeRequest = null;
    let codeBlocked = false;
    let verifiedCode = initialCode;

    function applyDepartmentMatch(match) {
        if (!deptSelect.length || !deptHint.length) return;
        if (!match || !match.department_id) {
            if (!manualDeptLocked) {
                deptSelect.val('').trigger('change.select2');
                deptHint.text(@json(__('No pattern rule matched — please select a department.'))).css('color', '');
            }
            return;
        }
        const label = match.matched
            ? @json(__('Auto-matched:')) + ' ' + match.pattern_label + ' \u2192 ' + match.department_name
            : @json(__('Default fallback:')) + ' ' + match.department_name;

        if (!manualDeptLocked) {
            suppressDeptChange = true;
            deptSelect.val(String(match.department_id)).trigger('change.select2');
            suppressDeptChange = false;
            deptHint.text(label).css('color', match.matched ? '#15803d' : '');
        } else {
            deptHint.text(label + ' (' + @json(__('manual selection kept')) + ')').css('color', '');
        }
    }

    deptSelect.on('change', function () {
        if (suppressDeptChange) return;
        manualDeptLocked = Boolean(deptSelect.val());
        if (manualDeptLocked) {
            deptHint.text(@json(__('Manual department selected.'))).css('color', '');
        } else {
            deptHint.text(@json(__('Auto-assigned from Employee ID when matched.'))).css('color', '');
            runCodeCheck();
        }
    });

    function setCodeStatus(state, text) {
        codeStatus.text(text || '');
        if (state === 'error') {
            codeInput.addClass('is-invalid');
            codeStatus.css('color', '#dc2626');
            codeBlocked = true;
        } else if (state === 'ok') {
            codeInput.removeClass('is-invalid');
            codeStatus.css('color', '#15803d');
            codeBlocked = false;
        } else {
            codeInput.removeClass('is-invalid');
            codeStatus.css('color', '');
            codeBlocked = false;
        }
    }

    function runCodeCheck(onDone) {
        if (!codeInput.length) {
            if (onDone) onDone(true);
            return;
        }
        const raw = String(codeInput.val() || '').trim();
        if (raw === '' && initialCode === '') {
            verifiedCode = '';
            setCodeStatus('neutral', @json(__('Set a custom ID or leave blank to auto-generate.')));
            if (!manualDeptLocked && deptSelect.length) {
                suppressDeptChange = true;
                deptSelect.val('').trigger('change.select2');
                suppressDeptChange = false;
                deptHint.text(@json(__('Auto-assigned from Employee ID when matched.'))).css('color', '');
            }
            if (onDone) onDone(true);
            return;
        }
        if (raw === '' && initialCode !== '') {
            verifiedCode = '';
            setCodeStatus('neutral', @json(__('Current ID will remain unchanged unless a new code is entered.')));
            if (onDone) onDone(true);
            return;
        }
        if (codeRequest && codeRequest.readyState !== 4) {
            codeRequest.abort();
        }
        codeRequest = $.getJSON(checkUrl, { code: raw, ignore: ignoreId })
            .done(function (res) {
                verifiedCode = raw;
                if (res && res.available === false) {
                    setCodeStatus('error', res.message || @json(__('Employee ID is already in use.')));
                    applyDepartmentMatch(res.department_match || null);
                    if (onDone) onDone(false);
                } else {
                    setCodeStatus('ok', (res && res.message) || @json(__('Employee ID is available.')));
                    applyDepartmentMatch(res ? res.department_match : null);
                    if (onDone) onDone(true);
                }
            })
            .fail(function (xhr) {
                if (xhr && xhr.statusText === 'abort') return;
                if (onDone) onDone(true);
            });
    }

    codeInput.on('input', function () {
        window.clearTimeout(codeTimer);
        const raw = String(codeInput.val() || '').trim();
        if (raw === initialCode && initialCode !== '') {
            verifiedCode = raw;
            setCodeStatus('neutral', @json(__('Editable — changing this also updates device IDs on save.')));
            return;
        }
        codeTimer = window.setTimeout(function () {
            runCodeCheck();
        }, 150);
    });

    codeInput.on('blur', function () {
        window.clearTimeout(codeTimer);
        const raw = String(codeInput.val() || '').trim();
        if (raw !== verifiedCode) {
            runCodeCheck();
        }
    });

    if (!ignoreId && String(codeInput.val() || '').trim() !== '' && !deptSelect.val()) {
        runCodeCheck();
    }

    const studio = document.getElementById('employeeStudio');
    const isRentOnly = !!(studio && studio.dataset.rentOnly === '1');
    const payPane = document.getElementById('hoursAndPaySection');
    const dirtyMark = studio.querySelector('[data-ef-dirty]');
    let tracking = false;

    if (isRentOnly) {
        $('#employeeForm .ef-main').find('input, select, textarea').not('[type="hidden"]').prop('disabled', true);
    }

    function topBarSpace() {
        const bar = document.querySelector('.tb');
        const style = bar && getComputedStyle(bar);
        const stuck = style && (style.position === 'sticky' || style.position === 'fixed');
        return (stuck ? (parseFloat(style.top) || 0) + bar.offsetHeight : 0) + 12;
    }

    const aside = studio.querySelector('.ef-aside');
    if (aside) {
        const saveBar = studio.querySelector('.ef-bar');
        const pinAside = () => {
            const room = window.innerHeight - aside.offsetHeight - saveBar.offsetHeight - 26;
            aside.style.setProperty('--ef-aside-top', Math.min(topBarSpace(), room) + 'px');
        };
        pinAside();
        window.addEventListener('resize', pinAside);
        if (window.ResizeObserver) new ResizeObserver(pinAside).observe(aside);
    }

    function jumpTo(el) {
        if (!el) return;
        window.scrollTo({ top: Math.max(0, window.scrollY + el.getBoundingClientRect().top - topBarSpace()) });
    }

    let firstError = null;
    (JSON.parse(studio.dataset.efErrors || '[]')).forEach((errorKey) => {
        const bits = errorKey.split('.');
        if (payPane && (bits[0] === 'pay' || bits[0] === 'pay_changes')) {
            firstError = firstError || payPane;
            return;
        }
        const field = document.getElementById(bits[0] + bits.slice(1).map((bit) => '[' + bit + ']').join(''));
        const pane = field && field.closest('[data-ef-pane]');
        if (pane) {
            firstError = firstError || pane;
            field.classList.add('is-invalid');
        }
    });

    form.add('#bank').on('input change', function (event) {
        if (!tracking || suppressDeptChange) return;
        dirtyMark.hidden = false;
        if (event.target.classList.contains('is-invalid') && event.target.id !== 'employee_code') {
            event.target.classList.remove('is-invalid');
            if (event.target._flatpickr && event.target._flatpickr.altInput) event.target._flatpickr.altInput.classList.remove('is-invalid');
            if (event.target.tagName === 'SELECT') {
                const s2 = event.target.nextElementSibling;
                const sel = s2 && s2.classList.contains('select2-container') ? s2.querySelector('.select2-selection') : null;
                if (sel) sel.classList.remove('is-invalid');
            }
        }
    });

    const photoInput = document.getElementById('photograph');
    if (photoInput) {
        photoInput.addEventListener('change', () => {
            const file = photoInput.files && photoInput.files[0];
            if (!file) return;
            const url = URL.createObjectURL(file);
            const avatar = studio.querySelector('[data-ef-avatar]');
            const img = document.createElement('img');
            img.src = url;
            img.alt = '';
            avatar.replaceChildren(img);
            avatar.setAttribute('data-photo', url);
            studio.querySelector('[data-ef-file]').textContent = file.name;
            dirtyMark.hidden = false;
        });
    }

    $(function () {
        window.setTimeout(() => {
            studio.querySelectorAll('#employeeForm .is-invalid, #bank .is-invalid').forEach((field) => {
                if (field._flatpickr && field._flatpickr.altInput) field._flatpickr.altInput.classList.add('is-invalid');
            });
            const hash = window.location.hash.replace('#', '');
            const target = hash === 'pay' || hash.indexOf('pay-') === 0 ? payPane : studio.querySelector('[data-ef-pane="' + hash.replace(/[^a-z]/g, '') + '"]');
            jumpTo(firstError || target);
            tracking = true;
        }, 0);
    });

    if (payPane) {
        payPane.addEventListener('ef:pay-dirty', (event) => {
            if (event.detail) dirtyMark.hidden = false;
        });
    }
    const formAlert = document.getElementById('efFormAlert');
    const submitBtn = studio.querySelector('[data-ef-submit]');
    const submitLabel = studio.querySelector('[data-ef-submit-label]');
    const savingPill = studio.querySelector('[data-ef-saving]');
    const defaultSubmitLabel = submitBtn ? (submitBtn.dataset.defaultLabel || (submitLabel ? submitLabel.textContent : '')) : '';
    const savingSubmitLabel = submitBtn ? (submitBtn.dataset.savingLabel || defaultSubmitLabel) : '';
    const isAjaxSave = form.attr('data-ajax-save') === '1';
    let ajaxSubmitting = false;

    function resolveErrorField(errorKey) {
        const bits = String(errorKey || '').split('.');
        const bracketName = bits[0] + bits.slice(1).map((bit) => '[' + bit + ']').join('');
        const byId = document.getElementById(bracketName) || document.getElementById(errorKey);
        if (byId) return byId;
        const escapedBracket = bracketName.replace(/"/g, '\\"');
        const escapedRaw = String(errorKey).replace(/"/g, '\\"');
        return studio.querySelector('[name="' + escapedBracket + '"]')
            || studio.querySelector('[name="' + escapedRaw + '"]');
    }

    function clearAjaxValidationErrors() {
        if (formAlert) {
            formAlert.hidden = true;
            formAlert.textContent = '';
        }
        studio.querySelectorAll('.ef-ajax-feedback').forEach((el) => el.remove());
        studio.querySelectorAll('#efPayAjaxError').forEach((el) => el.remove());
        studio.querySelectorAll('#employeeForm .is-invalid, #bank .is-invalid').forEach((field) => {
            if (field.id === 'employee_code' && codeBlocked) return;
            field.classList.remove('is-invalid');
            if (field._flatpickr && field._flatpickr.altInput) {
                field._flatpickr.altInput.classList.remove('is-invalid');
            }
            if (field.tagName === 'SELECT') {
                const s2 = field.nextElementSibling;
                const sel = s2 && s2.classList.contains('select2-container') ? s2.querySelector('.select2-selection') : null;
                if (sel) sel.classList.remove('is-invalid');
            }
        });
    }

    function setSavingUi(saving) {
        ajaxSubmitting = saving;
        if (submitBtn) {
            submitBtn.disabled = saving;
            submitBtn.classList.toggle('is-loading', saving);
        }
        if (submitLabel) {
            submitLabel.textContent = saving ? savingSubmitLabel : defaultSubmitLabel;
        }
        if (savingPill) {
            savingPill.hidden = !saving;
        }
    }

    function renderAjaxValidationErrors(errors, fallbackMessage) {
        clearAjaxValidationErrors();
        let firstInvalid = null;
        const list = [];

        Object.entries(errors || {}).forEach(([errorKey, rawMessages]) => {
            const messages = Array.isArray(rawMessages) ? rawMessages : [rawMessages];
            const message = messages.map((m) => String(m || '').trim()).find(Boolean);
            if (!message) return;
            list.push(message);

            const rootKey = errorKey.split('.')[0];
            if (payPane && (rootKey === 'pay' || rootKey === 'pay_changes')) {
                let payErr = document.getElementById('efPayAjaxError');
                if (!payErr) {
                    payErr = document.createElement('div');
                    payErr.id = 'efPayAjaxError';
                    payErr.className = 'ef-pay-error';
                    payErr.setAttribute('role', 'alert');
                    const hp = document.getElementById('hpDetail');
                    if (hp && hp.parentNode) {
                        hp.parentNode.insertBefore(payErr, hp);
                    } else {
                        payPane.appendChild(payErr);
                    }
                }
                payErr.textContent = message;
                firstInvalid = firstInvalid || payErr || payPane;
                return;
            }

            const field = resolveErrorField(errorKey);
            if (!field) return;

            field.classList.add('is-invalid');
            if (field._flatpickr && field._flatpickr.altInput) {
                field._flatpickr.altInput.classList.add('is-invalid');
            }
            if (field.tagName === 'SELECT') {
                const s2 = field.nextElementSibling;
                const sel = s2 && s2.classList.contains('select2-container') ? s2.querySelector('.select2-selection') : null;
                if (sel) sel.classList.add('is-invalid');
            }

            if (errorKey === 'employee_code') {
                setCodeStatus('error', message);
            }

            const wrap = field.closest('.field, .col, .ef-wide') || field.parentElement;
            if (wrap && !wrap.querySelector('.ef-ajax-feedback')) {
                const msgEl = document.createElement('div');
                msgEl.className = 'invalid-feedback d-block ef-ajax-feedback';
                msgEl.textContent = message;
                wrap.appendChild(msgEl);
            }

            firstInvalid = firstInvalid || field.closest('[data-ef-pane]') || field;
        });

        const bannerText = list[0] || fallbackMessage || @json(__('Please check the highlighted fields before saving.'));
        if (formAlert) {
            formAlert.textContent = list.length > 1
                ? list.slice(0, 3).join(' · ')
                : bannerText;
            formAlert.hidden = false;
        }
        jumpTo(firstInvalid || formAlert);
        if (window.toast) window.toast(bannerText, 'er');
    }

    function performAjaxSave() {
        clearAjaxValidationErrors();
        setSavingUi(true);

        const payload = new FormData(form[0]);
        $.ajax({
            url: form.attr('action'),
            method: 'POST',
            data: payload,
            processData: false,
            contentType: false,
            headers: {
                'X-Requested-With': 'XMLHttpRequest',
                'Accept': 'application/json',
            },
        }).done(function (res) {
            dirtyMark.hidden = true;
            tracking = false;
            form.data('code-verified-submit', false);
            window.location.assign((res && res.redirect) || @json($returnTo));
        }).fail(function (xhr) {
            setSavingUi(false);
            form.data('code-verified-submit', false);
            if (xhr.status === 422 && xhr.responseJSON) {
                renderAjaxValidationErrors(xhr.responseJSON.errors || {}, xhr.responseJSON.message);
                return;
            }
            const errMsg = (xhr.responseJSON && xhr.responseJSON.message)
                || @json(__('Could not save changes. Please try again.'));
            if (formAlert) {
                formAlert.textContent = errMsg;
                formAlert.hidden = false;
                jumpTo(formAlert);
            }
            if (window.toast) window.toast(errMsg, 'er');
        });
    }

    form.on('submit', function (e) {
        if (ajaxSubmitting) {
            e.preventDefault();
            return;
        }
        if (form.data('code-verified-submit')) {
            if (isAjaxSave) {
                e.preventDefault();
                performAjaxSave();
            }
            return;
        }
        if (payPane && payPane.collectChanges && !payPane.collectChanges(form[0])) {
            e.preventDefault();
            return;
        }
        if (isRentOnly) {
            if (isAjaxSave) {
                e.preventDefault();
                performAjaxSave();
            }
            return;
        }
        const raw = String(codeInput.val() || '').trim();
        if (codeBlocked) {
            e.preventDefault();
            codeInput.trigger('focus');
            if (window.toast) window.toast(codeStatus.text() || @json(__('Employee ID is already assigned to another employee.')), 'er');
            return;
        }
        if (raw !== '' && raw !== verifiedCode) {
            e.preventDefault();
            window.clearTimeout(codeTimer);
            runCodeCheck(function (ok) {
                if (!ok) {
                    codeInput.trigger('focus');
                    if (window.toast) window.toast(codeStatus.text() || @json(__('Employee ID is already assigned to another employee.')), 'er');
                    return;
                }
                form.data('code-verified-submit', true);
                if (isAjaxSave) {
                    performAjaxSave();
                    return;
                }
                form.trigger('submit');
            });
            return;
        }
        if (isAjaxSave) {
            e.preventDefault();
            performAjaxSave();
        }
    });
})(jQuery);
</script>
@if($hasDocs)
    @include('employees._form-documents-script')
@endif
@if($employee && ! empty($hoursPayDetail))
    @include('operations.hours-pay._detail-script')
    @include('employees._pay-sync')
@endif
@endpush
