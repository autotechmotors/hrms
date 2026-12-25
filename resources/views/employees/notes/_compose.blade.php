@php
    $departments = $compose['departments'] ?? collect();
    $roles = $compose['roles'] ?? collect();
    $employees = $compose['employees'] ?? collect();
    $oversight = $compose['oversight'] ?? collect();
    $allCount = (int) ($compose['all_count'] ?? 0);
    $preEmp = (int) ($preselectEmployeeId ?? 0);
    $preMatched = $preEmp > 0 && $employees->contains('id', $preEmp);
    $initialTarget = $preMatched ? 'employee' : 'all_team';
@endphp

<section class="card en-compose" id="enComposeCard" @if(! $preMatched) data-start-collapsed="1" @endif>
    <header class="en-compose-head">
        <div>
            <h3>{{ __('Send Important Note') }}</h3>
            <p>{{ __('Send announcements or instructions to employees assigned under you. Notes sent by Managers or Heads also notify Head & Owner automatically.') }}</p>
        </div>
        <button class="btn sm" type="button" id="enToggleCompose" aria-expanded="true">
            <x-i name="plus" :size="14" /> <span>{{ __('Hide form') }}</span>
        </button>
    </header>

    <form id="enComposeForm" class="en-compose-body" onsubmit="return false;">
        <input type="hidden" name="priority" id="enPriorityInput" value="important">
        <input type="hidden" name="target_type" id="enTargetTypeInput" value="{{ $initialTarget }}">

        <div class="en-compose-grid">
            <div class="en-field en-span-2">
                <label for="enTitle">{{ __('Note Title') }} <em>*</em></label>
                <input class="in" type="text" name="title" id="enTitle" maxlength="160" required placeholder="{{ __('e.g. Tomorrow shift timing update / Safety rule') }}">
            </div>

            <div class="en-field">
                <label>{{ __('Priority') }}</label>
                <div class="en-prio-group" role="radiogroup" aria-label="{{ __('Priority') }}">
                    <button type="button" class="en-prio-btn" data-prio="normal">{{ __('Normal') }}</button>
                    <button type="button" class="en-prio-btn is-important is-on" data-prio="important">{{ __('Important') }}</button>
                    <button type="button" class="en-prio-btn is-urgent" data-prio="urgent">{{ __('Urgent') }}</button>
                </div>
            </div>
        </div>

        <div class="en-field">
            <label for="enBody">{{ __('Message / Instructions') }} <em>*</em></label>
            <textarea class="in en-textarea" name="body" id="enBody" rows="3" maxlength="4000" required placeholder="{{ __('Write the complete instruction or note for your team…') }}"></textarea>
        </div>

        <div class="en-target-box">
            <label class="en-target-lbl">{{ __('Send To (Within Your Reporting Tree Only)') }}</label>
            <div class="en-target-tabs">
                <button type="button" class="en-tbtn {{ $initialTarget === 'all_team' ? 'is-on' : '' }}" data-target="all_team">
                    {{ __('All My Team') }} <span class="en-tcount">{{ $allCount }}</span>
                </button>
                @if($departments->isNotEmpty())
                    <button type="button" class="en-tbtn {{ $initialTarget === 'department' ? 'is-on' : '' }}" data-target="department">
                        {{ __('Department') }} <span class="en-tcount">{{ $departments->count() }}</span>
                    </button>
                @endif
                @if($roles->isNotEmpty())
                    <button type="button" class="en-tbtn {{ $initialTarget === 'role' ? 'is-on' : '' }}" data-target="role">
                        {{ __('Role') }} <span class="en-tcount">{{ $roles->count() }}</span>
                    </button>
                @endif
                <button type="button" class="en-tbtn {{ $initialTarget === 'employee' ? 'is-on' : '' }}" data-target="employee">
                    {{ __('Specific Employees') }} <span class="en-tcount">{{ $employees->count() }}</span>
                </button>
            </div>

            <div class="en-target-pane" data-pane="all_team" @if($initialTarget !== 'all_team') hidden @endif>
                <p class="en-pane-hint">{{ __('All :count active employees assigned under you across every sub-level will receive this note and notification.', ['count' => $allCount]) }}</p>
            </div>

            @if($departments->isNotEmpty())
                <div class="en-target-pane" data-pane="department" @if($initialTarget !== 'department') hidden @endif>
                    <label for="enDeptSelect">{{ __('Select Departments under you') }}</label>
                    <select class="in en-select" id="enDeptSelect" name="department_ids[]" multiple data-search data-placeholder="{{ __('Pick one or more departments') }}">
                        @foreach($departments as $dept)
                            <option value="{{ $dept['id'] }}" data-count="{{ $dept['count'] }}">{{ $dept['name'] }} ({{ $dept['count'] }} {{ $dept['count'] === 1 ? 'person' : 'people' }})</option>
                        @endforeach
                    </select>
                </div>
            @endif

            @if($roles->isNotEmpty())
                <div class="en-target-pane" data-pane="role" @if($initialTarget !== 'role') hidden @endif>
                    <label for="enRoleSelect">{{ __('Select Roles under you') }}</label>
                    <select class="in en-select" id="enRoleSelect" name="role_ids[]" multiple data-search data-placeholder="{{ __('Pick one or more roles') }}">
                        @foreach($roles as $role)
                            <option value="{{ $role['id'] }}" data-count="{{ $role['count'] }}">{{ $role['name'] }} ({{ $role['count'] }} {{ $role['count'] === 1 ? 'person' : 'people' }})</option>
                        @endforeach
                    </select>
                </div>
            @endif

            <div class="en-target-pane" data-pane="employee" @if($initialTarget !== 'employee') hidden @endif>
                <label for="enEmpSelect">{{ __('Select Employees under you') }}</label>
                <select class="in en-select" id="enEmpSelect" name="employee_ids[]" multiple data-search data-placeholder="{{ __('Search name or employee code…') }}">
                    @foreach($employees as $emp)
                        <option value="{{ $emp['id'] }}" @selected($preMatched && $emp['id'] === $preEmp)>{{ $emp['code'] }} · {{ $emp['name'] }} ({{ $emp['department'] }} · {{ $emp['role'] }})</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="en-compose-foot">
            <div class="en-compose-meta">
                <label class="en-pin-check">
                    <input type="checkbox" name="is_pinned" id="enPinCheck" value="1">
                    <span>{{ __('Pin note to top') }}</span>
                </label>
                <span class="en-delivery-info" id="enDeliveryPreview" data-all-count="{{ $allCount }}">
                    {{ __('Ready to send') }}
                </span>
                @if($oversight->isNotEmpty())
                    <span class="en-oversight-info">
                        <x-i name="shield" :size="13" />
                        {{ __('Also notifies upper leads:') }}
                        <b>{{ $oversight->take(4)->map(fn ($u) => $u['name'].' ('.$u['role'].')')->implode(', ') }}{{ $oversight->count() > 4 ? ' +' . ($oversight->count() - 4) . ' more' : '' }}</b>
                    </span>
                @endif
            </div>
            <button class="btn pr en-send-btn" type="submit" id="enSendBtn">
                <x-i name="mail" :size="15" /> {{ __('Send Note') }}
            </button>
        </div>
    </form>
</section>
