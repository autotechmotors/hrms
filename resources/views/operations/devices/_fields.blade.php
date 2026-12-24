@php
    $current = $device ?? null;
    $field = function (string $name, mixed $fallback = '') use ($current, $bindOld) {
        $stored = $current?->{$name} ?? $fallback;

        return $bindOld ? old($name, $stored) : $stored;
    };
    $machineRole = ($current?->gate_kind ?? 'attendance') === 'gate'
        ? 'gate'
        : (in_array($current?->punch_role, ['in', 'out', 'enroll'], true) ? $current->punch_role : 'attendance');
    $machineRole = $bindOld ? old('gate_kind', $machineRole) : $machineRole;
@endphp
<div class="dv-form">
    <section class="dv-form-sec">
        <h4>{{ __('Terminal') }}</h4>
        <div class="dv-fields">
            <label class="dv-span">{{ __('Name') }}
                <input class="in" name="name" value="{{ $field('name') }}" required maxlength="120" autocomplete="off">
            </label>
            <label>{{ __('Place') }}
                <input class="in" name="place" value="{{ $field('place') }}" maxlength="120" placeholder="{{ __('Main gate') }}">
            </label>
            <label>{{ __('Machine role') }}
                <select class="in" name="gate_kind" data-native required>
                    @foreach (['attendance' => 'Attendance, either door', 'in' => 'IN machine', 'out' => 'OUT machine', 'enroll' => 'Enrollment only', 'gate' => 'Gate OUT (pass only)'] as $kind => $label)
                        <option value="{{ $kind }}" @selected($machineRole === $kind)>{{ __($label) }}</option>
                    @endforeach
                </select>
            </label>
        </div>
    </section>
    <section class="dv-form-sec">
        <h4>{{ __('Connection') }}</h4>
        <p class="dv-form-hint">{{ __('Register ID starts with HIK. Office IP is the address the scan reports. Port 80 is the usual terminal port.') }}</p>
        <div class="dv-fields">
            <label>{{ __('Register ID') }}
                <input class="in" name="register_id" value="{{ $field('register_id') }}" required maxlength="64" placeholder="HIK1921681156" autocomplete="off">
            </label>
            <label>{{ __('Office IP') }}
                <input class="in" name="lan_ip" value="{{ $field('lan_ip') }}" required placeholder="192.168.1.156" maxlength="45" inputmode="decimal">
            </label>
            <label>{{ __('IP address') }}
                <input class="in" name="ip_address" value="{{ $field('ip_address') }}" placeholder="{{ __('Public address, if the server dials one') }}" maxlength="45">
            </label>
            <label>{{ __('Port') }}
                <input class="in" name="port" value="{{ $field('port', 80) }}" placeholder="80" inputmode="numeric" maxlength="5">
            </label>
            <label>{{ __('Username') }}
                <input class="in" name="username" value="{{ $field('username') }}" required maxlength="64" autocomplete="off">
            </label>
            <label>{{ __('Password') }}
                <input class="in" type="password" name="password" value="" maxlength="64" autocomplete="new-password" @required(! $current) placeholder="{{ $current && $current->password ? __('Saved. Leave blank to keep it.') : __('Terminal password') }}">
            </label>
        </div>
    </section>
</div>
