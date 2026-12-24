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
            <p>{{ __('Register Hikvision terminals, enroll people, and keep attendance punches in HRMS.') }}</p>
        </div>
        @if ($canEdit)
            <div class="ac">
                <button class="btn pr" type="button" data-bs-toggle="modal" data-bs-target="#addDeviceModal">
                    <x-i name="plus" :size="14" />{{ __('Add device') }}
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
                    <div class="dv-transfer-route">
                        <label>
                            <span>{{ __('From device (Source)') }}</span>
                            <select class="in" id="dvTransferSource">
                                @foreach ($hikvisionDevices as $terminal)
                                    <option value="{{ $terminal->id }}" @selected($defaultSource && $terminal->id === $defaultSource->id)>
                                        {{ $terminal->name }} ({{ __($terminal->roleLabel()) }})
                                    </option>
                                @endforeach
                            </select>
                        </label>
                        <div class="dv-transfer-swap">
                            <button class="btn" type="button" id="dvTransferSwap" title="{{ __('Swap source and target') }}" aria-label="{{ __('Swap source and target') }}">⇄</button>
                        </div>
                        <label>
                            <span>{{ __('To device (Target)') }}</span>
                            <select class="in" id="dvTransferTarget">
                                @foreach ($hikvisionDevices as $terminal)
                                    <option value="{{ $terminal->id }}" @selected($defaultTarget && $terminal->id === $defaultTarget->id)>
                                        {{ $terminal->name }} ({{ __($terminal->roleLabel()) }})
                                    </option>
                                @endforeach
                            </select>
                        </label>
                    </div>
                    <div class="dv-transfer-options">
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
                </div>

                <div class="dv-transfer-progress" id="dvTransferProgress" hidden>
                    <div class="dv-transfer-summary">
                        <span id="dvTransferSummaryText"></span>
                        <strong id="dvTransferPercent">0%</strong>
                    </div>
                    <div class="dv-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" id="dvTransferMeter"><div class="dv-bar-fill" id="dvTransferBar" style="width:0%"></div></div>
                    <div class="dv-transfer-stats">
                        <span>{{ __('Processed') }}: <b id="dvStatProcessed">0 / 0</b></span>
                        <span>{{ __('Synced') }}: <b id="dvStatSynced">0</b></span>
                        <span>{{ __('Failed') }}: <b id="dvStatFailed">0</b></span>
                        <span id="dvStatCurrentWrap">{{ __('Current') }}: <b id="dvStatCurrent">—</b></span>
                    </div>
                    <p class="dv-transfer-result" id="dvTransferResult" hidden></p>
                    <div class="dv-transfer-errors" id="dvTransferErrors" hidden></div>
                </div>
                <script type="application/json" id="dvTransferCopy">{!! json_encode([
                    'choose' => __('Choose two different devices to sync.'),
                    'reading' => __('Reading device lists…'),
                    'scanning' => __('Scanning source and target terminals…'),
                    'source' => __('Source'),
                    'target' => __('Target'),
                    'matched' => __('Already matched'),
                    'queued' => __('To sync'),
                    'matchedDone' => __('Target device already matches the source.'),
                    'complete' => __('Sync complete. :count copied to the target device.'),
                    'partial' => __('Sync finished. :synced copied, :failed failed.'),
                    'stopped' => __('Sync stopped at :done of :total.'),
                    'interrupted' => __('Sync interrupted. Click Start sync to resume.'),
                    'unread' => __('Could not read devices.'),
                    'paused' => __('Paused'),
                    'resume' => __('Resume'),
                    'pause' => __('Pause'),
                    'done' => __('Done'),
                    'failed' => __('Sync failed.'),
                ], JSON_UNESCAPED_UNICODE) !!}</script>
            </section>
        @endif

        <section class="card ef-sec dv-list-card">
            <header class="dv-list-head">
                <div>
                    <h3>{{ __('All devices') }}</h3>
                    <p>{{ $devices->count() }} {{ $devices->count() === 1 ? __('terminal') : __('terminals') }} · {{ __('View, edit, or delete a terminal from its row.') }}</p>
                </div>
                @if ($hikvisionDevices->isNotEmpty())
                    <button class="btn" type="button" id="dvRefreshCounts">
                        <x-i name="reset" :size="14" />{{ __('Refresh counts') }}
                    </button>
                @endif
            </header>

            @include('operations.devices._list')
        </section>
    </div>
@endsection

@include('operations.devices._sync')
@include('operations.devices._manage')
