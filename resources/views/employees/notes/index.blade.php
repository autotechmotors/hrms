@extends('layouts.app')
@section('title', __('Employee Notes'))
@section('content')
    <div class="ph">
        <div>
            <h1>{{ __('Employee Notes') }}</h1>
            <p>{{ __('Important hierarchy notes with downward delivery and automatic Head & Owner notifications.') }}</p>
        </div>
        <div class="ac">
            <a class="btn" href="{{ route('notifications.index') }}">{{ __('Notifications') }}</a>
        </div>
    </div>

    <div class="en-stats g c4">
        <div class="card kp">
            <small>{{ __('Unread Notes') }}</small>
            <b data-en-stat="unread">{{ $stats['unread'] }}</b>
            <span>{{ __('Waiting for your review') }}</span>
        </div>
        <div class="card kp">
            <small>{{ __('Inbox Total') }}</small>
            <b data-en-stat="received">{{ $stats['received'] }}</b>
            <span>{{ __('Direct & team updates') }}</span>
        </div>
        <div class="card kp">
            <small>{{ __('Sent by You') }}</small>
            <b data-en-stat="sent">{{ $stats['sent'] }}</b>
            <span>{{ __('Notes shared with your team') }}</span>
        </div>
        <div class="card kp">
            <small>{{ __('Your Team Reach') }}</small>
            <b data-en-stat="team">{{ $stats['team_size'] }}</b>
            <span>{{ $stats['team_size'] > 0 ? __('Employees assigned below you') : __('Leaf / individual role') }}</span>
        </div>
    </div>

    @if(!empty($compose['can_compose']) && !empty($notePerms['create']))
        @include('employees.notes._compose', ['compose' => $compose, 'preselectEmployeeId' => $preselectEmployeeId])
    @endif

    <section class="card en-board">
        <header class="en-board-head">
            <div class="en-tabs" role="tablist" aria-label="{{ __('Filter notes') }}">
                @if(!empty($notePerms['view']))
                    <button type="button" class="en-tab {{ $tab === 'inbox' ? 'is-on' : '' }}" data-tab="inbox">{{ __('Inbox') }}</button>
                @endif
                @if(!empty($compose['can_compose']) || $stats['sent'] > 0 || !empty($notePerms['create']) || !empty($notePerms['edit']) || !empty($notePerms['delete']))
                    <button type="button" class="en-tab {{ $tab === 'sent' ? 'is-on' : '' }}" data-tab="sent">{{ __('Sent by Me') }}</button>
                @endif
                @if(!empty($notePerms['view']))
                    <button type="button" class="en-tab {{ $tab === 'unread' ? 'is-on' : '' }}" data-tab="unread">{{ __('Unread') }}</button>
                    <button type="button" class="en-tab {{ $tab === 'pinned' ? 'is-on' : '' }}" data-tab="pinned">{{ __('Pinned') }}</button>
                @endif
                @if(!empty($notePerms['manage']))
                    <button type="button" class="en-tab {{ $tab === 'all' ? 'is-on' : '' }}" data-tab="all">{{ __('All Notes') }}</button>
                @endif
            </div>

            <div class="en-filters">
                <select class="in en-prio-select" id="enPriorityFilter" data-native aria-label="{{ __('Priority') }}">
                    <option value="">{{ __('All priorities') }}</option>
                    <option value="urgent" @selected($priority === 'urgent')>{{ __('Urgent') }}</option>
                    <option value="important" @selected($priority === 'important')>{{ __('Important') }}</option>
                    <option value="normal" @selected($priority === 'normal')>{{ __('Normal') }}</option>
                </select>
                <div class="en-search-box">
                    <x-i name="search" :size="15" />
                    <input class="in en-search-in" type="search" id="enSearch" value="{{ $q }}" placeholder="{{ __('Search notes, sender, or target…') }}" autocomplete="off">
                </div>
            </div>
        </header>

        <div id="enFeed">
            @include('employees.notes._list', ['notes' => $notes, 'tab' => $tab, 'notePerms' => $notePerms, 'highlightId' => $highlightId])
        </div>
    </section>

    @if(!empty($notePerms['edit']))
        <div class="modal fade" id="enEditModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <form class="modal-content" id="enEditForm">
                    <div class="modal-header">
                        <h5 class="modal-title">{{ __('Edit Note') }}</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body en-compose-body">
                        <div class="en-field">
                            <label for="enEditTitle">{{ __('Note Title') }} <em>*</em></label>
                            <input class="in" type="text" id="enEditTitle" name="title" maxlength="160" required>
                        </div>
                        <div class="en-field">
                            <label for="enEditPriority">{{ __('Priority') }}</label>
                            <select class="in" id="enEditPriority" name="priority" data-native>
                                <option value="normal">{{ __('Normal') }}</option>
                                <option value="important">{{ __('Important') }}</option>
                                <option value="urgent">{{ __('Urgent') }}</option>
                            </select>
                        </div>
                        <div class="en-field">
                            <label for="enEditBody">{{ __('Message / Instructions') }} <em>*</em></label>
                            <textarea class="in en-textarea" id="enEditBody" name="body" rows="4" maxlength="4000" required></textarea>
                        </div>
                        <label class="en-pin-check">
                            <input type="checkbox" id="enEditPinned" name="is_pinned" value="1">
                            <span>{{ __('Pin note to top') }}</span>
                        </label>
                    </div>
                    <div class="modal-footer">
                        <button class="btn" type="button" data-bs-dismiss="modal">{{ __('Cancel') }}</button>
                        <button class="btn pr" type="submit" id="enEditSaveBtn">{{ __('Save changes') }}</button>
                    </div>
                </form>
            </div>
        </div>
    @endif

    @if(!empty($notePerms['readers']))
        <div class="modal fade" id="enReadersModal" tabindex="-1" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered modal-lg">
                <div class="modal-content">
                    <div class="modal-header">
                        <div>
                            <h5 class="modal-title" id="enReadersTitle">{{ __('Note Readers') }}</h5>
                            <p class="sg-modal-sub" id="enReadersSub"></p>
                        </div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="{{ __('Close') }}"></button>
                    </div>
                    <div class="modal-body" id="enReadersBody">
                        <p class="en-empty-text">{{ __('Loading…') }}</p>
                    </div>
                </div>
            </div>
        </div>
    @endif
