<input type="hidden" name="holiday_sandwich_present" value="1">
<x-flag-switch
    name="holiday_sandwich_enabled"
    :label="__('Holiday Sandwich Rule')"
    hint="When ON, if an employee is Absent on both the working day before and the working day after a holiday or weekly off block, the intervening holiday/off days are treated as unpaid cutoff."
    :checked="(bool) ($attendanceRule->holiday_sandwich_enabled ?? true)"
/>
@php $holidayShiftWindows = $setting->holidayShiftWindows(); @endphp
<div class="st-days">
    <label class="form-label">{{ __('Default holiday shift timings') }}</label>
    <div class="st-shift-grid">
        <div class="st-shift-box">
            <small>{{ __('Day shift (default 08:00 AM – 07:00 PM)') }}</small>
            <div class="st-shift-row">
                <label>
                    <span>{{ __('Start time') }}</span>
                    <input class="form-control" type="time" name="holiday_day_start" value="{{ old('holiday_day_start', $holidayShiftWindows['day']['start']) }}" required>
                </label>
                <label>
                    <span>{{ __('End time') }}</span>
                    <input class="form-control" type="time" name="holiday_day_end" value="{{ old('holiday_day_end', $holidayShiftWindows['day']['end']) }}" required>
                </label>
            </div>
        </div>
        <div class="st-shift-box">
            <small>{{ __('Night shift (default 08:00 PM – 07:00 AM)') }}</small>
            <div class="st-shift-row">
                <label>
                    <span>{{ __('Start time') }}</span>
                    <input class="form-control" type="time" name="holiday_night_start" value="{{ old('holiday_night_start', $holidayShiftWindows['night']['start']) }}" required>
                </label>
                <label>
                    <span>{{ __('End time') }}</span>
                    <input class="form-control" type="time" name="holiday_night_end" value="{{ old('holiday_night_end', $holidayShiftWindows['night']['end']) }}" required>
                </label>
            </div>
        </div>
    </div>
    <p class="form-text">{{ __('Used to auto-fill Day Shift and Night Shift start & end times when creating a Full Day or Half Day holiday. Half Day automatically fills the Start Time from these defaults and keeps both editable.') }}</p>
</div>
<aside class="st-return-note">
    <b>{{ __('Sunday pay on a Monday return') }}</b>
    <p class="form-text">{{ __('This separate rule applies even when the sandwich rule is off. If someone returns on Monday after no attendance from Monday through Sunday, that Sunday is unpaid. A punch, worked minutes or approved paid leave during the week prevents this cutoff.') }}</p>
</aside>
