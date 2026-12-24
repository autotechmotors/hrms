@php
    $role = $device->roleLabel();
    $port = $device->port ?: 80;
@endphp
<div class="dv-form dv-facts">
    <section class="dv-form-sec">
        <h4>{{ __('Terminal') }}</h4>
        <div class="dv-fact-grid">
            <div>
                <span>{{ __('Name') }}</span>
                <b>{{ $device->name }}</b>
            </div>
            <div>
                <span>{{ __('Place') }}</span>
                <b>{{ $device->place ?: '—' }}</b>
            </div>
            <div>
                <span>{{ __('Machine role') }}</span>
                <b>{{ __($role) }}</b>
            </div>
            <div>
                <span>{{ __('Status') }}</span>
                <b>{{ __(ucfirst($device->status ?: 'unknown')) }}</b>
            </div>
        </div>
    </section>
    <section class="dv-form-sec">
        <h4>{{ __('Connection') }}</h4>
        <div class="dv-fact-grid">
            <div>
                <span>{{ __('Register ID') }}</span>
                <b>{{ $device->register_id ?: '—' }}</b>
            </div>
            <div>
                <span>{{ __('Office IP') }}</span>
                <b>{{ $device->lan_ip ?: '—' }}</b>
            </div>
            <div>
                <span>{{ __('IP address') }}</span>
                <b>{{ $device->ip_address ?: '—' }}</b>
            </div>
            <div>
                <span>{{ __('Port') }}</span>
                <b>{{ $port }}</b>
            </div>
            <div>
                <span>{{ __('Username') }}</span>
                <b>{{ $device->username ?: $device->terminalUsername() }}</b>
            </div>
            <div>
                <span>{{ __('Password') }}</span>
                <b>{{ $device->password ? __('Saved') : __('Not saved') }}</b>
            </div>
        </div>
    </section>
</div>
