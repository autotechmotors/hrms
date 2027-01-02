<div class="st-days">
    <x-text-field
        name="out_inactive_minutes"
        :label="__('Minutes before out')"
        type="number"
        :value="old('out_inactive_minutes', $setting->out_inactive_minutes)"
        required
        min="0"
        max="240"
    />
    <p class="form-text">After the morning IN, that person stays blocked on the OUT device until this many minutes before the shift end. Shift end 6:00 and 5 minutes opens OUT at 5:55. An approved gate pass opens OUT this many minutes before the pass out time. A pass approved inside that window opens OUT at once. Company work still counts in pay. Personal work outside the break does not.</p>
</div>
@if($canManageOutLock)
    <div class="rl-rule" id="stOutLock">
        <span class="rl-k">{{ __('Pause OUT lock') }}</span>
        <label class="rl-switch" for="out_lock_paused-switch">
            <input type="checkbox" id="out_lock_paused-switch" value="1" @checked($setting->out_lock_paused) data-rl-switch data-on="{{ __('On') }}" data-off="{{ __('Off') }}">
            <span class="rl-ui"></span>
            <span class="rl-txt">{{ $setting->out_lock_paused ? __('On') : __('Off') }}</span>
        </label>
        <p>{{ __('This switch takes effect immediately. While paused, an IN punch leaves OUT open. Turn off the pause to restore the lock for everyone or one employee. Manual restrictions stay in place.') }}</p>
        <div class="st-out-lock-list" id="stOutLockList" @if($outLockEnforced->isEmpty()) hidden @endif>
            <p>{{ __('OUT lock is on for these people. Everyone else stays paused.') }}</p>
            <ul>
                @foreach($outLockEnforced as $person)
                    <li>
                        <span>{{ $person->employee_code }} — {{ $person->full_name }}</span>
                        <button class="btn sm" type="button" data-out-lock-restore="{{ $person->id }}">{{ __('Pause again') }}</button>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
@endif
