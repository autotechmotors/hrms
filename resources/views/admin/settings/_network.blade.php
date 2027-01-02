<div class="st-days">
    <label class="form-label">{{ __('Terminal public IPs (Multi-WAN)') }}</label>
    <input type="hidden" name="hikvision_public_ips_present" value="1">
    <div id="stPublicIps" style="display:grid;gap:8px;max-width:460px">
        @forelse($publicIps as $idx => $ip)
            <div class="st-ip-row" style="display:flex;gap:8px;align-items:center">
                <input class="form-control" type="text" name="hikvision_public_ips[]" value="{{ $ip }}" placeholder="e.g. 103.84.105.236" inputmode="decimal" aria-label="{{ __('Public IP') }}">
                @if($activePublicIp !== '' && $activePublicIp === $ip)
                    <span class="b ok">{{ __('Active') }}</span>
                @endif
                <button class="btn sm" type="button" data-remove-ip aria-label="{{ __('Remove') }}">&times;</button>
            </div>
        @empty
            <div class="st-ip-row" style="display:flex;gap:8px;align-items:center">
                <input class="form-control" type="text" name="hikvision_public_ips[]" value="" placeholder="e.g. 103.84.105.236" inputmode="decimal" aria-label="{{ __('Public IP') }}">
                <button class="btn sm" type="button" data-remove-ip aria-label="{{ __('Remove') }}">&times;</button>
            </div>
        @endforelse
    </div>
    @if($errors->has('hikvision_public_ips.*') || $errors->has('hikvision_public_ips'))
        <p class="form-text" style="color:var(--danger, #dc2626)">{{ $errors->first('hikvision_public_ips.*') ?: $errors->first('hikvision_public_ips') }}</p>
    @endif
    <div style="margin-top:8px">
        <button class="btn sm" type="button" id="stAddPublicIp">+ {{ __('Add public IP') }}</button>
    </div>
    <p class="form-text">
        {{ __('Add all office WAN public IPs that forward ports 18080 (IN) / 18081 (OUT) to your face terminals. HRMS automatically tries every saved IP and fails over when your ISP switches.') }}
        @if($envPublicIp !== '')
            {{ __('Fallback .env IP:') }} <code>{{ $envPublicIp }}</code>
        @endif
    </p>
</div>
