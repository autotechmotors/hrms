@extends('layouts.app')
@section('title', $device->name)
@section('content')
    @php
        $statusClass = $device->status === 'online' ? 'ok' : ($device->status === 'offline' ? 'er' : '');
        $registerId = $device->register_id ?: config('devices.register_id');
    @endphp

    <div class="ph">
        <div>
            <x-back :href="route('devices.index')" :label="__('Devices')" />
            <h1>{{ $device->name }}</h1>
            <p>{{ $device->place ?: __('No place') }} · {{ __($device->roleLabel()) }}</p>
        </div>
        @if ($canEdit ?? false)
            <form method="post" action="{{ route('devices.sync', $device) }}" data-sync="1" data-confirm="{{ __('Read everyone on this terminal into HRMS and copy them onto the other terminals? This can take several minutes.') }}">
                @csrf
                <button class="btn pr" type="submit">Sync people</button>
            </form>
        @endif
    </div>

    @include('operations.errors')

    <div class="ed">
    <section class="card dv-show-card" id="dvShowFacts">
        <div class="dv-show-head">
            <span class="dv-mark"><x-i name="cpu" :size="22" /></span>
            <div>
                <div class="dv-tile-top">
                    <h2>{{ $device->name }}</h2>
                    <span class="b {{ $statusClass }}">{{ __(ucfirst($device->status ?: 'unknown')) }}</span>
                    <span class="b">{{ __($device->roleLabel()) }}</span>
                </div>
                <p>{{ $device->place ?: __('No place') }} · {{ $device->brandLabel() }} · {{ __('Last check') }} {{ \App\Support\Clock::dateTime($device->last_checked_at) }}</p>
            </div>
        </div>
        @include('operations.devices._facts')
    </section>

    <div class="ed-grid">
        <div class="ed-main">
            <section class="card ef-sec">
                <header>
                    <div>
                        <h3>{{ __('People on this device') }}</h3>
                        <p>{{ $device->terminalUsers->count() }} {{ \Illuminate\Support\Str::plural('person', $device->terminalUsers->count()) }} saved from the terminal or queued from HRMS</p>
                    </div>
                </header>
                <div class="tw">
                    <table>
                        <thead>
                            <tr>
                                <th>{{ __('User ID') }}</th>
                                <th>{{ __('Name') }}</th>
                                <th>{{ __('HRMS employee') }}</th>
                                <th>{{ __('On device') }}</th>
                                @if ($canEdit)
                                    <th class="el-act">Actions</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($device->terminalUsers as $person)
                                <tr>
                                    <td><b>{{ $person->user_id }}</b></td>
                                    <td>{{ $person->name ?: '—' }}</td>
                                    <td>
                                        @if ($person->employee)
                                            {{ $person->employee->employee_code }} — {{ $person->employee->full_name }}
                                        @else
                                            Not in HRMS
                                        @endif
                                    </td>
                                    <td>
                                        <span class="b {{ $person->synced_at ? 'ok' : 'wn' }}">{{ $person->synced_at ? 'Yes' : 'Waiting' }}</span>
                                    </td>
                                    @if ($canEdit)
                                        <td class="el-act">
                                            <div class="el-ops">
                                                <button class="ib" type="button" title="{{ __('View') }}" data-bs-toggle="modal" data-bs-target="#personView"
                                                    data-user="{{ $person->user_id }}"
                                                    data-name="{{ $person->name }}"
                                                    data-employee="{{ $person->employee ? $person->employee->employee_code.' — '.$person->employee->full_name : 'Not in HRMS' }}"
                                                    data-state="{{ $person->synced_at ? 'On the device' : 'Waiting for the device' }}">
                                                    <x-i name="eye" :size="15" />
                                                </button>
                                                <button class="ib" type="button" title="{{ __('Edit') }}" data-bs-toggle="modal" data-bs-target="#personEdit"
                                                    data-action="{{ route('devices.terminal.update', $person) }}"
                                                    data-name="{{ $person->name }}">
                                                    <x-i name="pen" :size="15" />
                                                </button>
                                                <form method="post" action="{{ route('devices.terminal.destroy', $person) }}" data-confirm="{{ __('Remove :name from this device?', ['name' => $person->user_id]) }}">
                                                    @csrf
                                                    @method('delete')
                                                    <button class="ib er" type="submit" title="{{ __('Delete') }}"><x-i name="trash" :size="15" /></button>
                                                </form>
                                            </div>
                                        </td>
                                    @endif
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="{{ $canEdit ? 5 : 4 }}" style="text-align:center;color:var(--mu);padding:32px">No people yet. The device list is read automatically every minute.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </section>
        </div>

        <aside class="ed-side">
            @if ($canEdit)
                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Enroll employee') }}</h3>
                            <p>The device user id is the employee code</p>
                        </div>
                    </header>
                    <div class="cb">
                        <form class="dv-enroll" method="post" action="{{ route('devices.enroll', $device) }}">
                            @csrf
                            <label>Employee
                                <select class="in" name="employee_id" required>
                                    <option value="">{{ __('Select') }}</option>
                                    @foreach ($employees as $employee)
                                        <option value="{{ $employee->id }}">{{ $employee->employee_code }} — {{ $employee->full_name }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label>Expires
                                <input class="in" type="date" name="expires_on">
                            </label>
                            <button class="btn pr" type="submit">Enroll</button>
                        </form>
                    </div>
                </section>

                <section class="card ef-sec">
                    <header>
                        <div>
                            <h3>{{ __('Actions') }}</h3>
                            <p>Change this device or remove it</p>
                        </div>
                    </header>
                    <div class="cb dv-act">
                        <button class="btn" type="button" data-bs-toggle="modal" data-bs-target="#editDeviceModal">
                            <x-i name="pen" :size="14" />{{ __('Edit device') }}
                        </button>
                        <button class="btn dv-danger" type="button" data-device-delete data-url="{{ route('devices.destroy', $device) }}" data-name="{{ $device->name }}">
                            <x-i name="trash" :size="14" />{{ __('Delete device') }}
                        </button>
                    </div>
                </section>
            @endif
        </aside>
    </div>
    </div>

    @if ($canEdit)
        <div class="modal fade" id="editDeviceModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-lg">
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
        <div class="modal fade" id="personView" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">Person on device</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <div class="ed-kv ed-kv-1">
                            <div><span>User ID</span><b id="personViewUser">—</b></div>
                            <div><span>Name</span><b id="personViewName">—</b></div>
                            <div><span>HRMS employee</span><b id="personViewEmployee">—</b></div>
                            <div><span>State</span><b id="personViewState">—</b></div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
        <div class="modal fade" id="personEdit" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <form class="modal-content" method="post" id="personEditForm" action="">
                    @csrf
                    @method('put')
                    <div class="modal-header">
                        <h5 class="modal-title">Edit name</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <label>Name on the device
                            <input class="in" name="name" id="personEditName" required maxlength="120">
                        </label>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button class="btn pr" type="submit">{{ __('Save') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif
@endsection

@include('operations.devices._sync')
@include('operations.devices._manage')

@push('scripts')
    <script>
        document.getElementById('personView')?.addEventListener('show.bs.modal', (event) => {
            const button = event.relatedTarget;
            if (!button) return;
            document.getElementById('personViewUser').textContent = button.dataset.user || '—';
            document.getElementById('personViewName').textContent = button.dataset.name || '—';
            document.getElementById('personViewEmployee').textContent = button.dataset.employee || '—';
            document.getElementById('personViewState').textContent = button.dataset.state || '—';
        });
        document.getElementById('personEdit')?.addEventListener('show.bs.modal', (event) => {
            const button = event.relatedTarget;
            if (!button) return;
            document.getElementById('personEditForm').action = button.dataset.action || '';
            document.getElementById('personEditName').value = button.dataset.name || '';
        });
    </script>
@endpush