@endsection

@push('scripts')
<script>
(function ($) {
    var indexUrl = @json(route('notes.index'));
    var storeUrl = @json(route('notes.store'));
    var unreadBadgeUrl = @json(route('notifications.unread'));
    var csrf = $('meta[name="csrf-token"]').attr('content');
    var currentTab = @json($tab);
    var feedReq = null;
    var searchTimer = null;

    function syncHeaderBell() {
        $.getJSON(unreadBadgeUrl).done(function (res) {
            if (typeof res.count !== 'number') return;
            document.querySelectorAll('[data-notif-count]').forEach(function (el) {
                el.textContent = res.count > 99 ? '99+' : String(res.count);
                el.classList.toggle('show', res.count > 0);
            });
        });
    }

    function applyStats(stats) {
        if (!stats) return;
        if (stats.unread !== undefined) $('[data-en-stat="unread"]').text(stats.unread);
        if (stats.received !== undefined) $('[data-en-stat="received"]').text(stats.received);
        if (stats.sent !== undefined) $('[data-en-stat="sent"]').text(stats.sent);
        if (stats.team_size !== undefined) $('[data-en-stat="team"]').text(stats.team_size);
    }

    function loadFeed(page) {
        if (feedReq && feedReq.readyState !== 4) {
            feedReq.abort();
        }
        var params = {
            partial: 1,
            tab: currentTab,
            priority: $('#enPriorityFilter').val() || '',
            q: $('#enSearch').val() || '',
            page: page || 1
        };
        $('#enFeed').addClass('is-loading');
        var req = $.ajax({
            url: indexUrl,
            data: params,
            headers: { 'X-Requested-With': 'XMLHttpRequest' }
        });
        feedReq = req;
        req.done(function (html) {
            if (req !== feedReq) return;
            $('#enFeed').html(html).removeClass('is-loading');
            var nextUrl = new URL(indexUrl, window.location.origin);
            if (currentTab !== 'inbox') nextUrl.searchParams.set('tab', currentTab);
            if (params.priority) nextUrl.searchParams.set('priority', params.priority);
            if (params.q) nextUrl.searchParams.set('q', params.q);
            if (params.page > 1) nextUrl.searchParams.set('page', params.page);
            window.history.replaceState({}, '', nextUrl.pathname + nextUrl.search);
        }).fail(function (_xhr, status) {
            if (status === 'abort') return;
            $('#enFeed').removeClass('is-loading');
            window.toast(@json(__('Could not load notes.')), 'er');
        });
    }

    function updateDeliveryPreview() {
        var box = $('#enDeliveryPreview');
        if (!box.length) return;
        var mode = $('#enTargetTypeInput').val() || 'all_team';
        var count = 0;
        if (mode === 'all_team') {
            count = Number(box.data('all-count') || 0);
        } else if (mode === 'department') {
            $('#enDeptSelect option:selected').each(function () {
                count += Number($(this).data('count') || 0);
            });
        } else if (mode === 'role') {
            $('#enRoleSelect option:selected').each(function () {
                count += Number($(this).data('count') || 0);
            });
        } else if (mode === 'employee') {
            count = $('#enEmpSelect option:selected').length;
        }
        box.text(count + ' ' + (count === 1 ? @json(__('team member selected')) : @json(__('team members selected'))));
    }

    function initVisibleSelects() {
        if (window.HRMS && typeof window.HRMS.initSelect2 === 'function') {
            window.HRMS.initSelect2('#enComposeCard');
        }
    }

    $('#enToggleCompose').on('click', function () {
        var body = $('#enComposeForm');
        var isHidden = body.prop('hidden');
        body.prop('hidden', !isHidden);
        $(this).attr('aria-expanded', isHidden ? 'true' : 'false')
            .find('span').text(isHidden ? @json(__('Hide form')) : @json(__('New Note')));
        if (isHidden) {
            initVisibleSelects();
        }
    });

    $('.en-prio-btn').on('click', function () {
        $('.en-prio-btn').removeClass('is-on');
        $(this).addClass('is-on');
        $('#enPriorityInput').val($(this).data('prio'));
    });

    $('.en-tbtn').on('click', function () {
        var next = $(this).data('target');
        $('#enTargetTypeInput').val(next);
        $('.en-tbtn').removeClass('is-on');
        $(this).addClass('is-on');
        $('.en-target-pane').prop('hidden', true).filter('[data-pane="' + next + '"]').prop('hidden', false);
        initVisibleSelects();
        updateDeliveryPreview();
    });

    $('#enDeptSelect, #enRoleSelect, #enEmpSelect').on('change', updateDeliveryPreview);

    $('#enComposeForm').on('submit', function (event) {
        event.preventDefault();
        var btn = $('#enSendBtn');
        if (btn.prop('disabled')) return;

        var mode = $('#enTargetTypeInput').val() || 'all_team';
        var data = {
            _token: csrf,
            title: $('#enTitle').val(),
            body: $('#enBody').val(),
            priority: $('#enPriorityInput').val() || 'important',
            target_type: mode,
            is_pinned: $('#enPinCheck').is(':checked') ? 1 : 0
        };
        if (mode === 'department') data.department_ids = $('#enDeptSelect').val() || [];
        if (mode === 'role') data.role_ids = $('#enRoleSelect').val() || [];
        if (mode === 'employee') data.employee_ids = $('#enEmpSelect').val() || [];

        btn.prop('disabled', true);
        $.ajax({
            url: storeUrl,
            method: 'POST',
            data: data,
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        }).done(function (res) {
            window.toast(res.message || @json(__('Note sent.')), 'ok');
            applyStats(res.stats);
            $('#enTitle').val('');
            $('#enBody').val('');
            $('#enPinCheck').prop('checked', false);
            $('#enDeptSelect, #enRoleSelect, #enEmpSelect').val(null).trigger('change');
            currentTab = 'sent';
            $('.en-tab').removeClass('is-on').filter('[data-tab="sent"]').addClass('is-on');
            loadFeed(1);
            syncHeaderBell();
        }).fail(function (xhr) {
            var json = xhr.responseJSON || {};
            var firstErr = json.errors ? Object.values(json.errors).flat()[0] : null;
            window.toast(firstErr || json.message || @json(__('Could not send note.')), 'er');
        }).always(function () {
            btn.prop('disabled', false);
        });
    });

    $('.en-tab').on('click', function () {
        var next = $(this).data('tab');
        if (currentTab === next) return;
        currentTab = next;
        $('.en-tab').removeClass('is-on');
        $(this).addClass('is-on');
        loadFeed(1);
    });

    $('#enPriorityFilter').on('change', function () {
        loadFeed(1);
    });

    $('#enSearch').on('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(function () { loadFeed(1); }, 260);
    });

    $(document).on('click', '#enFeed .pgn a', function (event) {
        event.preventDefault();
        var u = new URL(this.href, window.location.origin);
        loadFeed(u.searchParams.get('page') || 1);
    });

    $(document).on('click', '.en-mark-read', function () {
        var btn = $(this);
        $.post(btn.data('url'), { _token: csrf }).done(function (res) {
            var card = btn.closest('.en-note-card');
            card.removeClass('is-unread').find('.en-unread-dot').remove();
            btn.remove();
            $('[data-en-stat="unread"]').text(res.unread_notes);
            syncHeaderBell();
        });
    });

    $(document).on('click', '.en-ack-btn', function () {
        var btn = $(this);
        $.post(btn.data('url'), { _token: csrf }).done(function (res) {
            var card = btn.closest('.en-note-card');
            card.removeClass('is-unread').find('.en-unread-dot').remove();
            card.find('.en-mark-read').remove();
            btn.replaceWith('<span class="en-acked-tag">' + @json(__('Acknowledged')) + '</span>');
            $('[data-en-stat="unread"]').text(res.unread_notes);
            window.toast(res.message || @json(__('Note acknowledged.')), 'ok');
            syncHeaderBell();
        });
    });

    $(document).on('click', '.en-pin-btn', function () {
        var btn = $(this);
        $.ajax({
            url: btn.data('url'),
            method: 'POST',
            data: { _token: csrf, _method: 'PATCH' }
        }).done(function (res) {
            window.toast(res.message, 'ok');
            loadFeed(1);
        }).fail(function (xhr) {
            var json = xhr.responseJSON || {};
            window.toast(json.message || @json(__('Could not update pin.')), 'er');
        });
    });

    $(document).on('click', '.en-edit-btn', function () {
        var btn = $(this);
        var modalEl = document.getElementById('enEditModal');
        var form = $('#enEditForm');
        if (!modalEl || !form.length) return;
        form.data('url', btn.data('url'));
        $('#enEditTitle').val(btn.attr('data-title') || '');
        $('#enEditBody').val(btn.attr('data-body') || '');
        $('#enEditPriority').val(btn.attr('data-priority') || 'important');
        $('#enEditPinned').prop('checked', btn.attr('data-pinned') === '1');
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    });

    $('#enEditForm').on('submit', function (event) {
        event.preventDefault();
        var form = $(this);
        var saveBtn = $('#enEditSaveBtn');
        var url = form.data('url');
        if (!url || saveBtn.prop('disabled')) return;
        saveBtn.prop('disabled', true);
        $.ajax({
            url: url,
            method: 'POST',
            data: {
                _token: csrf,
                _method: 'PUT',
                title: $('#enEditTitle').val(),
                body: $('#enEditBody').val(),
                priority: $('#enEditPriority').val(),
                is_pinned: $('#enEditPinned').is(':checked') ? 1 : 0
            },
            headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json' }
        }).done(function (res) {
            var modalEl = document.getElementById('enEditModal');
            if (modalEl) bootstrap.Modal.getOrCreateInstance(modalEl).hide();
            window.toast(res.message || @json(__('Note updated.')), 'ok');
            applyStats(res.stats);
            loadFeed(1);
        }).fail(function (xhr) {
            var json = xhr.responseJSON || {};
            var firstErr = json.errors ? Object.values(json.errors).flat()[0] : null;
            window.toast(firstErr || json.message || @json(__('Could not update note.')), 'er');
        }).always(function () {
            saveBtn.prop('disabled', false);
        });
    });

    $(document).on('click', '.en-del-btn', function () {
        var btn = $(this);
        var msg = btn.data('confirm') || @json(__('Delete this note?'));
        window.askConfirm(msg, function () {
            $.ajax({
                url: btn.data('url'),
                method: 'POST',
                data: { _token: csrf, _method: 'DELETE' }
            }).done(function (res) {
                window.toast(res.message || @json(__('Note deleted.')), 'ok');
                applyStats(res.stats);
                loadFeed(1);
            }).fail(function () {
                window.toast(@json(__('Could not delete note.')), 'er');
            });
        });
    });

    $(document).on('click', '.en-readers-btn', function () {
        var url = $(this).data('url');
        var modalEl = document.getElementById('enReadersModal');
        if (!modalEl) return;
        $('#enReadersTitle').text(@json(__('Note Readers')));
        $('#enReadersSub').text('');
        $('#enReadersBody').html('<p class="en-empty-text">' + @json(__('Loading…')) + '</p>');
        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.show();
        $.getJSON(url).done(function (res) {
            $('#enReadersTitle').text(res.title || @json(__('Note Readers')));
            $('#enReadersSub').text((res.target_summary || '') + ' · ' + res.read_count + '/' + res.total + ' read · ' + res.ack_count + ' acknowledged');
            if (!res.rows || !res.rows.length) {
                $('#enReadersBody').html('<p class="en-empty-text">' + @json(__('No recipients recorded.')) + '</p>');
                return;
            }
            var html = '<div class="tw"><table class="en-readers-tbl"><thead><tr><th>Employee</th><th>Role / Dept</th><th>Scope</th><th>Status</th></tr></thead><tbody>';
            res.rows.forEach(function (r) {
                var scopeBadge = r.kind === 'oversight'
                    ? '<span class="en-pill is-oversight">Head / Owner</span>'
                    : '<span class="en-pill is-direct">Recipient</span>';
                var statusBadge = r.acknowledged
                    ? '<span class="b ok">Acknowledged</span>'
                    : (r.read ? '<span class="b info">Read (' + (r.read_at || '') + ')</span>' : '<span class="b wn">Unread</span>');
                html += '<tr><td><b>' + $('<div>').text(r.name).html() + '</b>' + (r.code ? ' <small class="text-muted">(' + $('<div>').text(r.code).html() + ')</small>' : '') + '</td>'
                    + '<td>' + $('<div>').text(r.role + ' · ' + r.department).html() + '</td>'
                    + '<td>' + scopeBadge + '</td>'
                    + '<td>' + statusBadge + '</td></tr>';
            });
            html += '</tbody></table></div>';
            $('#enReadersBody').html(html);
        }).fail(function () {
            $('#enReadersBody').html('<p class="en-empty-text">' + @json(__('Could not load readers.')) + '</p>');
        });
    });

    updateDeliveryPreview();
    $(function () { initVisibleSelects(); });
})(jQuery);
</script>
@endpush
