<div id="dvDeviceBoard">
<div id="dvList" data-live-devices>
    @if ($devices->isEmpty())
        <div class="dv-empty">
            <span class="dv-mark lg"><x-i name="cpu" :size="26" /></span>
            <h4>{{ __('No devices yet') }}</h4>
            <p>{{ __('Add the first Hikvision terminal, then open it to enroll people.') }}</p>
            @if ($canEdit)
                <button class="btn pr" type="button" data-bs-toggle="modal" data-bs-target="#addDeviceModal">
                    <x-i name="plus" :size="14" />{{ __('Add device') }}
                </button>
            @endif
        </div>
    @else
        <div class="dv-grid">
            @foreach ($devices as $device)
                @php
                    $statusClass = $device->status === 'online' ? 'ok' : ($device->status === 'offline' ? 'er' : 'wn');
                    $roleKey = $device->isGate()
                        ? 'gate'
                        : (in_array($device->punch_role, ['in', 'out', 'enroll'], true) ? $device->punch_role : 'attendance');
                @endphp
                <article class="dv-tile" data-device-id="{{ $device->id }}" data-device-role="{{ $device->punch_role }}" @if($device->isHikvision()) data-device-stats="{{ route('devices.stats', $device) }}" @endif>
                    <div class="dv-tile-main">
                        <span class="dv-mark sm"><x-i name="cpu" :size="18" /></span>
                        <div class="dv-tile-copy">
                            <div class="dv-tile-top">
                                <h4>{{ $device->name }}</h4>
                                <span class="b {{ $statusClass }}" data-device-badge>{{ __(ucfirst($device->status ?: 'unknown')) }}</span>
                                <span class="b">{{ __($device->roleLabel()) }}</span>
                            </div>
                            <p>{{ $device->place ?: __('No place') }} · {{ $device->brandLabel() }} · {{ __('Port') }} {{ $device->port ?: 80 }}</p>
                            @if ($device->isHikvision())
                                <div class="dv-live-counts" data-device-counts>
                                    <span class="dv-count-chip"><em>{{ __('Machine users') }}</em> <b data-count="users">…</b></span>
                                    <span class="dv-count-chip"><em>{{ __('Faces') }}</em> <b data-count="faces">…</b></span>
                                    <span class="dv-count-chip"><em>{{ __('Fingers') }}</em> <b data-count="fingers">…</b></span>
                                    <span class="dv-count-chip is-muted"><em>{{ __('HRMS') }}</em> <b>{{ $device->users_count }}</b></span>
                                </div>
                            @endif
                            <div class="dv-tile-meta">
                                <span>{{ $device->users_count }} {{ __('enrolled in HRMS') }}</span>
                                <span>{{ __('Register ID') }} {{ $device->register_id ?: '—' }}</span>
                                <span>{{ __('Office IP') }} {{ $device->lan_ip ?: '—' }}</span>
                                <span data-device-checked>{{ \App\Support\Clock::dateTime($device->last_checked_at) }}</span>
                            </div>
                        </div>
                    </div>
                    <div class="dv-tile-ops">
                        <button class="btn sm" type="button" data-device-view
                            data-name="{{ $device->name }}"
                            data-place="{{ $device->place }}"
                            data-role="{{ $device->roleLabel() }}"
                            data-role-key="{{ $roleKey }}"
                            data-status="{{ $device->status }}"
                            data-register="{{ $device->register_id }}"
                            data-lan="{{ $device->lan_ip }}"
                            data-ip="{{ $device->ip_address }}"
                            data-port="{{ $device->port ?: 80 }}"
                            data-username="{{ $device->username }}"
                            data-password="{{ $device->password ? '1' : '0' }}"
                            data-show="{{ route('devices.show', $device) }}"
                            data-edit="#editDevice{{ $device->id }}">
                            <x-i name="eye" :size="14" />{{ __('View') }}
                        </button>
                        @if ($canEdit)
                            <button class="btn sm" type="button" data-bs-toggle="modal" data-bs-target="#editDevice{{ $device->id }}">
                                <x-i name="pen" :size="14" />{{ __('Edit') }}
                            </button>
                            <form method="post" action="{{ route('devices.sync', $device) }}" data-sync="1" data-confirm="{{ __('Read everyone on this terminal into HRMS and copy them onto the other terminals? This can take several minutes.') }}">
                                @csrf
                                <button class="btn sm" type="submit"><x-i name="reset" :size="14" />{{ __('Sync') }}</button>
                            </form>
                            <button class="btn sm dv-danger" type="button" data-device-delete data-url="{{ route('devices.destroy', $device) }}" data-name="{{ $device->name }}">
                                <x-i name="trash" :size="14" />{{ __('Delete') }}
                            </button>
                        @endif
                    </div>
                </article>
            @endforeach
        </div>
    @endif
