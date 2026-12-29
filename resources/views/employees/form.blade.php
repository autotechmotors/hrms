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
        $photoLocked = (bool) ($employee && ! ($canEditCredentials ?? true));

        $sections = array_filter([
            'identity' => ['label' => __('Identity'), 'hint' => __('Name, ID and login'), 'icon' => 'face'],
            'contact' => ['label' => __('Contact & address'), 'hint' => __('Phone, email and home'), 'icon' => 'phone'],
            'placement' => ['label' => __('Placement'), 'hint' => __('Department, role and status'), 'icon' => 'building'],
            'terms' => ['label' => __('Employment terms'), 'hint' => __('Joining and salary type'), 'icon' => 'log'],
            'pay' => $hasHoursPay ? ['label' => __('Working hours & salary'), 'hint' => __('Clocks, shifts and amount'), 'icon' => 'wallet'] : null,
            'bank' => $canBank ? ['label' => __('Bank account'), 'hint' => __('Salary payout details'), 'icon' => 'bank'] : null,
            'custom' => $customFields->isNotEmpty() ? ['label' => __('Custom fields'), 'hint' => __('Extra company details'), 'icon' => 'set'] : null,
        ]);
        $paneAttrs = fn (string $key) => 'id="ef-pane-'.$key.'" role="tabpanel" aria-labelledby="ef-tab-'.$key.'" data-ef-pane="'.$key.'"';
        $paneClass = fn (string $key) => 'card ef-sec ef-pane'.($key === 'identity' ? ' is-on' : '');
    @endphp
    <div class="ph ef-head">
        <div>
            <x-back :href="route('employees.index')" :label="__('Employees')" />
            <h1>{{ $employee ? __('Edit employee') : __('New employee') }}</h1>
            <p>{{ $employee ? $employee->full_name.' · '.$employee->employee_code : 'Add someone to your company roster' }}</p>
        </div>
    </div>

    <div class="ef-studio" id="employeeStudio" data-ef-active="identity" data-ef-errors="{{ json_encode($errors->keys()) }}">
        <noscript><style>.ef-pane{display:block!important}.ef-rail,.ef-step{display:none!important}.ef-studio{display:block!important}</style></noscript>

        <div class="ef-stage">
    <form id="employeeForm" class="ef" method="post" enctype="multipart/form-data" action="{{ $employee ? route('employees.update', $employee) : route('employees.store') }}">
        @csrf
        @if($employee) @method('put') @endif

            <div class="ef-main">
                <section class="{{ $paneClass('identity') }}" {!! $paneAttrs('identity') !!}>
                    <header>
                        <span class="ef-ico"><x-i name="face" :size="18" /></span>
                        <div>
                            <h3>{{ __('Identity') }}</h3>
                            <p>Name and how they appear on the roster</p>
                        </div>
                    </header>
                    <div class="cb">
                        @php $lockedCredentials = (bool) ($employee && ! ($canEditCredentials ?? true)); @endphp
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
                </section>

                <section class="{{ $paneClass('contact') }}" {!! $paneAttrs('contact') !!}>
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

                <section class="{{ $paneClass('placement') }}" {!! $paneAttrs('placement') !!}>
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

                <section class="{{ $paneClass('terms') }}" {!! $paneAttrs('terms') !!}>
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
                        <p class="ef-hint mt-3 mb-0">Hours based people go on salary sheets. Piece based people stay on attendance only — salary is not generated for them. Days without in / out, left blank, uses the company setting. When those days pass, Suspend turns on and the IN device blocks this person.</p>
                    </div>
                </section>

                @if($canBank)
                    <section class="{{ $paneClass('bank') }}" {!! $paneAttrs('bank') !!}>
                        <header>
                            <span class="ef-ico"><x-i name="bank" :size="18" /></span>
                            <div>
                                <h3>{{ __('Bank account') }}</h3>
                                <p>Salary payout account for this person</p>
                            </div>
                        </header>
                        <div class="cb">
                            <div class="g c3">
                                <x-text-field name="beneficiary_name" :label="__('Beneficiary')" :value="old('beneficiary_name', $activeBank?->beneficiary_name ?? '')" :placeholder="$employee?->full_name ?: __('Account holder name')" />
                                <x-text-field name="bank_name" :label="__('Bank')" :value="old('bank_name', $activeBank ? \App\Support\BankName::orFromIfsc($activeBank->bank_name, $activeBank->ifsc) : '')" :placeholder="__('Filled from IFSC when blank')" />
                                <x-text-field name="account_number" :label="__('Account number')" :value="old('account_number', $activeBank?->account_number ?? '')" />
                                <x-text-field name="ifsc" :label="__('IFSC')" :value="old('ifsc', $activeBank?->ifsc ?? '')" :placeholder="__('Optional for Kotak')" />
                                <x-text-field name="branch_name" :label="__('Branch')" :value="old('branch_name', $activeBank?->branch_name ?? '')" />
                                <x-text-field name="effective_from" :label="__('Effective from')" type="date" :value="old('effective_from', optional($activeBank?->effective_from)->toDateString() ?? '')" />
                            </div>
                            <p class="ef-hint mt-3 mb-0">Optional — leave blank to save without bank details. Saving a new account keeps the previous one as history.</p>
                        </div>
                    </section>
                @endif

                @if($customFields->isNotEmpty())
                    <section class="{{ $paneClass('custom') }}" {!! $paneAttrs('custom') !!}>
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

        @if($hasHoursPay)
            <section class="ef-hp-wrap ef-pane" id="hoursAndPaySection" role="tabpanel" aria-labelledby="ef-tab-pay" data-ef-pane="pay" data-hp="hours">
                <div class="card ef-hp-head">
                    <div class="ef-hp-title">
                        <span class="ef-ico"><x-i name="wallet" :size="18" /></span>
                        <div>
                            <h2 id="efHpHeading">{{ __('Working hours & salary') }}</h2>
                            <p>{{ __('Each card below has its own save button.') }}</p>
                        </div>
                    </div>
                    <div class="ef-subtabs" role="tablist" aria-label="{{ __('Working hours & salary') }}">
                        @foreach([['hours', __('Working hours'), 'clock'], ['shift', __('Day and night'), 'cal'], ['salary', __('Salary'), 'wallet']] as $sub)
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

        <div class="ef-bar">
            <div class="ef-step">
                <button type="button" class="btn" data-ef-step="-1" disabled><x-i name="back" :size="15" />{{ __('Previous') }}</button>
                <span class="ef-count"><b data-ef-index>1</b> / {{ count($sections) }}</span>
                <button type="button" class="btn" data-ef-step="1">{{ __('Next') }}<x-i name="right" :size="15" /></button>
            </div>
            <div class="ef-save">
                <span class="ef-dirty" data-ef-dirty hidden>{{ __('Unsaved changes') }}</span>
                <a class="btn" href="{{ $employee ? route('employees.show', $employee) : route('employees.index') }}">{{ __('Cancel') }}</a>
                <button class="btn pr" type="submit" form="employeeForm"><x-i name="check" :size="15" />{{ $employee ? __('Save changes') : __('Save employee') }}</button>
            </div>
        </div>
        </div>

        <aside class="card ef-rail">
            <section class="ef-person">
                <div class="ef-person-top">
                    <button type="button" class="att-zoom ef-thumb" @if($employee?->photograph_path) data-photo="{{ route('employees.photo', $employee) }}" @endif data-ef-avatar title="{{ __('Photograph') }}">
                        @if($employee)
                            <x-employee-avatar :employee="$employee" :size="60" />
                        @else
                            <span class="ef-blank"><x-i name="face" :size="24" /></span>
                        @endif
                    </button>
                    <div class="ef-person-copy">
                        <b data-ef-name data-blank="{{ __('New employee') }}">{{ $employee?->full_name ?: __('New employee') }}</b>
                        <small data-ef-code>{{ $employee?->employee_code }}</small>
                        <small data-ef-dept></small>
                    </div>
                </div>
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
            </section>

            <nav class="ef-tabs" role="tablist" aria-orientation="vertical" aria-label="{{ __('Sections') }}">
                <small class="ef-tabs-cap">{{ __('Sections') }}</small>
                @foreach($sections as $key => $section)
                    <button type="button" role="tab" id="ef-tab-{{ $key }}" class="ef-tab{{ $loop->first ? ' is-on' : '' }}"
                        data-ef-tab="{{ $key }}"
                        aria-controls="{{ $key === 'pay' ? 'hoursAndPaySection' : 'ef-pane-'.$key }}"
                        aria-selected="{{ $loop->first ? 'true' : 'false' }}"
                        tabindex="{{ $loop->first ? '0' : '-1' }}">
                        <span class="ef-tab-ico"><x-i :name="$section['icon']" :size="16" /></span>
                        <span class="ef-tab-copy"><b>{{ $section['label'] }}</b><small>{{ $section['hint'] }}</small></span>
                        <span class="ef-tab-state" data-ef-state aria-hidden="true"><x-i name="check" :size="11" /></span>
                    </button>
                @endforeach
            </nav>
            <p class="ef-rail-foot"><span><i class="is-done"></i>{{ __('Complete') }}</span><span><i class="is-missing"></i>{{ __('Needs input') }}</span></p>
        </aside>

        <div id="attView" class="att-view" hidden>
            <button type="button" class="att-view-x btn" data-close>{{ __('Close') }}</button>
            <img id="attViewImg" alt="Employee photo">
        </div>
    </div>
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
    const tabs = Array.from(studio.querySelectorAll('[data-ef-tab]'));
    const order = tabs.map((tab) => tab.dataset.efTab);
    const panes = {};
    studio.querySelectorAll('[data-ef-pane]').forEach((pane) => { panes[pane.dataset.efPane] = pane; });
    const tabFor = (key) => tabs[order.indexOf(key)];
    const payPane = panes.pay || null;
    const errorPanes = new Set();
    const dirtyPanes = new Set();
    let tracking = false;
    let revealing = false;

    function fieldsOf(pane) {
        return Array.from(pane.querySelectorAll('input[name], select[name], textarea[name]'))
            .filter((field) => field.type !== 'hidden' || field._flatpickr);
    }

    function isRequired(field) {
        if (field.disabled) return false;
        const alt = field._flatpickr && field._flatpickr.altInput;
        return field.required || Boolean(alt && alt.required);
    }

    function paintState(key) {
        const tab = tabFor(key);
        const pane = panes[key];
        if (!tab || !pane || key === 'pay') return;
        const required = fieldsOf(pane).filter(isRequired);
        const missing = required.some((field) => String(field.value || '').trim() === '');
        const invalid = errorPanes.has(key) || Boolean(pane.querySelector('.is-invalid'));
        tab.classList.toggle('has-error', invalid);
        tab.classList.toggle('is-missing', !invalid && missing);
        tab.classList.toggle('is-done', !invalid && !missing && required.length > 0);
        tab.classList.toggle('is-dirty', dirtyPanes.has(key));
    }

    function paintPerson() {
        const name = ['first_name', 'middle_name', 'last_name']
            .map((id) => String(document.getElementById(id)?.value || '').trim())
            .filter(Boolean).join(' ');
        const nameBox = studio.querySelector('[data-ef-name]');
        nameBox.textContent = name || nameBox.dataset.blank;
        studio.querySelector('[data-ef-code]').textContent = String(codeInput.val() || '').trim();
        const dept = deptSelect[0];
        studio.querySelector('[data-ef-dept]').textContent = dept && dept.value ? dept.options[dept.selectedIndex].text : '';
    }

    function pickSub(sub) {
        if (!payPane || !['hours', 'shift', 'salary'].includes(sub)) return;
        payPane.dataset.hp = sub;
        payPane.querySelectorAll('[data-hp-tab]').forEach((button) => {
            const on = button.dataset.hpTab === sub;
            button.classList.toggle('is-on', on);
            button.setAttribute('aria-selected', on ? 'true' : 'false');
        });
    }

    function remember(key) {
        const hash = key === 'pay' && payPane && payPane.dataset.hp !== 'hours' ? 'pay-' + payPane.dataset.hp : key;
        if (window.location.hash !== '#' + hash) {
            window.history.replaceState(window.history.state, '', '#' + hash);
        }
    }

    function showPane(key, options) {
        if (!panes[key]) return;
        const opts = options || {};
        studio.dataset.efActive = key;
        order.forEach((name) => {
            const on = name === key;
            panes[name].classList.toggle('is-on', on);
            const tab = tabFor(name);
            tab.classList.toggle('is-on', on);
            tab.setAttribute('aria-selected', on ? 'true' : 'false');
            tab.tabIndex = on ? 0 : -1;
        });
        const index = order.indexOf(key);
        studio.querySelector('[data-ef-index]').textContent = index + 1;
        studio.querySelector('[data-ef-step="-1"]').disabled = index === 0;
        studio.querySelector('[data-ef-step="1"]').disabled = index === order.length - 1;

        const strip = tabFor(key).parentElement;
        if (strip.scrollWidth > strip.clientWidth + 2) {
            const tab = tabFor(key);
            strip.scrollTo({ left: tab.offsetLeft - strip.offsetLeft - 12, behavior: opts.quiet ? 'auto' : 'smooth' });
        }
        if (opts.focus) tabFor(key).focus({ preventScroll: true });
        if (!opts.quiet) {
            remember(key);
            const stage = studio.querySelector('.ef-stage');
            const stripH = getComputedStyle(strip).position === 'sticky' ? strip.offsetHeight + 12 : 0;
            const limit = topBarSpace() + stripH;
            const top = stage.getBoundingClientRect().top;
            if (top < limit - 4) window.scrollTo({ top: Math.max(0, window.scrollY + top - limit), behavior: 'smooth' });
        }
    }

    (JSON.parse(studio.dataset.efErrors || '[]')).forEach((errorKey) => {
        const bits = errorKey.split('.');
        const name = bits[0] + bits.slice(1).map((bit) => '[' + bit + ']').join('');
        const field = document.getElementById(name);
        const pane = field && field.closest('[data-ef-pane]');
        if (pane) {
            errorPanes.add(pane.dataset.efPane);
            field.classList.add('is-invalid');
        }
    });

    function fromHash() {
        const hash = window.location.hash.replace('#', '');
        if (hash === 'hoursAndPaySection') return 'pay';
        if (hash.indexOf('pay-') === 0) {
            pickSub(hash.slice(4));
            return 'pay';
        }
        return panes[hash] ? hash : null;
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

    showPane(order.find((key) => errorPanes.has(key)) || fromHash() || 'identity', { quiet: true });
    window.addEventListener('hashchange', () => {
        const key = fromHash();
        if (key) showPane(key, { quiet: true });
    });

    studio.addEventListener('click', (event) => {
        const tab = event.target.closest('[data-ef-tab]');
        if (tab) showPane(tab.dataset.efTab);
        const step = event.target.closest('[data-ef-step]');
        if (step) showPane(order[order.indexOf(studio.dataset.efActive) + Number(step.dataset.efStep)]);
        const sub = event.target.closest('[data-hp-tab]');
        if (sub) {
            pickSub(sub.dataset.hpTab);
            remember('pay');
        }
    });

    studio.querySelector('.ef-tabs').addEventListener('keydown', (event) => {
        const index = order.indexOf(studio.dataset.efActive);
        const moves = { ArrowDown: index + 1, ArrowRight: index + 1, ArrowUp: index - 1, ArrowLeft: index - 1, Home: 0, End: order.length - 1 };
        if (!(event.key in moves)) return;
        event.preventDefault();
        showPane(order[(moves[event.key] + order.length) % order.length], { focus: true });
    });

    studio.addEventListener('invalid', (event) => {
        const pane = event.target.closest && event.target.closest('[data-ef-pane]');
        if (!pane || revealing) return;
        revealing = true;
        window.setTimeout(() => { revealing = false; }, 0);
        showPane(pane.dataset.efPane, { quiet: true });
        remember(pane.dataset.efPane);
    }, true);

    function onEdit(event) {
        const pane = event.target.closest('[data-ef-pane]');
        if (tracking && !suppressDeptChange) {
            studio.querySelector('[data-ef-dirty]').hidden = false;
            if (pane) dirtyPanes.add(pane.dataset.efPane);
            if (event.target.classList.contains('is-invalid') && event.target.id !== 'employee_code') {
                event.target.classList.remove('is-invalid');
                if (event.target._flatpickr && event.target._flatpickr.altInput) event.target._flatpickr.altInput.classList.remove('is-invalid');
            }
            if (pane) errorPanes.delete(pane.dataset.efPane);
        }
        window.setTimeout(() => {
            order.forEach(paintState);
            paintPerson();
        }, 0);
    }
    form.on('input change', onEdit);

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
            studio.querySelector('[data-ef-dirty]').hidden = false;
        });
    }

    $(function () {
        window.setTimeout(() => {
            studio.querySelectorAll('#employeeForm .is-invalid').forEach((field) => {
                if (field._flatpickr && field._flatpickr.altInput) field._flatpickr.altInput.classList.add('is-invalid');
            });
            order.forEach(paintState);
            paintPerson();
            tracking = true;
        }, 0);
    });

    form.on('submit', function (e) {
        if (form.data('code-verified-submit')) return;
        const raw = String(codeInput.val() || '').trim();
        if (codeBlocked) {
            e.preventDefault();
            showPane('identity', { quiet: true });
            paintState('identity');
            codeInput.trigger('focus');
            if (window.toast) window.toast(codeStatus.text() || @json(__('Employee ID is already assigned to another employee.')), 'er');
            return;
        }
        if (raw !== '' && raw !== verifiedCode) {
            e.preventDefault();
            window.clearTimeout(codeTimer);
            runCodeCheck(function (ok) {
                if (!ok) {
                    showPane('identity', { quiet: true });
                    paintState('identity');
                    codeInput.trigger('focus');
                    if (window.toast) window.toast(codeStatus.text() || @json(__('Employee ID is already assigned to another employee.')), 'er');
                    return;
                }
                form.data('code-verified-submit', true);
                form.trigger('submit');
            });
        }
    });
})(jQuery);
</script>
@if($employee && ! empty($hoursPayDetail))
    @include('operations.hours-pay._detail-script')
@endif
@endpush
