@extends('layouts.app')
@section('title', __('Devices'))
@section('content')
    @php
        $pc = $localPc ?? ['available' => false];
        $showPc = $canEdit && ($pc['available'] ?? false);
        $autoOn = (bool) ($pc['autostart'] ?? false);
        $hikvisionDevices = $devices->filter(fn ($d) => $d->isHikvision())->values();
        $defaultSource = $hikvisionDevices->first(fn ($d) => $d->punch_role === \App\Models\Device::ROLE_IN) ?? $hikvisionDevices->first();
        $defaultTarget = $hikvisionDevices->first(fn ($d) => $d->punch_role === \App\Models\Device::ROLE_OUT && (! $defaultSource || $d->id !== $defaultSource->id))
            ?? $hikvisionDevices->first(fn ($d) => ! $defaultSource || $d->id !== $defaultSource->id);
    @endphp

    <div class="ph">
        <div>
            <h1>{{ __('Devices') }}</h1>
            <p>Register Hikvision terminals, enroll people, and keep attendance punches in HRMS.</p>
        </div>
        @if ($canEdit)
            <div class="ac">
                <button class="btn pr" type="button" data-bs-toggle="modal" data-bs-target="#addDeviceModal">
                    <x-i name="plus" :size="14" />Add device
                </button>
            </div>
        @endif
    </div>

    @include('operations.errors')

    <div class="dv-page">
        <section class="card dv-overview">
            <div class="dv-overview-top">
                <div class="dv-overview-title">
                    <span class="dv-mark"><x-i name="cpu" :size="22" /></span>
                    <div>
                        <div class="dv-overview-badges">
                            <span class="b ac">Hikvision</span>
                        </div>
                        <h2>{{ __('Attendance device hub') }}</h2>
                        <p>{{ $devices->count() }} {{ \Illuminate\Support\Str::plural('terminal', $devices->count()) }} · Register ID {{ config('devices.register_id') }}</p>
                    </div>
                </div>
            </div>
            <div class="dv-kpis">
                <div class="dv-kpi">
                    <small>Devices</small>
                    <b>{{ $devices->count() }}</b>
                </div>
                <div class="dv-kpi">
                    <small>Enrolled people</small>
                    <b>{{ $enrolledCount }}</b>
                </div>
                <div class="dv-kpi">
                    <small>Live machine users</small>
                    <b id="dvLiveUsersTotal">{{ $hikvisionDevices->isEmpty() ? '—' : 'Checking...' }}</b>
                </div>
                <div class="dv-kpi">
                    <small>IN vs OUT gap</small>
                    <b id="dvLiveGap">{{ $hikvisionDevices->count() >= 2 ? 'Checking...' : '—' }}</b>
                </div>
            </div>
        </section>

        @if ($showPc)
            <section class="card dv-pc">
                <div class="dv-pc-head">
                    <div>
                        <div class="dv-pc-title">
                            <h3>{{ __('Local PC server') }}</h3>
                            <span class="b {{ $autoOn ? 'ok' : 'er' }}">{{ $autoOn ? 'Auto-start ON' : 'Auto-start OFF' }}</span>
                        </div>
                        <p>Background MySQL check and HRMS web — no daily CMD.</p>
                    </div>
                    <div class="dv-pc-actions">
                        @if (! $autoOn)
                            <form method="post" action="{{ route('devices.local-pc.enable') }}">
                                @csrf
                                <button class="btn pr" type="submit"><x-i name="set" :size="14" />Enable auto-start</button>
                            </form>
                        @else
                            <form method="post" action="{{ route('devices.local-pc.disable') }}" data-confirm="{{ __('Turn off PC login auto-start?') }}">
                                @csrf
                                <button class="btn" type="submit"><x-i name="minus" :size="14" />Disable auto-start</button>
                            </form>
                        @endif
                        <form method="post" action="{{ route('devices.local-pc.start') }}">
                            @csrf
                            <button class="btn" type="submit"><x-i name="play" :size="14" />Start now</button>
                        </form>
                        <form method="post" action="{{ route('devices.local-pc.stop') }}" data-confirm="{{ __('Stop the scheduler now?') }}">
                            @csrf
                            <button class="btn dv-danger" type="submit"><x-i name="stop" :size="14" />Stop now</button>
                        </form>
                    </div>
                </div>

                <div class="dv-health">
                    <div class="dv-health-item {{ ($pc['mysql'] ?? false) ? 'is-up' : 'is-down' }}">
                        <small>MySQL</small>
                        <div class="dv-health-row">
                            <b>:3306</b>
                            <span>{{ ($pc['mysql'] ?? false) ? 'Up' : 'Down' }}</span>
                        </div>
                    </div>
                    <div class="dv-health-item {{ ($pc['web'] ?? false) ? 'is-up' : 'is-down' }}">
                        <small>Web UI</small>
                        <div class="dv-health-row">
                            <b>:{{ $pc['web_port'] ?? 8000 }}</b>
                            <span>{{ ($pc['web'] ?? false) ? 'Up' : 'Down' }}</span>
                        </div>
                    </div>
                    <div class="dv-health-item dv-endpoints">
                        <small>Endpoints</small>
                        <div class="dv-endpoint-lines">
                            <span><em>UI</em> http://{{ $pc['host'] }}:{{ $pc['web_port'] }}</span>
                        </div>
                    </div>
                </div>

                <p class="dv-pc-hint">One-time MySQL Automatic service: run <code>scripts\install-xampp-autostart.bat</code> as Administrator.</p>
            </section>
        @endif

        @if ($canEdit && $hikvisionDevices->count() >= 2)
            <section class="card dv-transfer" id="dvTransferCard"
                data-prepare="{{ route('devices.transfer.prepare') }}"
                data-step="{{ route('devices.transfer.step') }}">
                <header class="dv-transfer-head">
                    <div>
                        <h3>{{ __('Sync between devices') }}</h3>
                        <p>{{ __('Copy users, faces, and fingerprints from one device to another in smooth background batches.') }}</p>
                    </div>
                </header>
                <div class="dv-transfer-form">
                    <label>
                        <span>{{ __('From device (Source)') }}</span>
                        <select class="in" id="dvTransferSource">
                            @foreach ($hikvisionDevices as $terminal)
                                <option value="{{ $terminal->id }}" @selected($defaultSource && $terminal->id === $defaultSource->id)>
                                    {{ $terminal->name }} ({{ $terminal->roleLabel() }})
                                </option>
                            @endforeach
                        </select>
                    </label>
                    <div class="dv-transfer-swap">
                        <button class="btn" type="button" id="dvTransferSwap" title="{{ __('Swap source and target') }}">⇄</button>
                    </div>
                    <label>
                        <span>{{ __('To device (Target)') }}</span>
                        <select class="in" id="dvTransferTarget">
                            @foreach ($hikvisionDevices as $terminal)
                                <option value="{{ $terminal->id }}" @selected($defaultTarget && $terminal->id === $defaultTarget->id)>
                                    {{ $terminal->name }} ({{ $terminal->roleLabel() }})
                                </option>
                            @endforeach
                        </select>
                    </label>
                    <label>
                        <span>{{ __('Data to sync') }}</span>
                        <select class="in" id="dvTransferScope">
                            <option value="both" selected>{{ __('Face & Finger') }}</option>
                            <option value="face">{{ __('Face only') }}</option>
                            <option value="finger">{{ __('Finger only') }}</option>
                        </select>
                    </label>
                    <label>
                        <span>{{ __('Sync mode') }}</span>
                        <select class="in" id="dvTransferMode">
                            <option value="missing" selected>{{ __('Only missing on target (Fast)') }}</option>
                            <option value="all">{{ __('Overwrite all from source') }}</option>
                        </select>
                    </label>
                    <div class="dv-transfer-actions">
                        <button class="btn pr" type="button" id="dvTransferStart">
                            <x-i name="play" :size="14" />{{ __('Start sync') }}
                        </button>
                        <button class="btn" type="button" id="dvTransferPause" hidden>{{ __('Pause') }}</button>
                        <button class="btn dv-danger" type="button" id="dvTransferStop" hidden>{{ __('Stop') }}</button>
                    </div>
                </div>

                <div class="dv-transfer-progress" id="dvTransferProgress" hidden>
                    <div class="dv-transfer-summary">
                        <span id="dvTransferSummaryText"></span>
                        <strong id="dvTransferPercent">0%</strong>
                    </div>
                    <div class="dv-bar"><div class="dv-bar-fill" id="dvTransferBar" style="width:0%"></div></div>
                    <div class="dv-transfer-stats">
                        <span>{{ __('Processed') }}: <b id="dvStatProcessed">0 / 0</b></span>
                        <span>{{ __('Synced') }}: <b id="dvStatSynced">0</b></span>
                        <span>{{ __('Failed') }}: <b id="dvStatFailed">0</b></span>
                        <span id="dvStatCurrentWrap">{{ __('Current') }}: <b id="dvStatCurrent">—</b></span>
                    </div>
                    <div class="dv-transfer-errors" id="dvTransferErrors" hidden></div>
                </div>
            </section>
        @endif

        <section class="card ef-sec dv-list-card">
            <header class="dv-list-head">
                <div>
                    <h3>{{ __('All devices') }}</h3>
                    <p>{{ $devices->count() }} {{ \Illuminate\Support\Str::plural('terminal', $devices->count()) }} · live machine counts load automatically</p>
                </div>
                @if ($hikvisionDevices->isNotEmpty())
                    <button class="btn" type="button" id="dvRefreshCounts">
                        <x-i name="reset" :size="14" />{{ __('Refresh counts') }}
                    </button>
                @endif
            </header>

            @if ($devices->isEmpty())
                <div class="dv-empty">
                    <span class="dv-mark lg"><x-i name="cpu" :size="26" /></span>
                    <h4>No devices yet</h4>
                    <p>Add your first Hikvision terminal, then enroll employees from the device page.</p>
                    @if ($canEdit)
                        <button class="btn pr" type="button" data-bs-toggle="modal" data-bs-target="#addDeviceModal">
                            <x-i name="plus" :size="14" />Add device
                        </button>
                    @endif
                </div>
            @else
                <div class="dv-grid">
                    @foreach ($devices as $device)
                        @php
                            $statusClass = $device->status === 'online' ? 'ok' : ($device->status === 'offline' ? 'er' : 'wn');
                        @endphp
                        <article class="dv-tile" data-device-id="{{ $device->id }}" data-device-role="{{ $device->punch_role }}" @if($device->isHikvision()) data-device-stats="{{ route('devices.stats', $device) }}" @endif>
                            <a class="dv-tile-main" href="{{ route('devices.show', $device) }}">
                                <span class="dv-mark sm"><x-i name="cpu" :size="18" /></span>
                                <div class="dv-tile-copy">
                                    <div class="dv-tile-top">
                                        <h4>{{ $device->name }}</h4>
                                        <span class="b {{ $statusClass }}" data-device-badge>{{ ucfirst($device->status) }}</span>
                                    </div>
                                    <p>{{ $device->place ?: 'No place' }} · {{ $device->brandLabel() }} · {{ $device->roleLabel() }} · {{ $device->port ? 'Port '.$device->port : 'Port 80' }}</p>
                                    @if ($device->isHikvision())
                                        <div class="dv-live-counts" data-device-counts>
                                            <span class="dv-count-chip"><em>{{ __('Machine users') }}</em> <b data-count="users">…</b></span>
                                            <span class="dv-count-chip"><em>{{ __('Faces') }}</em> <b data-count="faces">…</b></span>
                                            <span class="dv-count-chip"><em>{{ __('Fingers') }}</em> <b data-count="fingers">…</b></span>
                                            <span class="dv-count-chip is-muted"><em>{{ __('HRMS') }}</em> <b>{{ $device->users_count }}</b></span>
                                        </div>
                                    @endif
                                    <div class="dv-tile-meta">
                                        <span>{{ $device->users_count }} enrolled in HRMS</span>
                                        <span>ID {{ $device->register_id ?: config('devices.register_id') }}</span>
                                        <span data-device-checked>{{ \App\Support\Clock::dateTime($device->last_checked_at) }}</span>
                                    </div>
                                </div>
                            </a>
                            <div class="dv-tile-ops">
                                <span class="visually-hidden">Actions</span>
                                <a class="ib" href="{{ route('devices.show', $device) }}" title="Open"><x-i name="eye" :size="15" /></a>
                                @if ($canEdit)
                                    <form method="post" action="{{ route('devices.sync', $device) }}" data-sync="1" data-confirm="{{ __('Read everyone on this terminal into HRMS and copy them onto the other terminals? This can take several minutes.') }}">
                                        @csrf
                                        <button class="ib" type="submit" title="Sync people"><x-i name="reset" :size="15" /></button>
                                    </form>
                                    <button class="ib" type="button" title="{{ __('Edit') }}" data-bs-toggle="modal" data-bs-target="#editDevice{{ $device->id }}">
                                        <x-i name="pen" :size="15" />
                                    </button>
                                    <form method="post" action="{{ route('devices.destroy', $device) }}" data-confirm="{{ __('Remove :name? People enrolled on it are removed from this list.', ['name' => $device->name]) }}">
                                        @csrf
                                        @method('delete')
                                        <button class="ib er" type="submit" title="{{ __('Delete') }}"><x-i name="trash" :size="15" /></button>
                                    </form>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            @endif
        </section>
    </div>

    @if ($canEdit)
        <div class="modal fade" id="addDeviceModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg">
                <form class="modal-content" method="post" action="{{ route('devices.store') }}">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title">Add device</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        @include('operations.devices._fields', ['device' => null, 'bindOld' => $errors->any() && ! old('_method')])
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button class="btn pr" type="submit">Add device</button>
                    </div>
                </form>
            </div>
        </div>

        @foreach ($devices as $device)
            <div class="modal fade" id="editDevice{{ $device->id }}" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-lg">
                    <form class="modal-content" method="post" action="{{ route('devices.update', $device) }}">
                        @csrf
                        @method('put')
                        <div class="modal-header">
                            <h5 class="modal-title">Edit {{ $device->name }}</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                        </div>
                        <div class="modal-body">
                            @include('operations.devices._fields', ['device' => $device, 'bindOld' => false])
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                            <button class="btn pr" type="submit">Save changes</button>
                        </div>
                    </form>
                </div>
            </div>
        @endforeach
    @endif
@endsection

@include('operations.devices._sync')
