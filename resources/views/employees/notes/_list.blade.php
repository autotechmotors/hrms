@php
    $user = auth()->user();
    $userId = (int) ($user?->id ?? 0);
    $isSuperAdmin = $user?->isSuperAdmin() ?? false;
    $perms = $notePerms ?? ($user ? app(\App\Services\Employees\EmployeeNoteService::class)->permissions($user) : [
        'view' => false,
        'create' => false,
        'edit' => false,
        'delete' => false,
        'readers' => false,
        'manage' => false,
    ]);
    $highlightId = (int) ($highlightId ?? 0);
@endphp

<div class="en-feed" data-live-list="employee-notes" data-page="{{ $notes->currentPage() }}" data-last="{{ $notes->lastPage() }}">
    <div class="en-cards" data-list-rows>
        @forelse($notes as $note)
            @php
                $rec = $note->recipients->first();
                $isSender = (int) $note->sender_user_id === $userId;
                $isUnread = $rec && $rec->read_at === null;
                $isAcked = $rec && $rec->acknowledged_at !== null;
                $senderName = $note->senderEmployee?->full_name ?: ($note->senderUser?->name ?: __('Supervisor'));
                $senderRole = $note->senderEmployee?->role?->name ?: ($note->senderUser?->roles?->first()?->name ?: '');
                $senderDept = $note->senderEmployee?->department?->name ?: '';
                $bits = preg_split('/\s+/', trim($senderName)) ?: [];
                $initials = strtoupper(collect($bits)->map(fn ($p) => mb_substr($p, 0, 1))->take(2)->join('')) ?: 'N';
                $hue = abs(crc32($senderName)) % 360;
                $prioTone = match ($note->priority) {
                    'urgent' => 'er',
                    'important' => 'wn',
                    default => 'mu',
                };
                $prioLabel = match ($note->priority) {
                    'urgent' => __('Urgent'),
                    'important' => __('Important'),
                    default => __('Normal'),
                };
                $canManageScope = $isSender || ! empty($perms['manage']) || $isSuperAdmin;
                $canEditNote = ! empty($perms['edit']) && $canManageScope;
                $canDeleteNote = ! empty($perms['delete']) && $canManageScope;
                $canViewReaders = ! empty($perms['readers']);
                $canInteract = ! empty($perms['view']);
            @endphp

            <article
                class="card en-note-card {{ $isUnread ? 'is-unread' : '' }} {{ $note->is_pinned ? 'is-pinned' : '' }} {{ $highlightId === (int) $note->id ? 'is-highlight' : '' }}"
                data-note-id="{{ $note->id }}"
            >
                <div class="en-note-head">
                    <div class="en-sender">
                        <span class="av" style="--h:{{ $hue }};width:38px;height:38px">{{ $initials }}</span>
                        <div>
                            <div class="en-sender-top">
                                <b>{{ $senderName }}</b>
                                @if($senderRole !== '')
                                    <span class="en-pill">{{ $senderRole }}</span>
                                @endif
                                @if($senderDept !== '')
                                    <span class="en-pill is-soft">{{ $senderDept }}</span>
                                @endif
                                @if($isSender)
                                    <span class="en-pill is-mine">{{ __('Sent by you') }}</span>
                                @elseif($rec && $rec->recipient_kind === 'oversight')
                                    <span class="en-pill is-oversight">{{ __('Upper Lead Oversight') }}</span>
                                @else
                                    <span class="en-pill is-direct">{{ __('For you') }}</span>
                                @endif
                            </div>
                            <small class="en-time">{{ $note->created_at?->timezone('Asia/Kolkata')->format('d M Y, h:i A') }} · {{ $note->created_at?->diffForHumans() }}</small>
                        </div>
                    </div>

                    <div class="en-badges">
                        @if($note->is_pinned)
                            <span class="b info">{{ __('Pinned') }}</span>
                        @endif
                        <span class="b {{ $prioTone }}">{{ $prioLabel }}</span>
                        @if($isUnread)
                            <span class="en-unread-dot">{{ __('Unread') }}</span>
                        @endif
                    </div>
                </div>

                <div class="en-note-content">
                    <h4>{{ $note->title }}</h4>
                    <p>{!! nl2br(e($note->body)) !!}</p>
                </div>

                <footer class="en-note-foot">
                    <div class="en-target-chip">
                        <x-i name="users" :size="13" />
                        <span>{{ $note->target_summary }}</span>
                        @if((int) $note->oversight_recipients_count > 0)
                            <small>· +{{ $note->oversight_recipients_count }} {{ __('upper leads') }}</small>
                        @endif
                    </div>

                    <div class="en-note-actions">
                        @if($rec && $canInteract && $isUnread)
                            <button class="btn sm en-mark-read" type="button" data-url="{{ route('notes.read', $note) }}">
                                <x-i name="check" :size="13" /> {{ __('Mark read') }}
                            </button>
                        @endif

                        @if($rec && $canInteract)
                            @if($isAcked)
                                <span class="en-acked-tag">
                                    <x-i name="check" :size="13" /> {{ __('Acknowledged') }}
                                </span>
                            @else
                                <button class="btn sm pr en-ack-btn" type="button" data-url="{{ route('notes.acknowledge', $note) }}">
                                    <x-i name="check" :size="13" /> {{ __('Acknowledge') }}
                                </button>
                            @endif
                        @endif

                        @if($canViewReaders)
                            <button class="btn sm en-readers-btn" type="button" data-url="{{ route('notes.readers', $note) }}">
                                <x-i name="eye" :size="13" />
                                {{ __('Readers') }} ({{ (int) $note->read_recipients_count }}/{{ (int) $note->target_recipients_count + (int) $note->oversight_recipients_count }})
                            </button>
                        @endif

                        @if($canEditNote)
                            <button
                                class="btn sm en-edit-btn"
                                type="button"
                                data-url="{{ route('notes.update', $note) }}"
                                data-title="{{ $note->title }}"
                                data-body="{{ $note->body }}"
                                data-priority="{{ $note->priority }}"
                                data-pinned="{{ $note->is_pinned ? '1' : '0' }}"
                            >
                                <x-i name="pen" :size="13" /> {{ __('Edit') }}
                            </button>
                            <button class="btn sm en-pin-btn" type="button" data-url="{{ route('notes.pin', $note) }}">
                                {{ $note->is_pinned ? __('Unpin') : __('Pin') }}
                            </button>
                        @endif

                        @if($canDeleteNote)
                            <button class="ib er en-del-btn" type="button" data-url="{{ route('notes.destroy', $note) }}" data-confirm="{{ __('Delete note “:title”? This removes it for all recipients.', ['title' => $note->title]) }}" title="{{ __('Delete') }}" aria-label="{{ __('Delete') }}">
                                <x-i name="trash" :size="14" />
                            </button>
                        @endif
                    </div>
                </footer>
            </article>
        @empty
            <div class="card cb empty-state" data-list-empty>
                <h3>{{ __('No notes here yet') }}</h3>
                <p>{{ $tab === 'sent' ? __('Notes you send to employees under you will appear here.') : __('Important notes from your manager, department head, or owner will appear here.') }}</p>
            </div>
        @endforelse
    </div>

    @include('partials.list-footer', ['paginator' => $notes])
</div>