</div>

@if ($canEdit)
    <div id="dvDeviceModals">
        <div class="modal fade" id="addDeviceModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-scrollable">
                <form class="modal-content dv-device-form" method="post" action="{{ route('devices.store') }}">
                    @csrf
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title">{{ __('Add device') }}</h5>
                            <p class="dv-modal-lead">{{ __('Name the terminal and enter the connection it uses.') }}</p>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        @include('operations.devices._fields', ['device' => null, 'bindOld' => false])
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button class="btn pr" type="submit">{{ __('Add device') }}</button>
                    </div>
                </form>
            </div>
        </div>

        @foreach ($devices as $device)
            <div class="modal fade" id="editDevice{{ $device->id }}" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-scrollable">
                    <form class="modal-content dv-device-form" method="post" action="{{ route('devices.update', $device) }}">
                        @csrf
                        @method('put')
                        <div class="modal-header">
                            <div>
                                <h5 class="modal-title">{{ __('Edit device') }}</h5>
                                <p class="dv-modal-lead">{{ $device->name }}</p>
                            </div>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                        </div>
                        <div class="modal-body">
                            @include('operations.devices._fields', ['device' => $device, 'bindOld' => false])
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                            <button class="btn pr" type="submit">{{ __('Save changes') }}</button>
                        </div>
                    </form>
                </div>
            </div>
        @endforeach
    </div>
@endif

<div class="modal fade" id="viewDeviceModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title">{{ __('View device') }}</h5>
                    <p class="dv-modal-lead" id="viewDeviceLead">—</p>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
            </div>
            <div class="modal-body">
                <div class="dv-form dv-facts">
                    <section class="dv-form-sec">
                        <h4>{{ __('Terminal') }}</h4>
                        <div class="dv-fact-grid">
                            <div><span>{{ __('Name') }}</span><b data-view="name">—</b></div>
                            <div><span>{{ __('Place') }}</span><b data-view="place">—</b></div>
                            <div><span>{{ __('Machine role') }}</span><b data-view="role">—</b></div>
                            <div><span>{{ __('Status') }}</span><b data-view="status">—</b></div>
                        </div>
                    </section>
                    <section class="dv-form-sec">
                        <h4>{{ __('Connection') }}</h4>
                        <div class="dv-fact-grid">
                            <div><span>{{ __('Register ID') }}</span><b data-view="register">—</b></div>
                            <div><span>{{ __('Office IP') }}</span><b data-view="lan">—</b></div>
                            <div><span>{{ __('IP address') }}</span><b data-view="ip">—</b></div>
                            <div><span>{{ __('Port') }}</span><b data-view="port">—</b></div>
                            <div><span>{{ __('Username') }}</span><b data-view="username">—</b></div>
                            <div><span>{{ __('Password') }}</span><b data-view="password">—</b></div>
                        </div>
                    </section>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Close') }}</button>
                @if ($canEdit)
                    <button type="button" class="btn" id="viewDeviceEdit"><x-i name="pen" :size="14" />{{ __('Edit') }}</button>
                @endif
                <a class="btn pr" id="viewDevicePeople" href="{{ route('devices.index') }}">{{ __('People on this device') }}</a>
            </div>
        </div>
    </div>
</div>
</div>
