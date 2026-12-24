@once
    @push('scripts')
        <script>
            (function ($) {
                if (!$) return;
                const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

                const liveState = {};
                const refreshOverviewKpis = function () {
                    const totalEl = document.getElementById('dvLiveUsersTotal');
                    const gapEl = document.getElementById('dvLiveGap');
                    const tiles = Object.values(liveState);
                    if (totalEl) {
                        const onlineTiles = tiles.filter((item) => item && item.online && typeof item.users === 'number');
                        if (onlineTiles.length) {
                            const sum = onlineTiles.reduce((acc, item) => acc + item.users, 0);
                            totalEl.textContent = sum.toLocaleString();
                        } else if (tiles.length && tiles.every((item) => item && item.done)) {
                            totalEl.textContent = 'Offline';
                        }
                    }
                    if (gapEl) {
                        const inDev = tiles.find((item) => item && item.role === 'in' && item.online);
                        const outDev = tiles.find((item) => item && item.role === 'out' && item.online);
                        if (inDev && outDev && typeof inDev.users === 'number' && typeof outDev.users === 'number') {
                            const userGap = Math.abs(inDev.users - outDev.users);
                            const faceGap = Math.abs((inDev.faces || 0) - (outDev.faces || 0));
                            const fingerGap = Math.abs((inDev.fingers || 0) - (outDev.fingers || 0));
                            gapEl.textContent = userGap === 0 && faceGap === 0 && fingerGap === 0
                                ? 'Matched'
                                : (userGap + ' users · ' + faceGap + ' faces · ' + fingerGap + ' fingers');
                        } else if (tiles.length >= 2 && tiles.every((item) => item && item.done)) {
                            gapEl.textContent = '—';
                        }
                    }
                };

                const loadDeviceStats = function (tile) {
                    const url = tile.getAttribute('data-device-stats');
                    if (!url) return $.Deferred().resolve().promise();
                    const id = tile.getAttribute('data-device-id');
                    const role = tile.getAttribute('data-device-role') || '';
                    const badge = tile.querySelector('[data-device-badge]');
                    const checked = tile.querySelector('[data-device-checked]');
                    const countsBox = tile.querySelector('[data-device-counts]');
                    if (countsBox) {
                        countsBox.querySelectorAll('[data-count]').forEach((el) => { el.textContent = '…'; });
                    }

                    return $.ajax({
                        url: url,
                        method: 'GET',
                        timeout: 12000,
                        headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                    }).done(function (res) {
                        liveState[id] = {
                            done: true,
                            role: role,
                            online: !!(res && res.online),
                            users: res && typeof res.users === 'number' ? res.users : null,
                            faces: res && typeof res.faces === 'number' ? res.faces : null,
                            fingers: res && typeof res.fingers === 'number' ? res.fingers : null,
                        };
                        if (badge) {
                            badge.className = 'b ' + (res && res.online ? 'ok' : 'er');
                            badge.textContent = res && res.online ? 'Online' : 'Offline';
                        }
                        if (checked && res && res.checked_at) {
                            checked.textContent = res.checked_at;
                        }
                        if (countsBox) {
                            const setVal = function (key, val) {
                                const el = countsBox.querySelector('[data-count="' + key + '"]');
                                if (el) el.textContent = typeof val === 'number' ? val.toLocaleString() : '—';
                            };
                            setVal('users', res ? res.users : null);
                            setVal('faces', res ? res.faces : null);
                            setVal('fingers', res ? res.fingers : null);
                        }
                        refreshOverviewKpis();
                    }).fail(function () {
                        liveState[id] = { done: true, role: role, online: false, users: null, faces: null, fingers: null };
                        if (countsBox) {
                            countsBox.querySelectorAll('[data-count]').forEach((el) => { el.textContent = '—'; });
                        }
                        refreshOverviewKpis();
                    });
                };

                const loadAllDeviceStats = function () {
                    const btn = document.getElementById('dvRefreshCounts');
                    if (btn) btn.disabled = true;
                    const calls = [];
                    document.querySelectorAll('.dv-tile[data-device-stats]').forEach(function (tile) {
                        calls.push(loadDeviceStats(tile));
                    });
                    $.when.apply($, calls).always(function () {
                        if (btn) btn.disabled = false;
                    });
                };

                window.dvReloadDeviceCounts = loadAllDeviceStats;
                loadAllDeviceStats();
                $(document).on('click', '#dvRefreshCounts', loadAllDeviceStats);

                const transferCard = document.getElementById('dvTransferCard');
                if (transferCard) {
                    const copyNode = document.getElementById('dvTransferCopy');
                    let copy = {};
                    try {
                        copy = copyNode ? JSON.parse(copyNode.textContent || '{}') : {};
                    } catch (e) {
                        copy = {};
                    }
                    const say = function (key, fallback) {
                        return copy[key] || fallback;
                    };
                    const fill = function (template, values) {
                        return String(template || '').replace(/:([a-z]+)/g, function (_, name) {
                            return values[name] != null ? String(values[name]) : '';
                        });
                    };
                    const $source = $('#dvTransferSource');
                    const $target = $('#dvTransferTarget');
                    const $scope = $('#dvTransferScope');
                    const $mode = $('#dvTransferMode');
                    const $start = $('#dvTransferStart');
                    const $pause = $('#dvTransferPause');
                    const $stop = $('#dvTransferStop');
                    const $swap = $('#dvTransferSwap');
                    const $progress = $('#dvTransferProgress');
                    const $summary = $('#dvTransferSummaryText');
                    const $percent = $('#dvTransferPercent');
                    const $bar = $('#dvTransferBar');
                    const $meter = $('#dvTransferMeter');
                    const $processed = $('#dvStatProcessed');
                    const $synced = $('#dvStatSynced');
                    const $failed = $('#dvStatFailed');
                    const $current = $('#dvStatCurrent');
                    const $errors = $('#dvTransferErrors');
                    const $result = $('#dvTransferResult');

                    let running = false;
                    let paused = false;
                    let stopped = false;
                    let activeSession = null;

                    const setPercent = function (pct) {
                        $percent.text(pct + '%');
                        $bar.css('width', pct + '%');
                        $meter.attr('aria-valuenow', String(pct));
                    };

                    const setControlsLocked = function (locked) {
                        $source.prop('disabled', locked);
                        $target.prop('disabled', locked);
                        $scope.prop('disabled', locked);
                        $mode.prop('disabled', locked);
                        $swap.prop('disabled', locked);
                        $start.prop('disabled', locked);
                        $pause.prop('hidden', !locked);
                        $stop.prop('hidden', !locked);
                    };

                    const appendErrors = function (list) {
                        if (!list || !list.length) return;
                        $errors.prop('hidden', false);
                        list.forEach(function (item) {
                            const row = $('<div class="dv-err-row"></div>');
                            const title = $('<b></b>').text((item.code || '') + (item.name ? ' · ' + item.name : ''));
                            const msg = $('<span></span>').text(item.error || say('failed', 'Sync failed.'));
                            row.append(title, msg);
                            $errors.append(row);
                        });
                    };

                    const showResult = function (message, kind) {
                        $result
                            .prop('hidden', false)
                            .removeClass('is-ok is-er is-wn')
                            .addClass(kind === 'er' ? 'is-er' : (kind === 'wn' ? 'is-wn' : 'is-ok'))
                            .text(message);
                    };

                    const finishTransfer = function (message, kind) {
                        running = false;
                        paused = false;
                        activeSession = null;
                        $pause.text(say('pause', 'Pause'));
                        setControlsLocked(false);
                        $current.text(say('done', 'Done'));
                        showResult(message, kind || 'ok');
                        if (window.toast) window.toast(message, kind || 'ok', kind === 'er' ? 8000 : 6000);
                        loadAllDeviceStats();
                    };

                    const runStep = function () {
                        if (!running || stopped || paused || !activeSession) return;
                        $.ajax({
                            url: transferCard.getAttribute('data-step'),
                            method: 'POST',
                            timeout: 120000,
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                            data: {
                                _token: csrf,
                                source_id: activeSession.source_id,
                                target_id: activeSession.target_id,
                                sync_id: activeSession.sync_id,
                                offset: activeSession.offset,
                                batch_size: activeSession.batch_size,
                            },
                        }).done(function (res) {
                            if (!running || stopped) return;
                            if (typeof res.offset === 'number') {
                                activeSession.offset = res.offset;
                            }
                            activeSession.synced += res.synced || 0;
                            activeSession.failed += res.failed || 0;

                            const total = typeof res.total === 'number' ? res.total : (activeSession.total || 0);
                            const pct = total > 0 ? Math.min(100, Math.round((activeSession.offset / total) * 100)) : 100;
                            setPercent(pct);
                            $processed.text(activeSession.offset.toLocaleString() + ' / ' + total.toLocaleString());
                            $synced.text(activeSession.synced.toLocaleString());
                            $failed.text(activeSession.failed.toLocaleString());
                            $current.text((res.current && res.current.length) ? res.current.join(', ') : '—');
                            appendErrors(res.errors);

                            if (res.done) {
                                const failed = activeSession.failed;
                                const msg = failed
                                    ? fill(say('partial', 'Sync finished. :synced copied, :failed failed.'), {
                                        synced: activeSession.synced,
                                        failed: failed,
                                    })
                                    : fill(say('complete', 'Sync complete. :count copied to the target device.'), {
                                        count: activeSession.synced,
                                    });
                                finishTransfer(msg, failed ? 'er' : 'ok');
                                return;
                            }

                            if (!paused && !stopped) {
                                setTimeout(runStep, 120);
                            }
                        }).fail(function (xhr) {
                            if (stopped) return;
                            const msg = (xhr.responseJSON && xhr.responseJSON.message) || say('interrupted', 'Sync interrupted. Click Start sync to resume.');
                            $summary.text(msg);
                            finishTransfer(msg, 'er');
                        });
                    };

                    $swap.on('click', function () {
                        const s = $source.val();
                        $source.val($target.val());
                        $target.val(s);
                    });

                    $pause.on('click', function () {
                        if (!running) return;
                        paused = !paused;
                        $pause.text(paused ? say('resume', 'Resume') : say('pause', 'Pause'));
                        if (paused) {
                            $current.text(say('paused', 'Paused'));
                        } else {
                            runStep();
                        }
                    });

                    $stop.on('click', function () {
                        if (!running) return;
                        stopped = true;
                        finishTransfer(fill(say('stopped', 'Sync stopped at :done of :total.'), {
                            done: activeSession ? activeSession.offset : 0,
                            total: activeSession ? activeSession.total : 0,
                        }), 'wn');
                    });

                    $start.on('click', function () {
                        if (running) return;
                        const sourceId = $source.val();
                        const targetId = $target.val();
                        if (!sourceId || !targetId || sourceId === targetId) {
                            const same = say('choose', 'Choose two different devices to sync.');
                            showResult(same, 'er');
                            $progress.prop('hidden', false);
                            if (window.toast) window.toast(same, 'er');
                            return;
                        }

                        running = true;
                        paused = false;
                        stopped = false;
                        setControlsLocked(true);
                        $progress.prop('hidden', false);
                        $errors.prop('hidden', true).empty();
                        $result.prop('hidden', true).text('');
                        setPercent(0);
                        $processed.text('0 / …');
                        $synced.text('0');
                        $failed.text('0');
                        $current.text(say('reading', 'Reading device lists…'));
                        $summary.text(say('scanning', 'Scanning source and target terminals…'));

                        $.ajax({
                            url: transferCard.getAttribute('data-prepare'),
                            method: 'POST',
                            timeout: 180000,
                            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                            data: {
                                _token: csrf,
                                source_id: sourceId,
                                target_id: targetId,
                                mode: $mode.val(),
                                scope: $scope.val(),
                            },
                        }).done(function (prep) {
                            if (stopped) return;
                            const total = prep.queued || 0;
                            $summary.text(
                                say('source', 'Source') + ': ' + (prep.source_total || 0).toLocaleString()
                                + ' · ' + say('target', 'Target') + ': ' + (prep.target_total || 0).toLocaleString()
                                + ' · ' + say('matched', 'Already matched') + ': ' + (prep.already_matched || 0).toLocaleString()
                                + ' · ' + say('queued', 'To sync') + ': ' + total.toLocaleString()
                            );
                            if (total === 0) {
                                setPercent(100);
                                $processed.text('0 / 0');
                                finishTransfer(say('matchedDone', 'Target device already matches the source.'), 'ok');
                                return;
                            }
                            activeSession = {
                                source_id: sourceId,
                                target_id: targetId,
                                sync_id: prep.sync_id,
                                offset: 0,
                                total: total,
                                batch_size: prep.batch_size || 3,
                                synced: 0,
                                failed: 0,
                            };
                            if (paused) {
                                $current.text(say('paused', 'Paused'));
                                return;
                            }
                            runStep();
                        }).fail(function (xhr) {
                            if (stopped) return;
                            const msg = (xhr.responseJSON && xhr.responseJSON.message) || say('unread', 'Could not read devices.');
                            $summary.text(msg);
                            finishTransfer(msg, 'er');
                        });
                    });
                }

                document.addEventListener('submit', function (event) {
                    const form = event.target.closest('form[data-sync]');
                    if (!form) return;
                        if (form.dataset.confirmed !== '1' || form.dataset.syncing === '1') {
                            return;
                        }
                        event.preventDefault();
                        const button = form.querySelector('button');
                        const label = button ? button.textContent : '';
                        const totals = { added: 0, faces: 0, fingers: 0, copied: 0, failed: 0 };
                        let listed = false;
                        form.dataset.syncing = '1';
                        if (button) button.disabled = true;

                        const finish = function (message, kind) {
                            if (window.toast) window.toast(message, kind || '', kind === 'er' ? 9000 : 4000);
                            form.dataset.syncing = '';
                            form.dataset.confirmed = '';
                            if (button) {
                                button.disabled = false;
                                button.textContent = label;
                            }
                            loadAllDeviceStats();
                        };

                        const step = function (offset) {
                            $.ajax({
                                url: form.action,
                                method: 'POST',
                                data: { _token: csrf, offset: offset },
                                headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' },
                                timeout: 70000
                            }).done(function (data) {
                                totals.added += data.added || 0;
                                totals.faces += data.faces || 0;
                                totals.fingers += data.fingers || 0;
                                totals.copied += data.copied || 0;
                                totals.failed += data.failed || 0;
                                if (button) button.textContent = (data.offset || 0) + ' / ' + (data.total || 0);
                                if (!data.done) {
                                    if (data.phase === 'listed') {
                                        if (listed) {
                                            finish('Sync stopped. Press Sync people again to continue.', 'er');
                                            return;
                                        }
                                        listed = true;
                                        step(0);
                                        return;
                                    }
                                    step(data.offset || 0);
                                    return;
                                }
                                let message = 'Employees added: ' + totals.added + '. Faces saved: ' + totals.faces + '. Fingers saved: ' + totals.fingers + '. Copied to other terminals: ' + totals.copied + '.';
                                if (totals.failed > 0) message += ' ' + totals.failed + ' copies did not reach a terminal.';
                                finish(message);
                            }).fail(function (xhr) {
                                const message = xhr.responseJSON && xhr.responseJSON.message ? xhr.responseJSON.message : 'Sync stopped. Press Sync people again to continue.';
                                finish(message, 'er');
                            });
                        };

                        if (window.toast) window.toast('Reading the terminal. Stay on this page.');
                        step(0);
                });
            })(window.jQuery);
        </script>
    @endpush
@endonce
