@php
    $selectedMap = array_flip($selectedIds ?? []);
    $selfOnly = $selfOnly ?? false;
    $showBank = $people->isNotEmpty() && is_array($people->first()->getAttribute('slip_bank'));
@endphp

@if($people->isEmpty())
    <div class="ss-empty-box">
        <p>{{ __('No matching employees found for this department and filter.') }}</p>
    </div>
@else
    <div class="ss-people-bar">
        @unless($selfOnly)
            <label class="ss-check-all">
                <input type="checkbox" id="ssPickAll">
                <span>{{ __('Select all') }}</span>
            </label>
            <button class="btn sm" type="button" id="ssPickReady">{{ __('With salary only') }}</button>
            <button class="btn sm" type="button" id="ssPickNone">{{ __('Clear') }}</button>
        @endunless
        <span class="ss-bar-spacer"></span>
        <b class="ss-count-pill" id="ssSelectedCount">{{ count($selectedIds ?? []) }} {{ __('selected') }}</b>
    </div>

    <div class="tw ss-people-scroll">
        <table class="ss-pick-table">
            <thead>
            <tr>
                <th style="width:36px"></th>
                <th>{{ __('Code') }}</th>
                <th>{{ __('Employee') }}</th>
                <th>{{ __('Department') }}</th>
                <th>{{ __('Type') }}</th>
                <th>{{ __('Source') }}</th>
                @if($showBank)
                    <th>{{ __('Bank') }}</th>
                @endif
            </tr>
            </thead>
            <tbody>
            @foreach($people as $person)
                @php
                    $src = (string) ($person->getAttribute('slip_source') ?? 'none');
                    $isChecked = isset($selectedMap[(int) $person->id]);
                    $badgeClass = match ($src) {
                        'approved' => 'ok',
                        'pending' => 'wn',
                        'master' => 'info',
                        default => 'mu',
                    };
                    $badgeText = match ($src) {
                        'approved' => __('Approved sheet'),
                        'pending' => __('Pending sheet'),
                        'master' => __('Salary master'),
                        default => __('No data'),
                    };
                    $roleText = $person->role?->name ?: ($person->employeeType?->name ?: '');
                @endphp
                <tr class="ss-pick-row" data-employee-id="{{ $person->id }}" data-source="{{ $src }}">
                    <td>
                        <input
                            class="ss-emp-check"
                            type="checkbox"
                            name="employee_ids[]"
                            value="{{ $person->id }}"
                            @checked($isChecked)
                            @disabled($selfOnly)
                        >
                    </td>
                    <td><b>{{ $person->employee_code }}</b></td>
                    <td>
                        <div class="ss-emp-name">
                            <span>{{ $person->full_name }}</span>
                            @if($roleText !== '')
                                <small>{{ $roleText }}</small>
                            @endif
                        </div>
                    </td>
                    <td>{{ $person->department?->name ?: '—' }}</td>
                    <td>
                        <span class="sg-type-pill {{ $person->isPieceSalary() ? 'is-piece' : 'is-hours' }}">
                            {{ $person->isPieceSalary() ? __('Piece') : __('Hours') }}
                        </span>
                    </td>
                    <td>
                        <span class="ss-src-badge is-{{ $badgeClass }}">{{ $badgeText }}</span>
                    </td>
                    @if($showBank)
                        @php $bank = $person->getAttribute('slip_bank'); @endphp
                        <td>
                            @if($bank['has_bank'])
                                <div class="ss-emp-name">
                                    <span>{{ $bank['bank_name'] ?: $bank['ifsc'] }}</span>
                                    <small>{{ $bank['account_masked'] }}@if(filled($bank['ifsc'])) · {{ $bank['ifsc'] }}@endif</small>
                                </div>
                            @else
                                <span class="ss-src-badge is-wn">{{ __('No bank') }}</span>
                            @endif
                        </td>
                    @endif
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif
