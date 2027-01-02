<x-flag-switch
    name="block_inactive_enabled"
    :label="__('Turn this rule on')"
    hint="Off means nobody is auto-suspended on the IN device."
    :checked="$setting->block_inactive_enabled"
/>
<div class="st-days">
    <x-text-field
        name="block_inactive_days"
        :label="__('Days without in / out')"
        type="number"
        :value="old('block_inactive_days', $setting->block_inactive_days)"
        required
    />
    <p class="form-text">Calendar days including today with no IN or OUT. This switches off IN access on the device. Turn IN back On on Employees to open it. The Blocked switch on that list stays separate.</p>
</div>
<ul class="st-notes">
    <li>Any IN or OUT in the selected number of days keeps IN open. For example, on 2 January, five days covers 29 December through 2 January. New employees get the saved number of days from joining. Reopening IN gives them that many full days after the reopening date. OUT is unchanged.</li>
    <li>Saving while the rule is on suspends everyone already over their limit. The scheduled job does the same once each day.</li>
    <li>Super Admin and HR Admin stay open on the IN device even when they have no punches.</li>
</ul>
