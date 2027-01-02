@extends('layouts.app')
@section('title', __('Settings'))
@section('content')
    <div class="st-page">
        <div class="st-busy" id="stBusy" hidden>
            <div class="st-busy-card">
                <b id="stBusyTitle">{{ __('Saving settings') }}</b>
                <span id="stBusyNote">{{ __('Please wait. Other settings stay as they are until this finishes.') }}</span>
                <div class="st-out-lock-bar"><span id="stBusyBar"></span></div>
            </div>
        </div>
        @php
            $panels = [
                'company' => ['building', 'Company profile', 'Company name and logo', 'Your company identity appears in the header, sign-in screen and installed app.'],
                'inactive' => ['shield', 'IN attendance', 'Auto-block without in / out', 'Set how long an employee can go without a punch before IN access is suspended.'],
                'holidays' => ['cal', 'Holidays & shifts', 'Holiday rules and shifts', 'Set the pay rule and default times for company holidays.'],
                'out' => ['out', 'OUT access', 'OUT access', 'Choose when employees can use the OUT device.'],
                'network' => ['cpu', 'Device network', 'Hikvision connections', 'Manage the public IP addresses used to reach your devices.'],
            ];
            $tools = [
                'overdue' => ['users', 'Currently overdue'],
                'passwords' => ['lock', 'Login passwords'],
                'sessions' => ['clock', 'Worked time'],
                'punches' => ['finger', 'Missing punches'],
            ];
            $activePanel = old('section', request()->hasAny(['overdue', 'page']) ? 'overdue' : 'company');
        @endphp
        <div class="ph st-heading">
            <h1>{{ __('Settings') }}</h1>
            <span class="st-zone"><x-i name="clock" :size="14" /> {{ config('app.timezone') }} · {{ now()->timezone(config('app.timezone'))->format('h:i A') }}</span>
        </div>
        @include('operations.errors')
        <div class="st-workspace">
            <nav class="card st-nav" aria-label="{{ __('Settings sections') }}">
                @foreach(['Configuration' => $panels, 'Review & tools' => $tools] as $group => $items)
                    <div class="st-group">{{ __($group) }}</div>
                    @foreach($items as $key => [$icon, $title])
                        <button type="button" data-settings-link="{{ $key }}" aria-controls="st-{{ $key }}" aria-current="{{ $activePanel === $key ? 'true' : 'false' }}">
                            <x-i :name="$icon" :size="17" /><span>{{ __($title) }}</span>
                            @if($key === 'overdue' && $overdueTotal)<b>{{ $overdueTotal }}</b>@endif
                            <x-i name="right" :size="14" />
                        </button>
                    @endforeach
                @endforeach
            </nav>
            <select data-native class="form-control st-mobile-nav" aria-label="{{ __('Settings section') }}" id="stChoose">
                @foreach(['Configuration' => $panels, 'Review & tools' => $tools] as $group => $items)
                    <optgroup label="{{ __($group) }}">
                        @foreach($items as $key => [$icon, $title])
                            <option value="{{ $key }}" @selected($activePanel === $key)>{{ __($title) }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </select>
            <div class="st-content">
                @foreach($panels as $key => [$icon, $title, $heading, $description])
                    @php $formId = $key === 'company' ? 'settingsForm' : 'settingsForm-'.$key; @endphp
                    <section id="st-{{ $key }}" data-settings-panel="{{ $key }}" @if($activePanel !== $key) hidden @endif>
                        <div class="card ef-sec st-config">
                            <header>
                                <span class="st-symbol"><x-i :name="$icon" :size="21" /></span>
                                <div><h3>{{ __($heading) }}</h3><p>{{ __($description) }}</p></div>
                            </header>
                            <form id="{{ $formId }}" data-settings-form class="cb rl-page" method="post" action="{{ route('settings.update') }}" enctype="multipart/form-data">
                                @csrf
                                @method('put')
                                <input type="hidden" name="section" value="{{ $key }}">
                                @include('admin.settings._'.$key)
                            </form>
                            <footer class="st-actions">
                                <span role="status" aria-live="polite"></span>
                                <button class="btn pr" type="submit" form="{{ $formId }}"><x-i name="check" /> {{ __('Save changes') }}</button>
                            </footer>
                        </div>
                        @if($key === 'out' && $canManageOutLock)
                            <section class="card st-stat" id="stOutLockStat">
                                <small>OUT lock</small>
                                <b class="{{ $setting->out_lock_paused && $outLockEnforced->isEmpty() ? '' : 'on' }}" id="stOutLockStatState">{{ $setting->out_lock_paused ? ($outLockEnforced->isEmpty() ? 'Paused' : 'Paused, with exceptions') : 'On' }}</b>
                                <span id="stOutLockStatNote">{{ $setting->out_lock_paused ? ($outLockEnforced->isEmpty() ? 'IN does not close OUT. Turn this off to use the shift and gate pass again.' : 'Most people can go in and out. The listed employee IDs keep the OUT lock.') : 'After IN, OUT stays closed until the saved minutes or an approved gate pass.' }}</span>
                            </section>
                        @endif
                    </section>
                @endforeach
                <div id="st-overdue" data-settings-panel="overdue" @if($activePanel !== 'overdue') hidden @endif>
                    <section class="card ef-sec st-idle" id="stIdle" data-idle-count="{{ $overdueTotal }}">
                        <header>
                            <div>
                                <h3>{{ __('Currently overdue') }}</h3>
                                <p>
                                    @if($setting->block_inactive_enabled)
                                        Already past their day limit. Saving suspends them on the IN device. The daily job does the same.
                                    @else
                                        Turn the rule on and save to start suspending the IN device.
                                    @endif
                                </p>
                            </div>
                            <span class="b {{ $idle->total() === 0 ? 'ok' : 'wn' }}" id="stCount">{{ $idle->total() }}</span>
                        </header>
                        <div class="cb">
                            @if($setting->block_inactive_enabled && $overdueTotal > 0)
                                <p class="st-alert"><b>{{ $overdueTotal }} people</b> are past their day limit. Save suspends them on the IN device now. The daily job suspends anyone who crosses their limit later. Super Admin and HR Admin stay open.</p>
                            @endif
                            <form id="stFind" class="st-find" method="get" action="{{ route('settings.edit') }}">
                                <label for="stOverdue">Search overdue</label>
                                <input id="stOverdue" class="form-control" type="search" name="overdue" value="{{ $overdueTerm }}" placeholder="{{ __('Name or employee code') }}" autocomplete="off">
                            </form>
                            @include('admin.settings._idle')
                        </div>
                    </section>
                </div>
                <div id="st-passwords" data-settings-panel="passwords" hidden>
                    <section class="card st-stat" id="stGenPasswordsCard">
                        <small>{{ __('Missing login passwords') }}</small>
                        <b id="stMissingPasswordsCount">{{ $missingPasswordsCount }}</b>
                        <span>{{ __('Auto-generate ID logins & passwords for employees whose password is not generated yet. Existing passwords stay untouched.') }}</span>
                        <div class="st-act" style="margin-top:12px">
                            <button
                                class="btn pr"
                                type="button"
                                id="stGenPasswordsBtn"
                                data-url="{{ route('settings.generate-passwords') }}"
                                @disabled($missingPasswordsCount === 0)
                            >{{ $missingPasswordsCount > 0 ? __('Generate missing passwords') : __('All passwords generated') }}</button>
                        </div>
                    </section>
                </div>
                <div id="st-sessions" data-settings-panel="sessions" hidden>
                    <section class="card st-stat" id="stSessionsCard">
                        <small>{{ __('Attendance & worked time') }}</small>
                        <b>{{ __('Rebuild & fix worked time') }}</b>
                        <span>{{ __('Checks all employees for each date in range, uses each visit\'s last OUT punch, fixes unclosed/gate-pass outings, and recalculates worked minutes and status. Punches are never deleted; manual clock edits stay.') }}</span>
                        <div class="st-act" style="margin-top:12px;display:grid;gap:8px">
                            <label for="stSessFrom" style="margin:0">{{ __('From') }}</label>
                            <input id="stSessFrom" class="form-control" type="date" value="{{ now()->subMonthNoOverflow()->startOfMonth()->toDateString() }}" max="{{ now()->toDateString() }}">
                            <label for="stSessTo" style="margin:0">{{ __('To') }}</label>
                            <input id="stSessTo" class="form-control" type="date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}">
                            <label class="lv-check" style="margin-top:2px;font-size:12.5px">
                                <input type="checkbox" id="stSessFillMissing" value="1" checked>
                                <span>{{ __('Also fulfill missing days for active employees') }}</span>
                            </label>
                            <button class="btn pr" type="button" id="stSessionsBtn" data-url="{{ route('settings.rebuild-sessions') }}">{{ __('Rebuild & fix worked time') }}</button>
                            <div class="st-sess-progress" id="stSessionsProgress" hidden>
                                <div class="st-out-lock-bar"><span id="stSessionsBar"></span></div>
                            </div>
                            <small id="stSessionsNote" class="text-muted" aria-live="polite"></small>
                        </div>
                    </section>
                </div>
                <div id="st-punches" data-settings-panel="punches" hidden>
                    <section class="card st-stat" id="stMissingPunchCard">
                        <small>{{ __('Machine punches') }}</small>
                        <b>{{ __('Sync missing from machines') }}</b>
                        <span>{{ __('Reads IN and OUT terminals for each date. Saves or restores any face entry the machine has and HRMS is missing (including deleted dates and non-Thank-you face rows). Existing punches stay. Then rebuilds that day for every person who punched.') }}</span>
                        <div class="st-act" style="margin-top:12px;display:grid;gap:8px">
                            <label for="stMissFrom" style="margin:0">{{ __('From') }}</label>
                            <input id="stMissFrom" class="form-control" type="date" value="{{ now()->subDays(7)->toDateString() }}" max="{{ now()->toDateString() }}">
                            <label for="stMissTo" style="margin:0">{{ __('To') }}</label>
                            <input id="stMissTo" class="form-control" type="date" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}">
                            <button class="btn pr" type="button" id="stMissingPunchBtn" data-url="{{ route('settings.sync-missing-punches') }}">{{ __('Sync missing punches') }}</button>
                            <small id="stMissingPunchNote" class="text-muted" aria-live="polite"></small>
                        </div>
                    </section>
                </div>
            </div>
        </div>
    </div>

    @if($canManageOutLock)
        <div class="modal fade" id="stOutLockModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title">{{ __('Turn OUT lock on') }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body">
                        <p>{{ __('OUT lock will start again. Apply it for every employee, or only for one employee ID?') }}</p>
                        <div class="st-out-lock-scope">
                            <label class="lv-check"><input type="radio" name="stOutLockScope" value="all" checked><span>{{ __('All employees') }}</span></label>
                            <label class="lv-check"><input type="radio" name="stOutLockScope" value="one"><span>{{ __('Only one employee') }}</span></label>
                        </div>
                        <div id="stOutLockPick" hidden>
                            <label class="form-label" for="stOutLockEmployee">{{ __('Employee ID') }}</label>
                            <select id="stOutLockEmployee" data-native data-placeholder="{{ __('Type an employee ID or name') }}"></select>
                        </div>
                        <div class="st-out-lock-progress" id="stOutLockProgress" hidden>
                            <p id="stOutLockProgressText"></p>
                            <div class="st-out-lock-bar"><span id="stOutLockProgressBar"></span></div>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button type="button" class="btn pr" id="stOutLockApply">{{ __('Apply') }}</button>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endsection

@push('styles')
    @include('admin.settings._styles')
@endpush
@push('scripts')
    <script>
        (function () {
            const root = document.querySelector('.st-page');
            if (!root) return;
            const choose = root.querySelector('#stChoose');
            const panels = root.querySelectorAll('[data-settings-panel]');
            const links = root.querySelectorAll('[data-settings-link]');
            function showSection(key) {
                if (!Array.from(panels).some(panel => panel.dataset.settingsPanel === key)) return;
                panels.forEach(panel => { panel.hidden = panel.dataset.settingsPanel !== key; });
                links.forEach(link => link.setAttribute('aria-current', String(link.dataset.settingsLink === key)));
                choose.value = key;
            }
            function navigate(key) {
                showSection(key);
                history.replaceState(null, '', '#' + key);
            }
            links.forEach(link => link.addEventListener('click', () => navigate(link.dataset.settingsLink)));
            choose.addEventListener('change', () => navigate(choose.value));
            showSection(location.hash.slice(1) || choose.value);
            window.addEventListener('hashchange', () => showSection(location.hash.slice(1) || 'company'));
            root.querySelectorAll('[data-settings-form]').forEach(panelForm => {
                const mark = (event) => {
                    if (event.target.id === 'out_lock_paused-switch') return;
                    const status = panelForm.nextElementSibling.querySelector('[role=status]');
                    status.classList.remove('is-saved');
                    status.textContent = @json(__('Unsaved changes'));
                    root.querySelector('[data-settings-link="' + panelForm.elements.section.value + '"]').classList.add('is-edited');
                };
                panelForm.addEventListener('input', mark);
                panelForm.addEventListener('change', mark);
            });

            let timer = null;
            let request = null;

            const load = (url, term) => {
                const target = new URL(url, window.location.origin);
                target.searchParams.set('partial', '1');
                if (term) target.searchParams.set('overdue', term);
                else target.searchParams.delete('overdue');
                if (request) request.abort();
                request = $.ajax({
                    url: target.toString(),
                    headers: {'X-Requested-With': 'XMLHttpRequest'},
                    success(html) {
                        const box = document.getElementById('stResults');
                        if (!box) return;
                        box.outerHTML = html;
                        const next = document.getElementById('stResults');
                        const badge = document.getElementById('stCount');
                        if (badge && next) {
                            badge.textContent = next.dataset.matched || '0';
                            badge.classList.toggle('ok', badge.textContent === '0');
                            badge.classList.toggle('wn', badge.textContent !== '0');
                        }
                        const clean = new URL(target);
                        clean.searchParams.delete('partial');
                        history.replaceState(null, '', clean.pathname + clean.search + location.hash);
                    },
                    error(xhr) {
                        if (xhr.statusText === 'abort') return;
                        window.toast('Could not refresh the overdue list.', 'er');
                    }
                });
            };

            root.addEventListener('input', (event) => {
                if (event.target.id !== 'stOverdue') return;
                window.clearTimeout(timer);
                const term = event.target.value.trim();
                timer = window.setTimeout(() => {
                    const url = new URL(window.location.href);
                    url.searchParams.delete('page');
                    load(url.toString(), term);
                }, 250);
            });

            root.addEventListener('submit', (event) => {
                if (event.target.id === 'stFind') event.preventDefault();
            });

            root.addEventListener('click', (event) => {
                const link = event.target.closest('#stResults .el-pager a');
                if (!link) return;
                event.preventDefault();
                const field = document.getElementById('stOverdue');
                load(link.href, field ? field.value.trim() : '');
            });

            const saveButtons = root.querySelectorAll('.st-actions button');
            const busy = document.getElementById('stBusy');
            const busyTitle = document.getElementById('stBusyTitle');
            const busyNote = document.getElementById('stBusyNote');
            const busyBar = document.getElementById('stBusyBar');
            const showBusy = (title, note, done, total) => {
                if (!busy) return;
                busy.hidden = false;
                if (busyTitle) busyTitle.textContent = title;
                if (busyNote) busyNote.textContent = note;
                if (busyBar) busyBar.style.width = total ? Math.round((done / total) * 100) + '%' : '12%';
                saveButtons.forEach(button => { button.disabled = true; });
            };
            const hideBusy = () => {
                if (busy) busy.hidden = true;
                saveButtons.forEach(button => { button.disabled = false; });
            };
            const chunkIds = (ids, size) => {
                const groups = [];
                for (let i = 0; i < ids.length; i += size) groups.push(ids.slice(i, i + size));
                return groups;
            };
            const writeDoorChunks = (ids, url, key, title) => {
                const groups = chunkIds(ids || [], 10);
                const total = (ids || []).length;
                let done = 0;
                const next = (index) => {
                    if (index >= groups.length) return window.jQuery.Deferred().resolve().promise();
                    const payload = { _token: document.querySelector('meta[name="csrf-token"]')?.content || '', _method: 'PUT' };
                    payload[key] = groups[index];
                    return window.jQuery.ajax({
                        url: url,
                        type: 'POST',
                        dataType: 'json',
                        data: payload,
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                    }).then(() => {
                        done += groups[index].length;
                        showBusy(title, done + ' / ' + total + ' ' + @json(__('done')) + ', ' + Math.max(0, total - done) + ' ' + @json(__('remaining')), done, total);
                        return next(index + 1);
                    });
                };
                if (!total) return window.jQuery.Deferred().resolve().promise();
                showBusy(title, '0 / ' + total + ' ' + @json(__('done')) + ', ' + total + ' ' + @json(__('remaining')), 0, total);
                return next(0);
            };
            const saveSettings = (form) => {
                if (!window.jQuery) {
                    form.submit();
                    return;
                }
                showBusy(@json(__('Saving settings')), @json(__('Please wait. Other settings stay as they are until this finishes.')), 0, 0);
                window.jQuery.ajax({
                    url: form.action,
                    type: 'POST',
                    data: new FormData(form),
                    processData: false,
                    contentType: false,
                    headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
                }).done((res) => {
                    const ids = res.door_ids || [];
                    const after = () => {
                        const status = form.nextElementSibling.querySelector('[role=status]');
                        status.classList.add('is-saved');
                        status.textContent = @json(__('Changes saved'));
                        root.querySelector('[data-settings-link="' + form.elements.section.value + '"]').classList.remove('is-edited');
                        if (res.company_name && form.elements.section.value === 'company') {
                            document.querySelectorAll('.brand-icon').forEach((img) => {
                                if (res.logo_url) img.src = res.logo_url;
                            });
                        }
                        hideBusy();
                        if (window.toast) window.toast(res.message || @json(__('Settings saved.')), 'ok');
                    };
                    if (!ids.length) {
                        after();
                        return;
                    }
                    writeDoorChunks(ids, form.action, 'door_ids', @json(__('Updating OUT doors'))).done(after).fail((xhr) => {
                        hideBusy();
                        const msg = xhr?.responseJSON?.message || @json(__('Settings saved. Some OUT doors will retry on the next minute.'));
                        if (window.toast) window.toast(msg, 'er');
                    });
                }).fail((xhr) => {
                    hideBusy();
                    const errors = xhr?.responseJSON?.errors;
                    const first = errors ? Object.values(errors)[0] : null;
                    const msg = (first && first[0]) || xhr?.responseJSON?.message || @json(__('Could not save settings.'));
                    if (window.toast) window.toast(msg, 'er');
                });
            };

            root.addEventListener('submit', (event) => {
                const form = event.target;
                if (!form.matches('[data-settings-form]')) return;
                event.preventDefault();
                const toggle = form.querySelector('#block_inactive_enabled-switch');
                if (toggle && toggle.checked) {
                    window.askConfirm(
                        @json(__('Saving with the rule on blocks everyone already over the days you set. Super Admin and HR Admin stay active.')),
                        {label: @json(__('Save and block')), danger: true}
                    ).then((ok) => {
                        if (!ok) return;
                        saveSettings(form);
                    });
                    return;
                }
                saveSettings(form);
            });

            const genBtn = document.getElementById('stGenPasswordsBtn');
            const genCount = document.getElementById('stMissingPasswordsCount');
            if (genBtn && window.jQuery) {
                const $btn = window.jQuery(genBtn);
                $btn.on('click', function () {
                    if ($btn.prop('disabled')) return;
                    const original = $btn.text();
                    $btn.prop('disabled', true).text(@json(__('Generating...')));
                    window.jQuery.ajax({
                        url: $btn.data('url'),
                        type: 'POST',
                        dataType: 'json',
                        headers: {
                            'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
                            'Accept': 'application/json'
                        },
                        success(res) {
                            const remaining = Number(res?.remaining ?? 0);
                            if (genCount) genCount.textContent = String(remaining);
                            $btn.prop('disabled', remaining === 0)
                                .text(remaining > 0 ? original : @json(__('All passwords generated')));
                            if (window.toast) window.toast(res?.message || @json(__('Missing passwords generated.')), 'ok');
                        },
                        error(xhr) {
                            $btn.prop('disabled', false).text(original);
                            const msg = xhr?.responseJSON?.message || @json(__('Could not generate missing passwords.'));
                            if (window.toast) window.toast(msg, 'er');
                        }
                    });
                });
            }

            const sessBtn = document.getElementById('stSessionsBtn');
            if (sessBtn && window.jQuery) {
                const note = document.getElementById('stSessionsNote');
                const prog = document.getElementById('stSessionsProgress');
                const progBar = document.getElementById('stSessionsBar');
                const fillBox = document.getElementById('stSessFillMissing');
                const original = sessBtn.textContent;
                const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
                const formatHours = (mins) => {
                    const m = Math.max(0, Number(mins || 0));
                    const h = Math.floor(m / 60);
                    const r = m % 60;
                    return h + 'h ' + String(r).padStart(2, '0') + 'm';
                };
                const run = (days, index, totals) => {
                    if (index >= days.length) {
                        sessBtn.disabled = false;
                        sessBtn.textContent = original;
                        if (progBar) progBar.style.width = '100%';
                        const summary = @json(__('Completed:')) + ' '
                            + totals.employees + ' ' + @json(__('checked')) + ', '
                            + totals.fixed + ' ' + @json(__('fixed')) + ', '
                            + totals.filled + ' ' + @json(__('filled')) + ', '
                            + totals.sessions + ' ' + @json(__('sessions')) + ' ('
                            + formatHours(totals.workedMinutes) + ' ' + @json(__('worked')) + ').';
                        if (note) note.textContent = summary;
                        window.toast(summary, 'ok');
                        return;
                    }
                    if (prog) prog.hidden = false;
                    if (progBar) progBar.style.width = Math.max(4, Math.round((index / days.length) * 100)) + '%';
                    if (note) {
                        note.textContent = days[index] + ' (' + (index + 1) + '/' + days.length + ') · '
                            + totals.fixed + ' ' + @json(__('fixed')) + ' · '
                            + totals.sessions + ' ' + @json(__('sessions'));
                    }
                    window.jQuery.ajax({
                        url: sessBtn.dataset.url,
                        type: 'POST',
                        dataType: 'json',
                        data: {
                            date: days[index],
                            fill_missing: fillBox && fillBox.checked ? 1 : 0
                        },
                        headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'},
                        success(res) {
                            totals.employees += Number(res.employees || 0);
                            totals.fixed += Number(res.fixed || 0);
                            totals.filled += Number(res.filled || 0);
                            totals.sessions += Number(res.sessions || 0);
                            totals.workedMinutes += Number(res.worked_minutes || 0);
                            run(days, index + 1, totals);
                        },
                        error(xhr) {
                            sessBtn.disabled = false;
                            sessBtn.textContent = original;
                            if (prog) prog.hidden = true;
                            if (note) note.textContent = '';
                            window.toast((xhr.responseJSON && xhr.responseJSON.message) || @json(__('Could not rebuild sessions.')) + ' ' + days[index], 'er');
                        }
                    });
                };
                const missBtn = document.getElementById('stMissingPunchBtn');
                if (missBtn) {
                    const missNote = document.getElementById('stMissingPunchNote');
                    const missOriginal = missBtn.textContent;
                    const runMiss = (days, index, totals) => {
                        if (index >= days.length) {
                            missBtn.disabled = false;
                            missBtn.textContent = missOriginal;
                            missNote.textContent = '';
                            window.toast(
                                @json(__('Missing punches synced:')) + ' ' + totals.stored
                                + ' ' + @json(__('new of')) + ' ' + totals.scanned
                                + ' ' + @json(__('machine scans.')),
                                'ok'
                            );
                            return;
                        }
                        missNote.textContent = days[index] + ' (' + (index + 1) + '/' + days.length + ')';
                        window.jQuery.ajax({
                            url: missBtn.dataset.url,
                            type: 'POST',
                            dataType: 'json',
                            data: {date: days[index]},
                            headers: {'X-CSRF-TOKEN': csrf, 'Accept': 'application/json'},
                            success(res) {
                                totals.stored += Number(res.stored || 0);
                                totals.scanned += Number(res.scanned || 0);
                                if (Array.isArray(res.failed) && res.failed.length > 0) {
                                    const details = res.failed.map((id) => {
                                        const info = res.errors && res.errors[id];
                                        return info ? (id + ' (' + info.host + '): ' + info.message) : id;
                                    }).join('; ');
                                    window.toast(@json(__('Could not read:')) + ' ' + details + ' (' + days[index] + ')', 'wn');
                                }
                                if (res.truncated) {
                                    window.toast(@json(__('Some machine pages were left. Run the same date again.')) + ' ' + days[index], 'wn');
                                }
                                runMiss(days, index + 1, totals);
                            },
                            error(xhr) {
                                missBtn.disabled = false;
                                missBtn.textContent = missOriginal;
                                missNote.textContent = '';
                                window.toast((xhr.responseJSON && xhr.responseJSON.message) || @json(__('Could not sync missing punches.')) + ' ' + days[index], 'er');
                            }
                        });
                    };
                    missBtn.addEventListener('click', () => {
                        const from = document.getElementById('stMissFrom').value;
                        const to = document.getElementById('stMissTo').value;
                        if (!from || !to || from > to) {
                            window.toast(@json(__('Pick a valid date range.')), 'er');
                            return;
                        }
                        const days = [];
                        for (let d = new Date(from + 'T00:00:00'); d <= new Date(to + 'T00:00:00'); d.setDate(d.getDate() + 1)) {
                            days.push(d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'));
                        }
                        if (days.length > 62) {
                            window.toast(@json(__('Pick at most 62 days at a time.')), 'er');
                            return;
                        }
                        window.askConfirm(
                            @json(__('Read IN and OUT machines for the chosen dates and save scans that HRMS is missing? Existing punches stay.')),
                            {label: @json(__('Sync missing'))}
                        ).then((ok) => {
                            if (!ok) return;
                            missBtn.disabled = true;
                            missBtn.textContent = @json(__('Syncing...'));
                            runMiss(days, 0, {stored: 0, scanned: 0});
                        });
                    });
                }

                sessBtn.addEventListener('click', () => {
                    const from = document.getElementById('stSessFrom').value;
                    const to = document.getElementById('stSessTo').value;
                    if (!from || !to || from > to) {
                        window.toast(@json(__('Pick a valid date range.')), 'er');
                        return;
                    }
                    const days = [];
                    for (let d = new Date(from + 'T00:00:00'); d <= new Date(to + 'T00:00:00'); d.setDate(d.getDate() + 1)) {
                        days.push(d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'));
                    }
                    if (days.length > 400) {
                        window.toast(@json(__('Pick at most 400 days at a time.')), 'er');
                        return;
                    }
                    window.askConfirm(
                        @json(__('Check and rebuild sessions & recalculate worked time for all employees across the selected date range? No punch is removed.')),
                        {label: @json(__('Rebuild & fix'))}
                    ).then((ok) => {
                        if (!ok) return;
                        sessBtn.disabled = true;
                        sessBtn.textContent = @json(__('Checking & fixing...'));
                        if (progBar) progBar.style.width = '4%';
                        run(days, 0, {employees: 0, fixed: 0, filled: 0, sessions: 0, workedMinutes: 0});
                    });
                });
            }

            const outLockSwitch = document.getElementById('out_lock_paused-switch');
            const outLockModalEl = document.getElementById('stOutLockModal');
            if (outLockSwitch && outLockModalEl && window.jQuery && window.bootstrap) {
                const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
                const modal = bootstrap.Modal.getOrCreateInstance(outLockModalEl);
                const pick = document.getElementById('stOutLockPick');
                const applyBtn = document.getElementById('stOutLockApply');
                const list = document.getElementById('stOutLockList');
                const $employee = window.jQuery('#stOutLockEmployee');
                let applying = false;

                const paintSwitch = (paused) => {
                    outLockSwitch.checked = !!paused;
                    const txt = outLockSwitch.parentElement?.querySelector('.rl-txt');
                    if (txt) txt.textContent = paused ? outLockSwitch.dataset.on : outLockSwitch.dataset.off;
                };

                const paintList = (rows) => {
                    if (!list) return;
                    const items = Array.isArray(rows) ? rows : [];
                    list.hidden = items.length === 0;
                    const ul = list.querySelector('ul');
                    if (!ul) return;
                    ul.innerHTML = items.map((row) => (
                        '<li><span></span><button class="btn sm" type="button" data-out-lock-restore="' + row.id + '"></button></li>'
                    )).join('');
                    ul.querySelectorAll('li').forEach((item, index) => {
                        item.querySelector('span').textContent = (items[index].code || '') + ' — ' + (items[index].name || '');
                        item.querySelector('button').textContent = @json(__('Pause again'));
                    });
                };

                const paintStat = (paused, rows) => {
                    const state = document.getElementById('stOutLockStatState');
                    const note = document.getElementById('stOutLockStatNote');
                    const exceptions = Array.isArray(rows) && rows.length > 0;
                    if (state) {
                        state.textContent = paused ? (exceptions ? 'Paused, with exceptions' : 'Paused') : 'On';
                        state.classList.toggle('on', !paused || exceptions);
                    }
                    if (note) {
                        note.textContent = paused
                            ? (exceptions
                                ? @json(__('Most people can go in and out. The listed employee IDs keep the OUT lock.'))
                                : @json(__('IN does not close OUT. Turn this off to use the shift and gate pass again.')))
                            : @json(__('After IN, OUT stays closed until the saved minutes or an approved gate pass.'));
                    }
                };

                const progress = document.getElementById('stOutLockProgress');
                const progressText = document.getElementById('stOutLockProgressText');
                const progressBar = document.getElementById('stOutLockProgressBar');
                const showLockProgress = (done, total) => {
                    if (progress) progress.hidden = false;
                    if (progressText) {
                        progressText.textContent = done + ' / ' + total + ' ' + @json(__('done')) + ', ' + Math.max(0, total - done) + ' ' + @json(__('remaining'));
                    }
                    if (progressBar) progressBar.style.width = total ? Math.round((done / total) * 100) + '%' : '12%';
                };
                const hideLockProgress = () => {
                    if (progress) progress.hidden = true;
                };

                const postLock = (payload) => window.jQuery.ajax({
                    url: @json(route('settings.out-lock.update')),
                    type: 'POST',
                    dataType: 'json',
                    data: payload,
                    headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' }
                });

                const writeLockChunks = (ids) => {
                    const listIds = Array.isArray(ids) ? ids : [];
                    const total = listIds.length;
                    let done = 0;
                    const groups = [];
                    for (let i = 0; i < listIds.length; i += 10) groups.push(listIds.slice(i, i + 10));
                    const next = (index) => {
                        if (index >= groups.length) return window.jQuery.Deferred().resolve().promise();
                        showLockProgress(done, total);
                        showBusy(@json(__('Updating OUT doors')), done + ' / ' + total + ' ' + @json(__('done')) + ', ' + Math.max(0, total - done) + ' ' + @json(__('remaining')), done, total);
                        return postLock({ ids: groups[index] }).then(() => {
                            done += groups[index].length;
                            showLockProgress(done, total);
                            showBusy(@json(__('Updating OUT doors')), done + ' / ' + total + ' ' + @json(__('done')) + ', ' + Math.max(0, total - done) + ' ' + @json(__('remaining')), done, total);
                            return next(index + 1);
                        });
                    };
                    if (!total) return window.jQuery.Deferred().resolve().promise();
                    return next(0);
                };

                const applyState = (res, toast) => {
                    paintSwitch(!!res.paused);
                    paintList(res.enforced || []);
                    paintStat(!!res.paused, res.enforced || []);
                    if (toast && window.toast) window.toast(res.message || @json(__('OUT lock updated.')), 'ok');
                };

                const finishLock = (res, closeModal) => {
                    applyState(res, false);
                    const ids = res.ids || [];
                    if (!ids.length) {
                        hideLockProgress();
                        hideBusy();
                        applyState(res, true);
                        if (closeModal) modal.hide();
                        return;
                    }
                    showBusy(@json(__('Updating OUT doors')), '0 / ' + ids.length + ' ' + @json(__('done')) + ', ' + ids.length + ' ' + @json(__('remaining')), 0, ids.length);
                    writeLockChunks(ids).done(() => {
                        hideLockProgress();
                        hideBusy();
                        applyState(res, true);
                        if (closeModal) modal.hide();
                    }).fail((xhr) => {
                        hideLockProgress();
                        hideBusy();
                        fail(xhr);
                    });
                };

                const fail = (xhr) => {
                    const msg = xhr?.responseJSON?.message
                        || xhr?.responseJSON?.errors?.employee_id?.[0]
                        || @json(__('Could not update OUT lock.'));
                    if (window.toast) window.toast(msg, 'er');
                };

                const initPick = () => {
                    if (!$employee.length || !window.jQuery.fn.select2) return;
                    if ($employee.hasClass('select2-hidden-accessible')) return;
                    $employee.select2({
                        width: '100%',
                        dropdownParent: window.jQuery(outLockModalEl),
                        placeholder: $employee.data('placeholder'),
                        minimumInputLength: 0,
                        ajax: {
                            url: @json(route('settings.out-lock.employees')),
                            dataType: 'json',
                            delay: 200,
                            data: (params) => ({ q: params.term || '' }),
                            processResults: (data) => ({ results: data.results || [] })
                        }
                    });
                };

                outLockModalEl.querySelectorAll('input[name="stOutLockScope"]').forEach((input) => {
                    input.addEventListener('change', () => {
                        const one = outLockModalEl.querySelector('input[name="stOutLockScope"]:checked')?.value === 'one';
                        if (pick) pick.hidden = !one;
                        if (one) initPick();
                    });
                });

                outLockSwitch.addEventListener('change', () => {
                    if (applying) return;
                    if (outLockSwitch.checked) {
                        applying = true;
                        showBusy(@json(__('Pausing OUT lock')), @json(__('Please wait. Each employee OUT door is updated in turn.')), 0, 0);
                        postLock({ paused: 1, scope: 'all', defer: 1 }).done((res) => {
                            finishLock(res, false);
                        }).fail((xhr) => {
                            paintSwitch(false);
                            hideBusy();
                            fail(xhr);
                        }).always(() => {
                            applying = false;
                        });
                        return;
                    }
                    paintSwitch(true);
                    const all = outLockModalEl.querySelector('input[name="stOutLockScope"][value="all"]');
                    if (all) all.checked = true;
                    if (pick) pick.hidden = true;
                    modal.show();
                });

                applyBtn?.addEventListener('click', () => {
                    const scope = outLockModalEl.querySelector('input[name="stOutLockScope"]:checked')?.value || 'all';
                    const employeeId = $employee.val();
                    if (scope === 'one' && !employeeId) {
                        window.toast(@json(__('Select one employee.')), 'er');
                        return;
                    }
                    applying = true;
                    applyBtn.disabled = true;
                    const payload = { paused: 0, scope: scope };
                    if (scope === 'one') payload.employee_id = employeeId;
                    else payload.defer = 1;
                    postLock(payload).done((res) => {
                        finishLock(res, true);
                    }).fail(fail).always(() => {
                        applying = false;
                        applyBtn.disabled = false;
                    });
                });

                list?.addEventListener('click', (event) => {
                    const btn = event.target.closest('[data-out-lock-restore]');
                    if (!btn) return;
                    applying = true;
                    postLock({ paused: 1, scope: 'one', employee_id: btn.getAttribute('data-out-lock-restore') })
                        .done(applyState)
                        .fail(fail)
                        .always(() => { applying = false; });
                });
            }

            const ipHost = document.getElementById('stPublicIps');
            const ipAdd = document.getElementById('stAddPublicIp');
            if (ipHost && ipAdd) {
                const addRow = (val) => {
                    const row = document.createElement('div');
                    row.className = 'st-ip-row';
                    row.style.cssText = 'display:flex;gap:8px;align-items:center';
                    const input = document.createElement('input');
                    input.className = 'form-control';
                    input.type = 'text';
                    input.name = 'hikvision_public_ips[]';
                    input.value = val || '';
                    input.placeholder = 'e.g. 103.84.105.236';
                    input.inputMode = 'decimal';
                    input.setAttribute('aria-label', @json(__('Public IP')));
                    const btn = document.createElement('button');
                    btn.className = 'btn sm';
                    btn.type = 'button';
                    btn.setAttribute('data-remove-ip', '');
                    btn.setAttribute('aria-label', @json(__('Remove')));
                    btn.innerHTML = '&times;';
                    row.append(input, btn);
                    ipHost.appendChild(row);
                    return input;
                };
                ipAdd.addEventListener('click', () => {
                    addRow('').focus();
                });
                ipHost.addEventListener('click', (event) => {
                    const btn = event.target.closest('[data-remove-ip]');
                    if (!btn) return;
                    ipHost.dispatchEvent(new Event('input', { bubbles: true }));
                    const rows = ipHost.querySelectorAll('.st-ip-row');
                    const row = btn.closest('.st-ip-row');
                    if (rows.length <= 1 && row) {
                        const input = row.querySelector('input');
                        if (input) input.value = '';
                        return;
                    }
                    row?.remove();
                });
            }
        })();
    </script>
@endpush
